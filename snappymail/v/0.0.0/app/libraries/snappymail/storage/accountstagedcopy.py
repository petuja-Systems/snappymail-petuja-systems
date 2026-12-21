#!/usr/bin/env python3
"""Internal M2.3 staged copier; import-only until later transaction gates exist."""

import errno
import hashlib
import importlib.util
import os
import stat
import struct
import sys


CHUNK_BYTES = 1024 * 1024
ACL_VERSION = 2
ACL_UNDEFINED_ID = 0xFFFFFFFF
ACL_TAGS = {
    "user_obj": 0x01,
    "user": 0x02,
    "group_obj": 0x04,
    "group": 0x08,
    "mask": 0x10,
    "other": 0x20,
}
ACCESS_ACL = "system.posix_acl_access"
DEFAULT_ACL = "system.posix_acl_default"


class StagedCopyError(Exception):
    """A redacted refusal with a fixed, non-sensitive status code."""

    def __init__(self, code="staged_copy_refused"):
        super().__init__(code)
        self.code = code


def _fail(code="staged_copy_refused"):
    raise StagedCopyError(code) from None


def _load_manifest_module():
    path = os.path.join(os.path.dirname(__file__), "accountmanifest.py")
    spec = importlib.util.spec_from_file_location(__name__ + "_accountmanifest", path)
    if spec is None or spec.loader is None:
        _fail("unsupported_platform_or_runtime")
    module = importlib.util.module_from_spec(spec)
    try:
        spec.loader.exec_module(module)
    except Exception:
        _fail("unsupported_platform_or_runtime")
    return module


_manifest = _load_manifest_module()

# Private syscall seams let synthetic tests inject deterministic failures
# without adding an environment-variable or runtime fault-injection switch.
_open = os.open
_mkdir = os.mkdir
_stat = os.stat
_fstat = os.fstat
_close = os.close
_read = os.read
_write = os.write
_fsync = os.fsync
_fchown = getattr(os, "fchown", None)
_fchmod = getattr(os, "fchmod", None)
_setxattr = getattr(os, "setxattr", None)
_removexattr = getattr(os, "removexattr", None)
_listxattr = getattr(os, "listxattr", None)
_utime = os.utime


def _platform_supported():
    required_flags = ("O_NOFOLLOW", "O_NOATIME", "O_DIRECTORY", "O_CLOEXEC", "O_NONBLOCK")
    required_functions = ("fchown", "fchmod", "getxattr", "listxattr", "setxattr", "removexattr", "utime", "fsync")
    if (sys.platform != "linux" or struct.calcsize("P") != 8 or sys.byteorder != "little"
            or any(not hasattr(os, flag) for flag in required_flags)
            or any(not callable(getattr(os, name, None)) for name in required_functions)):
        _fail("unsupported_platform_or_runtime")
    if (os.open not in os.supports_dir_fd or os.stat not in os.supports_dir_fd
            or os.stat not in os.supports_follow_symlinks or os.scandir not in os.supports_fd
            or os.utime not in os.supports_fd):
        _fail("unsupported_platform_or_runtime")


def _canonical_absolute(path):
    parts = _manifest.absolute_parts(path)
    canonical = _manifest.canonical_absolute(parts)
    if os.fsencode(path) != canonical:
        _fail()
    return canonical


def _open_absolute_directory(path, no_atime=False):
    parts = _manifest.absolute_parts(path, allow_root=True)
    canonical = _manifest.canonical_absolute(parts)
    fd = None
    owned_fds = set()
    try:
        flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC
        fd = _open(b"/", flags)
        owned_fds.add(fd)
        for index, part in enumerate(parts):
            next_flags = flags | (os.O_NOATIME if no_atime and index == len(parts) - 1 else 0)
            next_fd = _open(part, next_flags, dir_fd=fd)
            prior_fd = fd
            fd = next_fd
            owned_fds.add(next_fd)
            try:
                _close(prior_fd)
            except OSError:
                _fail()
            owned_fds.discard(prior_fd)
        info = _fstat(fd)
        if not stat.S_ISDIR(info.st_mode):
            _fail()
        owned_fds.discard(fd)
        return fd, canonical
    except Exception:
        close_error = False
        for owned_fd in owned_fds:
            try:
                _close(owned_fd)
            except OSError:
                close_error = True
        if close_error:
            _fail()
        raise


def _same_root_entry(left, right):
    fields = ["type", "size", "children", "mode", "uid", "gid", "acl", "device", "inode",
              "links", "mtime_seconds", "mtime_nanoseconds"]
    if left.get("type") == "file":
        fields.append("sha256")
    return all(left.get(field) == right.get(field) for field in fields)


def _entry_map(manifest_object):
    result = {}
    for entry in manifest_object["entries"]:
        path = tuple(_manifest.parse_components(entry["path_hex"])) if entry["path_hex"] else ()
        key = (entry["root"], path)
        if key in result:
            _fail("manifest_mismatch")
        result[key] = entry
    return result


def _source_root_record(root_id, entries):
    record = entries.get((root_id, ()))
    if record is None or record["type"] != "directory":
        _fail("manifest_mismatch")
    return record


def _relative_components(root, parent):
    source = root["_source_components"]
    prefix = parent["_source_components"]
    if len(source) <= len(prefix) or source[:len(prefix)] != prefix:
        _fail("manifest_mismatch")
    relative = tuple(source[len(prefix):])
    if len(relative) not in (1, 2):
        _fail("manifest_mismatch")
    return relative


def _root_groups(roots):
    by_id = {root["id"]: root for root in roots}
    mains = [root for root in roots if root["kind"] == "main"]
    children_by_parent = {}
    for root in roots:
        if root["kind"] == "child":
            children_by_parent.setdefault(root["parent"], []).append(root)
    groups = []
    for main in mains:
        children = children_by_parent.pop(main["id"], [])
        if main["parent"] is not None:
            _fail("manifest_mismatch")
        if any(child["id"] not in by_id or child["source_store"] != main["source_store"]
               for child in children):
            _fail("manifest_mismatch")
        groups.append((main, children))
    if children_by_parent or sum(1 + len(children) for _main, children in groups) != len(roots):
        _fail("manifest_mismatch")
    return groups


def _validate_overlapping_roots(groups, manifest_object):
    entries = _entry_map(manifest_object)
    records_by_root = {}
    for root in manifest_object["roots"]:
        records_by_root[root["id"]] = {}
    for (root_id, relative), entry in entries.items():
        records_by_root[root_id][relative] = entry

    for main, children in groups:
        if len(main["_target_components"]) != 1:
            _fail("manifest_mismatch")
        main_records = records_by_root[main["id"]]
        if () not in main_records:
            _fail("manifest_mismatch")
        prefix_to_child = {}
        native_child_names = []
        for child in children:
            source_relative = _relative_components(child, main)
            target_relative = tuple(child["_target_components"][len(main["_target_components"]):])
            if len(target_relative) != 2 or target_relative[0] != b".accounts-v2":
                _fail("manifest_mismatch")
            if len(source_relative) == 2:
                if (source_relative[0] != b".accounts-v2" or source_relative != target_relative):
                    _fail("manifest_mismatch")
                native_child_names.append(source_relative[1])
            elif source_relative[0] == b".accounts-v2":
                _fail("manifest_mismatch")
            if source_relative in prefix_to_child:
                _fail("manifest_mismatch")
            if len(source_relative) == 1 and source_relative[0] == b".accounts-v2":
                _fail("manifest_mismatch")
            prefix_to_child[source_relative] = child["id"]

        parent_subtrees = {child["id"]: {} for child in children}
        for path, entry in main_records.items():
            child_id = None
            relative = None
            if len(path) >= 2:
                child_id = prefix_to_child.get(path[:2])
                if child_id is not None:
                    relative = path[2:]
            if child_id is None and path:
                child_id = prefix_to_child.get(path[:1])
                if child_id is not None:
                    relative = path[1:]
            if child_id is not None:
                parent_subtrees[child_id][relative] = entry
        for child in children:
            child_records = records_by_root[child["id"]]
            parent_subtree = parent_subtrees[child["id"]]
            if set(parent_subtree) != set(child_records):
                _fail("manifest_mismatch")
            for relative, child_entry in child_records.items():
                if not _same_root_entry(parent_subtree[relative], child_entry):
                    _fail("manifest_mismatch")

        container_path = (b".accounts-v2",)
        container = main_records.get(container_path)
        if native_child_names:
            if container is None or container["type"] != "directory":
                _fail("manifest_mismatch")
            container_children = set()
            for path in main_records:
                if len(path) >= 2 and path[0] == b".accounts-v2":
                    container_children.add(path[1])
            if container_children != set(native_child_names):
                _fail("manifest_mismatch")
        elif container is not None:
            _fail("manifest_mismatch")
        if any(path[:1] == container_path for path in main_records) != bool(native_child_names):
            _fail("manifest_mismatch")
    return entries, records_by_root


def _source_expected(group, records_by_root):
    main, children = group
    expected = {}

    def add(target_path, root_id, source_path, record, synthetic=False):
        if target_path in expected:
            _fail("manifest_mismatch")
        expected[target_path] = {
            "root": root_id,
            "source_path": source_path,
            "record": record,
            "synthetic": synthetic,
            "children": 0,
        }

    legacy_child_names = {_relative_components(child, main)[0] for child in children
                          if len(_relative_components(child, main)) == 1}
    main_records = records_by_root[main["id"]]
    for path, record in main_records.items():
        if path[:1] == (b".accounts-v2",):
            continue
        if path and path[0] in legacy_child_names:
            continue
        add(path, main["id"], path, record)

    source_container = main_records.get((b".accounts-v2",))
    if children:
        add((b".accounts-v2",), main["id"], (b".accounts-v2",), source_container,
            synthetic=source_container is None)

    for child in children:
        target_prefix = tuple(child["_target_components"][len(main["_target_components"]):])
        for relative, record in records_by_root[child["id"]].items():
            add(target_prefix + relative, child["id"], relative, record)

    child_counts = {}
    for path in expected:
        if path:
            child_counts[path[:-1]] = child_counts.get(path[:-1], 0) + 1
    for path, value in expected.items():
        value["children"] = child_counts.get(path, 0)
        record = value["record"]
        if value["synthetic"]:
            parent_record = records_by_root[main["id"]][()]
            synthetic_mode, synthetic_acl = _inherited_directory_metadata(parent_record)
            value.update({
                "type": "directory",
                "size": None,
                "mode": synthetic_mode,
                "uid": os.geteuid(),
                "gid": (parent_record["gid"]
                        if parent_record["mode"] & stat.S_ISGID
                        else os.getegid()),
                "acl": synthetic_acl,
                "mtime_ns": None,
                "device": None,
                "inode": None,
                "links": None,
            })
        else:
            if record is None:
                _fail("manifest_mismatch")
            value.update({
                "type": record["type"],
                "size": record["size"],
                "mode": record["mode"],
                "uid": record["uid"],
                "gid": record["gid"],
                "acl": record["acl"],
                "mtime_ns": record["mtime_seconds"] * 1_000_000_000 + record["mtime_nanoseconds"],
                "device": record["device"],
                "inode": record["inode"],
                "links": record["links"],
                "sha256": record["sha256"],
            })
        if value["type"] == "directory" and value["size"] is not None:
            _fail("manifest_mismatch")
        if value["type"] == "file" and (value["size"] is None or value["mtime_ns"] is None):
            _fail("manifest_mismatch")
    if () not in expected or expected[()]["type"] != "directory":
        _fail("manifest_mismatch")
    if len(expected) > _manifest.MAX_ENTRIES:
        _fail()
    return expected


def _inherited_directory_metadata(parent_record):
    """Model Linux mkdir(0700) ACL and setgid inheritance for a synthetic child."""
    parent_acl = parent_record["acl"]
    default_acl = parent_acl["default"]
    if default_acl is None:
        mode = 0o700
        inherited_acl = {"access": None, "default": None}
    else:
        access = [list(entry) for entry in default_acl]
        has_mask = any(entry[0] == "mask" for entry in access)
        for entry in access:
            tag = entry[0]
            if tag == "other":
                entry[2] &= 0
            elif tag == "mask":
                entry[2] &= 0
            elif tag == "group_obj" and not has_mask:
                entry[2] &= 0
            # user_obj is clipped by requested owner bits 0700 (unchanged);
            # named entries retain permissions while the mask limits access.
        owner_permissions = next(entry[2] for entry in access if entry[0] == "user_obj")
        mode = owner_permissions << 6
        base_only = (len(access) == 3
                     and [entry[0] for entry in access] == ["user_obj", "group_obj", "other"])
        inherited_access = None if base_only else access
        inherited_acl = {"access": inherited_access, "default": [list(entry) for entry in default_acl]}
    if parent_record["mode"] & stat.S_ISGID:
        mode |= stat.S_ISGID
    if mode & 0o500 != 0o500 or mode & 0o077:
        _fail("metadata_refused")
    return mode, inherited_acl


def _metadata_matches(info, record, expected_type):
    if expected_type == "directory":
        if not stat.S_ISDIR(info.st_mode):
            return False
    elif expected_type == "file":
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_size != record["size"]:
            return False
    else:
        return False
    return (stat.S_IMODE(info.st_mode) == record["mode"] and info.st_uid == record["uid"]
            and info.st_gid == record["gid"] and str(info.st_dev) == record["device"]
            and str(info.st_ino) == record["inode"] and str(info.st_nlink) == record["links"]
            and info.st_mtime_ns == record["mtime_seconds"] * 1_000_000_000 + record["mtime_nanoseconds"])


def _source_record_matches(info, record, expected_type, acl):
    if not _metadata_matches(info, record, expected_type):
        return False
    expected_acl = record["acl"]
    return acl == expected_acl


def _known_xattrs(fd, is_directory, acl):
    try:
        names = set(_listxattr(fd))
    except OSError:
        _fail("metadata_refused")
    expected = set()
    if acl["access"] is not None:
        expected.add(ACCESS_ACL)
    if is_directory and acl["default"] is not None:
        expected.add(DEFAULT_ACL)
    if names != expected:
        _fail("metadata_refused")


def _open_source_store(store_path):
    expected = _canonical_absolute(store_path)
    fd, canonical = _open_absolute_directory(store_path)
    try:
        if canonical != expected or not stat.S_ISDIR(_fstat(fd).st_mode):
            _fail()
        return fd
    except Exception:
        _close(fd)
        raise


def _open_source_root(store_fd, root):
    store_info = _fstat(store_fd)
    root_fd = _manifest.open_relative_directory(store_fd, root["_source_components"], store_info.st_dev)
    try:
        info = _fstat(root_fd)
        root_record = root["_root_record"]
        root_acl = _manifest.acl_snapshot(root_fd, True)
        _known_xattrs(root_fd, True, root_acl)
        if (not stat.S_ISDIR(info.st_mode) or str(info.st_dev) != root_record["device"]
                or not _metadata_matches(info, root_record, "directory")
                or root_acl != root_record["acl"]):
            _fail("manifest_mismatch")
        return root_fd, info
    except Exception:
        _close(root_fd)
        raise


def _child_index(paths):
    index = {}
    for path in paths:
        if path:
            index.setdefault(path[:-1], []).append(path[-1])
    for names in index.values():
        names.sort()
    return index


def _child_names(index, directory_path):
    return index.get(directory_path, [])


def _verify_skipped_container(parent_fd, name, relative, root_records, root_children,
                              expected_device, name_state):
    expected = root_records.get(relative)
    if expected is None or expected["type"] != "directory":
        _fail("manifest_mismatch")
    try:
        path_before = _stat(name, dir_fd=parent_fd, follow_symlinks=False)
        fd = _open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NOATIME,
                   dir_fd=parent_fd)
    except OSError:
        _fail()
    try:
        before = _fstat(fd)
        acl = _manifest.acl_snapshot(fd, True)
        _known_xattrs(fd, True, acl)
        if (path_before.st_dev != expected_device or not _source_record_matches(before, expected,
                                                                                  "directory", acl)
                or _manifest.stat_signature(path_before) != _manifest.stat_signature(before)):
            _fail("manifest_mismatch")
        names, names_bytes = _manifest.directory_names(fd)
        name_state[0] += names_bytes
        if name_state[0] > _manifest.MAX_ENUMERATED_NAME_BYTES:
            _fail()
        if names != _child_names(root_children, relative):
            _fail("manifest_mismatch")
        after = _fstat(fd)
        acl_after = _manifest.acl_snapshot(fd, True)
        _known_xattrs(fd, True, acl_after)
        try:
            path_after = _stat(name, dir_fd=parent_fd, follow_symlinks=False)
        except OSError:
            _fail()
        if (acl != acl_after or _manifest.stat_signature(before) != _manifest.stat_signature(after)
                or _manifest.stat_signature(after) != _manifest.stat_signature(path_after)):
            _fail("manifest_mismatch")
    finally:
        _close(fd)


def _acl_binary(entries):
    if entries is None:
        return None
    data = bytearray(struct.pack("<I", ACL_VERSION))
    for tag, identity, permissions in entries:
        tag_value = ACL_TAGS.get(tag)
        if tag_value is None or type(permissions) is not int or not 0 <= permissions <= 7:
            _fail("manifest_mismatch")
        if tag in ("user", "group"):
            if type(identity) is not int or not 0 <= identity < ACL_UNDEFINED_ID:
                _fail("manifest_mismatch")
            qualifier = identity
        else:
            if identity is not None:
                _fail("manifest_mismatch")
            qualifier = ACL_UNDEFINED_ID
        data.extend(struct.pack("<HHI", tag_value, permissions, qualifier))
    if (len(data) - 4) // 8 > _manifest.MAX_ACL_ENTRIES:
        _fail()
    return bytes(data)


def _apply_acl(fd, acl, is_directory):
    for name, attr in (("access", ACCESS_ACL), ("default", DEFAULT_ACL)):
        if name == "default" and not is_directory:
            if acl[name] is not None:
                _fail("manifest_mismatch")
            continue
        raw = _acl_binary(acl[name])
        if raw is None:
            try:
                _removexattr(fd, attr)
            except OSError as error:
                if error.errno != errno.ENODATA:
                    _fail()
        else:
            try:
                _setxattr(fd, attr, raw)
            except OSError:
                _fail()


def _read_target_acl(fd, is_directory):
    return _manifest.acl_snapshot(fd, is_directory)


def _apply_metadata(fd, expected, is_directory, flush=True):
    uid = expected["uid"]
    gid = expected["gid"]
    mode = expected["mode"]
    acl = expected["acl"]
    try:
        _fchown(fd, uid, gid)
    except OSError:
        _fail()
    _apply_acl(fd, acl, is_directory)
    try:
        _fchmod(fd, mode)
    except OSError:
        _fail()
    info = _fstat(fd)
    current_acl = _read_target_acl(fd, is_directory)
    _known_xattrs(fd, is_directory, current_acl)
    if (not stat.S_ISDIR(info.st_mode) if is_directory else not stat.S_ISREG(info.st_mode)):
        _fail()
    if (stat.S_IMODE(info.st_mode) != mode or info.st_uid != uid or info.st_gid != gid
            or current_acl != acl):
        _fail("metadata_refused")
    if expected["mtime_ns"] is not None:
        try:
            _utime(fd, ns=(info.st_atime_ns, expected["mtime_ns"]))
        except OSError:
            _fail()
    if flush:
        try:
            _fsync(fd)
        except OSError:
            _fail()
    after = _fstat(fd)
    if (stat.S_IMODE(after.st_mode) != mode or after.st_uid != uid or after.st_gid != gid
            or _read_target_acl(fd, is_directory) != acl
            or (expected["mtime_ns"] is not None and after.st_mtime_ns != expected["mtime_ns"])):
        _fail("metadata_refused")


def _new_target_directory(parent_fd, name, expected_device):
    fd = None
    try:
        _mkdir(name, 0o700, dir_fd=parent_fd)
        fd = _open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                   dir_fd=parent_fd)
        info = _fstat(fd)
        path_info = _stat(name, dir_fd=parent_fd, follow_symlinks=False)
        if (not stat.S_ISDIR(info.st_mode) or info.st_dev != expected_device
                or _manifest.stat_signature(path_info) != _manifest.stat_signature(info)):
            _fail()
        return fd
    except Exception:
        if fd is not None:
            _close(fd)
        raise


def _write_all(fd, data):
    offset = 0
    while offset < len(data):
        try:
            count = _write(fd, data[offset:])
        except OSError as error:
            if error.errno == errno.EINTR:
                continue
            _fail()
        if count is None or count <= 0 or count > len(data) - offset:
            _fail()
        offset += count


def _copy_file(source_parent_fd, target_parent_fd, name, source_record, target_expected,
               target_relative, identities, copy_state, source_device, target_device):
    try:
        path_info = _stat(name, dir_fd=source_parent_fd, follow_symlinks=False)
    except OSError:
        _fail()
    if (not _metadata_matches(path_info, source_record, "file")
            or path_info.st_dev != source_device):
        _fail("manifest_mismatch")
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK | os.O_NOATIME
    try:
        source_fd = _open(name, flags, dir_fd=source_parent_fd)
    except OSError:
        _fail()
    target_fd = None
    try:
        source_info = _fstat(source_fd)
        source_acl = _manifest.acl_snapshot(source_fd, False)
        _known_xattrs(source_fd, False, source_acl)
        if (not _metadata_matches(source_info, source_record, "file") or source_info.st_dev != source_device
                or source_acl != source_record["acl"]
                or _manifest.stat_signature(path_info) != _manifest.stat_signature(source_info)):
            _fail("manifest_mismatch")
        create_flags = (os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC
                        | os.O_NONBLOCK)
        try:
            target_fd = _open(name, create_flags, 0o600, dir_fd=target_parent_fd)
        except OSError:
            _fail()
        target_initial = _fstat(target_fd)
        if not stat.S_ISREG(target_initial.st_mode) or target_initial.st_dev != target_device:
            _fail()
        identities[target_relative] = (target_initial.st_dev, target_initial.st_ino)
        digest = hashlib.sha256()
        copied = 0
        while True:
            try:
                chunk = _read(source_fd, CHUNK_BYTES)
            except OSError as error:
                if error.errno == errno.EINTR:
                    continue
                _fail()
            if not chunk:
                break
            copied += len(chunk)
            if copied > source_record["size"] or copied > _manifest.MAX_FILE_BYTES:
                _fail("manifest_mismatch")
            digest.update(chunk)
            _write_all(target_fd, chunk)
            copy_state["bytes"] += len(chunk)
            if copy_state["bytes"] > _manifest.MAX_TOTAL_HASH_BYTES:
                _fail()
        if copied != source_record["size"] or digest.hexdigest() != source_record["sha256"]:
            _fail("manifest_mismatch")
        source_after = _fstat(source_fd)
        source_acl_after = _manifest.acl_snapshot(source_fd, False)
        _known_xattrs(source_fd, False, source_acl_after)
        try:
            source_path_after = _stat(name, dir_fd=source_parent_fd, follow_symlinks=False)
        except OSError:
            _fail()
        if (_manifest.stat_signature(source_info) != _manifest.stat_signature(source_after)
                or source_acl != source_acl_after
                or _manifest.stat_signature(source_after) != _manifest.stat_signature(source_path_after)):
            _fail("manifest_mismatch")

        _apply_metadata(target_fd, target_expected, False)
        target_info = _fstat(target_fd)
        target_acl = _manifest.acl_snapshot(target_fd, False)
        if (not stat.S_ISREG(target_info.st_mode) or target_info.st_dev != target_device
                or target_info.st_nlink != 1 or target_info.st_size != source_record["size"]
                or target_info.st_mtime_ns != target_expected["mtime_ns"]
                or target_acl != target_expected["acl"]):
            _fail("metadata_refused")
        try:
            target_path_after = _stat(name, dir_fd=target_parent_fd, follow_symlinks=False)
        except OSError:
            _fail()
        if _manifest.stat_signature(target_info) != _manifest.stat_signature(target_path_after):
            _fail("staged_copy_refused")
    finally:
        close_error = False
        if target_fd is not None:
            try:
                _close(target_fd)
            except OSError:
                close_error = True
        try:
            _close(source_fd)
        except OSError:
            close_error = True
        if close_error:
            _fail()


def _copy_directory_contents(source_fd, target_fd, relative, target_relative, root_records,
                             root_children, skip_names, source_device, target_device,
                             name_state, identities,
                             copy_state):
    source_before = _fstat(source_fd)
    source_acl_before = _manifest.acl_snapshot(source_fd, True)
    _known_xattrs(source_fd, True, source_acl_before)
    source_record = root_records.get(relative)
    if (source_record is None or not _source_record_matches(source_before, source_record, "directory", source_acl_before)
            or source_before.st_dev != source_device):
        _fail("manifest_mismatch")
    try:
        names, names_bytes = _manifest.directory_names(source_fd)
    except Exception:
        _fail()
    name_state[0] += names_bytes
    if name_state[0] > _manifest.MAX_ENUMERATED_NAME_BYTES:
        _fail()
    expected_names = _child_names(root_children, relative)
    if names != expected_names:
        _fail("manifest_mismatch")

    target_before = _fstat(target_fd)
    if not stat.S_ISDIR(target_before.st_mode) or target_before.st_dev != target_device:
        _fail()
    for name in names:
        child_path = relative + (name,)
        try:
            source_path_info = _stat(name, dir_fd=source_fd, follow_symlinks=False)
        except OSError:
            _fail()
        child_record = root_records.get(child_path)
        if child_record is None:
            _fail("manifest_mismatch")
        is_skipped = bool(child_path) and child_path[0] in skip_names
        if is_skipped:
            if not stat.S_ISDIR(source_path_info.st_mode):
                _fail("manifest_mismatch")
            if child_path == (b".accounts-v2",):
                _verify_skipped_container(source_fd, name, child_path, root_records,
                                          root_children, source_device, name_state)
            elif not _metadata_matches(source_path_info, child_record, "directory"):
                _fail("manifest_mismatch")
            continue
        if source_path_info.st_dev != source_device:
            _fail("manifest_mismatch")
        if stat.S_ISDIR(source_path_info.st_mode):
            child_fd = None
            target_child_fd = None
            try:
                child_fd = _open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC
                                 | os.O_NOATIME, dir_fd=source_fd)
                child_info = _fstat(child_fd)
                if (_manifest.stat_signature(source_path_info) != _manifest.stat_signature(child_info)
                        or not _source_record_matches(child_info, child_record, "directory",
                                                      _manifest.acl_snapshot(child_fd, True))):
                    _fail("manifest_mismatch")
                _known_xattrs(child_fd, True, child_record["acl"])
                target_child_fd = _new_target_directory(target_fd, name, target_device)
                target_child_relative = target_relative + (name,)
                target_child_info = _fstat(target_child_fd)
                identities[target_child_relative] = (target_child_info.st_dev, target_child_info.st_ino)
                _copy_directory_contents(child_fd, target_child_fd, child_path, target_child_relative,
                                         root_records, root_children, skip_names,
                                         source_device, target_device,
                                         name_state, identities, copy_state)
                source_after = _fstat(child_fd)
                source_acl_after = _manifest.acl_snapshot(child_fd, True)
                _known_xattrs(child_fd, True, source_acl_after)
                try:
                    source_path_after = _stat(name, dir_fd=source_fd, follow_symlinks=False)
                except OSError:
                    _fail()
                if (_manifest.stat_signature(child_info) != _manifest.stat_signature(source_after)
                        or source_acl_after != child_record["acl"]
                        or _manifest.stat_signature(source_after) != _manifest.stat_signature(source_path_after)):
                    _fail("manifest_mismatch")
            except OSError:
                _fail()
            finally:
                close_error = False
                if target_child_fd is not None:
                    try:
                        _close(target_child_fd)
                    except OSError:
                        close_error = True
                if child_fd is not None:
                    try:
                        _close(child_fd)
                    except OSError:
                        close_error = True
                if close_error:
                    _fail()
        elif stat.S_ISREG(source_path_info.st_mode):
            if source_path_info.st_nlink != 1:
                _fail("manifest_mismatch")
            target_expected = _expected_from_record(child_record)
            _copy_file(source_fd, target_fd, name, child_record, target_expected,
                       target_relative + (name,), identities, copy_state, source_device, target_device)
        else:
            _fail("manifest_mismatch")

    names_after, _ = _manifest.directory_names(source_fd)
    source_after = _fstat(source_fd)
    source_acl_after = _manifest.acl_snapshot(source_fd, True)
    _known_xattrs(source_fd, True, source_acl_after)
    if (names != names_after or _manifest.stat_signature(source_before) != _manifest.stat_signature(source_after)
            or source_acl_before != source_acl_after):
        _fail("manifest_mismatch")
    target_after = _fstat(target_fd)
    if (not stat.S_ISDIR(target_after.st_mode) or target_after.st_dev != target_device):
        _fail()


def _expected_from_record(record):
    return {
        "record": record,
        "type": record["type"],
        "size": record["size"],
        "mode": record["mode"],
        "uid": record["uid"],
        "gid": record["gid"],
        "acl": record["acl"],
        "mtime_ns": record["mtime_seconds"] * 1_000_000_000 + record["mtime_nanoseconds"],
    }


def _copy_root_contents(source_store_fd, source_root, root_records, target_root_fd,
                        root_children, skip_names, source_device, target_device,
                        name_state, identities, copy_state,
                        target_prefix=()):
    source_fd, source_root_info = _open_source_root(source_store_fd, source_root)
    try:
        _copy_directory_contents(source_fd, target_root_fd, (), target_prefix, root_records,
                                 root_children, skip_names, source_device, target_device, name_state, identities,
                                 copy_state)
        source_after = _fstat(source_fd)
        try:
            check_fd = _manifest.open_relative_directory(source_store_fd,
                                                        source_root["_source_components"], source_device)
        except Exception:
            _fail("manifest_mismatch")
        try:
            if (_manifest.stat_signature(source_root_info) != _manifest.stat_signature(source_after)
                    or _manifest.stat_signature(source_after) != _manifest.stat_signature(_fstat(check_fd))):
                _fail("manifest_mismatch")
        finally:
            _close(check_fd)
    finally:
        _close(source_fd)


def _copy_file_record_tree(source_store_fd, child_root, child_records, target_container_fd,
                           child_children, target_name, target_prefix, source_device, target_device, name_state,
                           identities, copy_state):
    target_child_fd = _new_target_directory(target_container_fd, target_name, target_device)
    try:
        info = _fstat(target_child_fd)
        identities[target_prefix] = (info.st_dev, info.st_ino)
        _copy_root_contents(source_store_fd, child_root, child_records, target_child_fd, child_children, (),
                            source_device, target_device, name_state, identities, copy_state, target_prefix)
    finally:
        _close(target_child_fd)


def _apply_directory_metadata(stage_root_fd, main_target_name, expected, target_device, identities):
    directory_paths = [path for path, item in expected.items() if item["type"] == "directory"]
    directory_paths.sort(key=lambda value: (-len(value), value))
    for relative in directory_paths:
        current = None
        owned_fds = set()
        try:
            current = _open(main_target_name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                            dir_fd=stage_root_fd)
            owned_fds.add(current)
            for part in relative:
                next_fd = _open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                                dir_fd=current)
                prior_fd = current
                current = next_fd
                owned_fds.add(next_fd)
                try:
                    _close(prior_fd)
                except OSError:
                    _fail()
                owned_fds.discard(prior_fd)
            info = _fstat(current)
            identity = identities.get(relative)
            if (identity is None or info.st_dev != target_device or not stat.S_ISDIR(info.st_mode)
                    or (info.st_dev, info.st_ino) != identity):
                _fail()
            _apply_metadata(current, expected[relative], True)
            if _fstat(current).st_dev != target_device:
                _fail()
        except OSError:
            _fail()
        finally:
            close_error = False
            for fd in owned_fds:
                try:
                    _close(fd)
                except OSError:
                    close_error = True
            if close_error:
                _fail()


def _scan_target_root(root_fd, expected, expected_device, state, identities=None, in_place=False):
    visited = set()
    expected_children = _child_index(expected)

    def visit(directory_fd, relative):
        item = expected.get(relative)
        if item is None or item["type"] != "directory" or relative in visited:
            _fail("manifest_mismatch")
        visited.add(relative)
        before = _fstat(directory_fd)
        acl_before = _manifest.acl_snapshot(directory_fd, True)
        _known_xattrs(directory_fd, True, acl_before)
        if (before.st_dev != expected_device
                or (identities is not None and identities.get(relative) != (before.st_dev, before.st_ino))):
            _fail("manifest_mismatch")
        if not item["synthetic"]:
            source_record = item["record"]
            if (stat.S_IMODE(before.st_mode) != item["mode"] or before.st_uid != item["uid"]
                    or before.st_gid != item["gid"] or before.st_mtime_ns != item["mtime_ns"]
                    or acl_before != item["acl"]):
                _fail("manifest_mismatch")
            if in_place and not _metadata_matches(before, source_record, "directory"):
                _fail("manifest_mismatch")
        else:
            if (stat.S_IMODE(before.st_mode) != item["mode"] or before.st_uid != item["uid"]
                    or before.st_gid != item["gid"] or acl_before != item["acl"]):
                _fail("metadata_refused")
        names, names_bytes = _manifest.directory_names(directory_fd)
        state["names"] += names_bytes
        if state["names"] > _manifest.MAX_ENUMERATED_NAME_BYTES:
            _fail()
        expected_names = _child_names(expected_children, relative)
        if names != expected_names or len(names) != item["children"]:
            _fail("manifest_mismatch")
        for name in names:
            child_path = relative + (name,)
            child_expected = expected.get(child_path)
            if child_expected is None:
                _fail("manifest_mismatch")
            try:
                path_info = _stat(name, dir_fd=directory_fd, follow_symlinks=False)
            except OSError:
                _fail()
            if path_info.st_dev != expected_device:
                _fail("manifest_mismatch")
            if child_expected["type"] == "directory":
                child_fd = None
                try:
                    child_fd = _open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC
                                     | os.O_NOATIME, dir_fd=directory_fd)
                    child_info = _fstat(child_fd)
                    if _manifest.stat_signature(path_info) != _manifest.stat_signature(child_info):
                        _fail("manifest_mismatch")
                    visit(child_fd, child_path)
                    after = _fstat(child_fd)
                    try:
                        path_after = _stat(name, dir_fd=directory_fd, follow_symlinks=False)
                    except OSError:
                        _fail()
                    if _manifest.stat_signature(after) != _manifest.stat_signature(path_after):
                        _fail("manifest_mismatch")
                finally:
                    if child_fd is not None:
                        _close(child_fd)
            else:
                if (not stat.S_ISREG(path_info.st_mode) or path_info.st_nlink != 1
                        or path_info.st_size != child_expected["size"]):
                    _fail("manifest_mismatch")
                flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK | os.O_NOATIME
                try:
                    file_fd = _open(name, flags, dir_fd=directory_fd)
                except OSError:
                    _fail()
                try:
                    info = _fstat(file_fd)
                    acl = _manifest.acl_snapshot(file_fd, False)
                    _known_xattrs(file_fd, False, acl)
                    if (_manifest.stat_signature(path_info) != _manifest.stat_signature(info)
                            or not stat.S_ISREG(info.st_mode) or info.st_dev != expected_device
                            or (identities is not None
                                and identities.get(child_path) != (info.st_dev, info.st_ino))
                            or info.st_nlink != 1 or info.st_size != child_expected["size"]
                            or stat.S_IMODE(info.st_mode) != child_expected["mode"]
                            or info.st_uid != child_expected["uid"] or info.st_gid != child_expected["gid"]
                            or info.st_mtime_ns != child_expected["mtime_ns"]
                            or acl != child_expected["acl"]):
                        _fail("manifest_mismatch")
                    if in_place and not _metadata_matches(info, child_expected["record"], "file"):
                        _fail("manifest_mismatch")
                    digest = hashlib.sha256()
                    total = 0
                    while True:
                        try:
                            chunk = _read(file_fd, CHUNK_BYTES)
                        except OSError as error:
                            if error.errno == errno.EINTR:
                                continue
                            _fail()
                        if not chunk:
                            break
                        total += len(chunk)
                        if total > child_expected["size"] or total > _manifest.MAX_FILE_BYTES:
                            _fail("manifest_mismatch")
                        state["bytes"] += len(chunk)
                        if state["bytes"] > _manifest.MAX_TOTAL_HASH_BYTES:
                            _fail()
                        digest.update(chunk)
                    after = _fstat(file_fd)
                    if (total != child_expected["size"] or digest.hexdigest() != child_expected["record"]["sha256"]
                            or _manifest.stat_signature(info) != _manifest.stat_signature(after)
                            or _manifest.acl_snapshot(file_fd, False) != acl):
                        _fail("manifest_mismatch")
                    _known_xattrs(file_fd, False, acl)
                    try:
                        path_after = _stat(name, dir_fd=directory_fd, follow_symlinks=False)
                    except OSError:
                        _fail()
                    if _manifest.stat_signature(after) != _manifest.stat_signature(path_after):
                        _fail("manifest_mismatch")
                finally:
                    _close(file_fd)
                visited.add(child_path)
        names_after, _ = _manifest.directory_names(directory_fd)
        after = _fstat(directory_fd)
        _known_xattrs(directory_fd, True, _manifest.acl_snapshot(directory_fd, True))
        if names != names_after or _manifest.stat_signature(before) != _manifest.stat_signature(after):
            _fail("manifest_mismatch")

    visit(root_fd, ())
    if visited != set(expected):
        _fail("manifest_mismatch")


def _open_staging_root(path):
    if not isinstance(path, str):
        _fail()
    expected = _canonical_absolute(path)
    fd, canonical = _open_absolute_directory(path, no_atime=True)
    try:
        info = _fstat(fd)
        mode = stat.S_IMODE(info.st_mode)
        stage_acl = _manifest.acl_snapshot(fd, True)
        _known_xattrs(fd, True, stage_acl)
        if (canonical != expected or not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid()
                or mode & 0o077 or mode & 0o700 != 0o700 or mode & 0o7000
                or stage_acl != {"access": None, "default": None}):
            _fail("metadata_refused")
        names, _ = _manifest.directory_names(fd)
        if names:
            _fail("target_collision")
        return fd, info
    except Exception:
        _close(fd)
        raise


def _verify_source_unchanged(plan, store_paths, roots, expected_bytes):
    try:
        current = _manifest.build_manifest(plan, store_paths, roots)
        encoded = _manifest.canonical_json(current)
    except Exception:
        _fail("manifest_mismatch")
    if encoded != expected_bytes:
        _fail("manifest_mismatch")


def _capture_source_signatures(store_fds, roots, records_by_root, groups, expected_entries):
    snapshot = {}
    state = {"entries": 0, "path_bytes": 0, "name_bytes": 0}
    children_by_root = {root_id: _child_index(records) for root_id, records in records_by_root.items()}

    def visit(root_id, fd, relative, depth, expected_device):
        if depth > _manifest.MAX_DEPTH:
            _fail()
        record = records_by_root[root_id].get(relative)
        if record is None or record["type"] != "directory":
            _fail("manifest_mismatch")
        before = _fstat(fd)
        acl_before = _manifest.acl_snapshot(fd, True)
        _known_xattrs(fd, True, acl_before)
        if (before.st_dev != expected_device
                or not _source_record_matches(before, record, "directory", acl_before)):
            _fail("manifest_mismatch")
        try:
            names, names_bytes = _manifest.directory_names(fd)
        except Exception:
            _fail()
        state["name_bytes"] += names_bytes
        if state["name_bytes"] > _manifest.MAX_ENUMERATED_NAME_BYTES:
            _fail()
        if names != _child_names(children_by_root[root_id], relative):
            _fail("manifest_mismatch")
        state["entries"] += 1
        if state["entries"] > _manifest.MAX_ENTRIES:
            _fail()
        state["path_bytes"] += sum(len(part) * 2 for part in relative)
        if state["path_bytes"] > _manifest.MAX_PATH_HEX_BYTES:
            _fail()
        directory_key = (root_id, relative)
        snapshot[directory_key] = (
            _manifest.stat_signature(before), acl_before, tuple(sorted(_listxattr(fd))), tuple(names))

        for name in names:
            child_path = relative + (name,)
            child_record = records_by_root[root_id].get(child_path)
            if child_record is None:
                _fail("manifest_mismatch")
            try:
                path_info = _stat(name, dir_fd=fd, follow_symlinks=False)
            except OSError:
                _fail()
            if path_info.st_dev != expected_device:
                _fail("manifest_mismatch")
            if stat.S_ISDIR(path_info.st_mode):
                child_fd = None
                try:
                    child_fd = _open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
                                     | os.O_CLOEXEC | os.O_NOATIME, dir_fd=fd)
                    child_info = _fstat(child_fd)
                    child_acl = _manifest.acl_snapshot(child_fd, True)
                    _known_xattrs(child_fd, True, child_acl)
                    if (_manifest.stat_signature(path_info) != _manifest.stat_signature(child_info)
                            or not _source_record_matches(child_info, child_record, "directory", child_acl)):
                        _fail("manifest_mismatch")
                    visit(root_id, child_fd, child_path, depth + 1, expected_device)
                    after = _fstat(child_fd)
                    after_acl = _manifest.acl_snapshot(child_fd, True)
                    _known_xattrs(child_fd, True, after_acl)
                    try:
                        path_after = _stat(name, dir_fd=fd, follow_symlinks=False)
                    except OSError:
                        _fail()
                    if (_manifest.stat_signature(child_info) != _manifest.stat_signature(after)
                            or child_acl != after_acl
                            or _manifest.stat_signature(after) != _manifest.stat_signature(path_after)):
                        _fail("manifest_mismatch")
                except OSError:
                    _fail()
                finally:
                    if child_fd is not None:
                        _close(child_fd)
            elif stat.S_ISREG(path_info.st_mode):
                state["entries"] += 1
                if state["entries"] > _manifest.MAX_ENTRIES:
                    _fail()
                state["path_bytes"] += sum(len(part) * 2 for part in child_path)
                if state["path_bytes"] > _manifest.MAX_PATH_HEX_BYTES:
                    _fail()
                if path_info.st_nlink != 1:
                    _fail("manifest_mismatch")
                try:
                    file_fd = _open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC
                                    | os.O_NONBLOCK | os.O_NOATIME, dir_fd=fd)
                except OSError:
                    _fail()
                try:
                    info = _fstat(file_fd)
                    acl = _manifest.acl_snapshot(file_fd, False)
                    _known_xattrs(file_fd, False, acl)
                    if (_manifest.stat_signature(path_info) != _manifest.stat_signature(info)
                            or info.st_dev != expected_device
                            or not _source_record_matches(info, child_record, "file", acl)):
                        _fail("manifest_mismatch")
                    after = _fstat(file_fd)
                    after_acl = _manifest.acl_snapshot(file_fd, False)
                    _known_xattrs(file_fd, False, after_acl)
                    try:
                        path_after = _stat(name, dir_fd=fd, follow_symlinks=False)
                    except OSError:
                        _fail()
                    if (_manifest.stat_signature(info) != _manifest.stat_signature(after)
                            or acl != after_acl
                            or _manifest.stat_signature(after) != _manifest.stat_signature(path_after)):
                        _fail("manifest_mismatch")
                    snapshot[(root_id, child_path)] = (
                        _manifest.stat_signature(info), acl, tuple(sorted(_listxattr(file_fd))), None)
                finally:
                    _close(file_fd)
            else:
                _fail("manifest_mismatch")

        names_after, _ = _manifest.directory_names(fd)
        after = _fstat(fd)
        after_acl = _manifest.acl_snapshot(fd, True)
        _known_xattrs(fd, True, after_acl)
        if (names != names_after or _manifest.stat_signature(before) != _manifest.stat_signature(after)
                or acl_before != after_acl):
            _fail("manifest_mismatch")

    for root in roots:
        root_id = root["id"]
        store_fd = store_fds[root["source_store"]]
        expected_device = int(root["_root_record"]["device"])
        root_fd, before = _open_source_root(store_fd, root)
        try:
            visit(root_id, root_fd, (), 0, expected_device)
            after = _fstat(root_fd)
            try:
                check_fd = _manifest.open_relative_directory(store_fd, root["_source_components"], expected_device)
            except Exception:
                _fail("manifest_mismatch")
            try:
                if (_manifest.stat_signature(before) != _manifest.stat_signature(after)
                        or _manifest.stat_signature(after) != _manifest.stat_signature(_fstat(check_fd))):
                    _fail("manifest_mismatch")
            finally:
                _close(check_fd)
        finally:
            _close(root_fd)

    if state["entries"] != expected_entries:
        _fail("manifest_mismatch")
    for main, children in groups:
        for child in children:
            prefix = _relative_components(child, main)
            main_records = records_by_root[main["id"]]
            child_records = records_by_root[child["id"]]
            for relative in child_records:
                if snapshot[(main["id"], prefix + relative)] != snapshot[(child["id"], relative)]:
                    _fail("manifest_mismatch")
    return snapshot


def _copy_and_verify(source_manifest_bytes, plan, staging_root):
    _platform_supported()
    if (not isinstance(source_manifest_bytes, bytes)
            or len(source_manifest_bytes) > _manifest.MAX_MANIFEST_BYTES):
        _fail("manifest_mismatch")
    try:
        plan_bytes = _manifest.canonical_json(plan)
        if len(plan_bytes) > _manifest.MAX_PLAN_BYTES:
            _fail()
        stable_plan = _manifest.load_json(plan_bytes)
        if stable_plan.get("operation") != "create" or stable_plan.get("side") != "source":
            _fail("manifest_mismatch")
        store_paths, roots = _manifest.validate_plan(stable_plan)
        source_object = _manifest.load_json(source_manifest_bytes)
        if _manifest.canonical_json(source_object) != source_manifest_bytes:
            _fail("manifest_mismatch")
        _manifest.validate_manifest_object(source_object, "source", roots)
    except StagedCopyError:
        raise
    except Exception:
        _fail("manifest_mismatch")

    artifact_parts = _manifest.absolute_parts(stable_plan["artifact_path"])
    artifact_path = _manifest.canonical_absolute(artifact_parts)
    store_paths_bytes = {name: _manifest.canonical_absolute(parts) for name, parts in store_paths.items()}
    if any(_manifest.within(artifact_path, path) for path in store_paths_bytes.values()):
        _fail("manifest_mismatch")
    groups = _root_groups(roots)
    entries, records_by_root = _validate_overlapping_roots(groups, source_object)
    for root in roots:
        root["_root_record"] = _source_root_record(root["id"], entries)

    stage_path = _canonical_absolute(staging_root)
    for main, children in groups:
        for root in [main] + children:
            source_root_path = store_paths_bytes[root["source_store"]]
            for component in root["_source_components"]:
                source_root_path += b"/" + component
            if _manifest.within(stage_path, source_root_path) or _manifest.within(source_root_path, stage_path):
                _fail("target_collision")

    _verify_source_unchanged(stable_plan, store_paths, roots, source_manifest_bytes)
    stage_fd, stage_info = _open_staging_root(staging_root)
    store_fds = {}
    source_store_stats = {}
    target_identities = {}
    try:
        for name in sorted({root["source_store"] for root in roots}):
            store_path = os.fsdecode(_manifest.canonical_absolute(store_paths[name]))
            store_fd = _open_source_store(store_path)
            store_fds[name] = store_fd
            source_store_stats[name] = _fstat(store_fd)
        source_snapshot = _capture_source_signatures(
            store_fds, roots, records_by_root, groups, source_object["entry_count"])

        expected_groups = []
        copied_groups = []
        copy_device = None
        projected_entries = 0
        projected_path_bytes = 0
        projected_file_bytes = 0
        for main, children in groups:
            expected = _source_expected((main, children), records_by_root)
            projected_entries += len(expected)
            for relative, item in expected.items():
                if len(relative) > _manifest.MAX_DEPTH:
                    _fail("manifest_mismatch")
                projected_path_bytes += sum(len(part) * 2 for part in relative)
                if item["type"] == "file":
                    projected_file_bytes += item["size"]
            for child in children:
                projected_entries += len(records_by_root[child["id"]])
                for relative, record in records_by_root[child["id"]].items():
                    projected_path_bytes += sum(len(part) * 2 for part in relative)
                    if record["type"] == "file":
                        projected_file_bytes += record["size"]
            root_items = [main] + children
            copy_required = any(root["source_store"] != "native"
                                or root["_source_components"] != root["_target_components"]
                                for root in root_items)
            source_device = int(main["_root_record"]["device"])
            if any(int(root["_root_record"]["device"]) != source_device for root in root_items):
                _fail("manifest_mismatch")
            if stage_info.st_dev != source_device:
                _fail("unsupported_filesystem")
            if copy_required:
                if copy_device is not None and copy_device != source_device:
                    _fail("unsupported_filesystem")
                copy_device = source_device
                copied_groups.append((main, children, expected, source_device))
            expected_groups.append((main, children, expected, source_device, copy_required))
        if (projected_entries > _manifest.MAX_ENTRIES
                or projected_path_bytes > _manifest.MAX_PATH_HEX_BYTES
                or projected_file_bytes > _manifest.MAX_TOTAL_HASH_BYTES):
            _fail()

        copy_name_state = [0]
        copy_state = {"bytes": 0}
        for main, children, expected, source_device in copied_groups:
            target_root_name = main["_target_components"][0]
            target_root_fd = _new_target_directory(stage_fd, target_root_name, source_device)
            root_info = _fstat(target_root_fd)
            identities = {(): (root_info.st_dev, root_info.st_ino)}
            main_skip = {b".accounts-v2"} | {
                _relative_components(child, main)[0] for child in children
            }
            try:
                main_records = records_by_root[main["id"]]
                main_children = _child_index(main_records)
                _copy_root_contents(store_fds[main["source_store"]], main, main_records,
                                    target_root_fd, main_children, main_skip, source_device, stage_info.st_dev,
                                    copy_name_state, identities, copy_state)
                if children:
                    container_fd = _new_target_directory(target_root_fd, b".accounts-v2", stage_info.st_dev)
                    try:
                        container_info = _fstat(container_fd)
                        identities[(b".accounts-v2",)] = (container_info.st_dev, container_info.st_ino)
                        for child in children:
                            child_records = records_by_root[child["id"]]
                            child_children = _child_index(child_records)
                            child_root_name = child["_target_components"][-1]
                            child_target_prefix = (b".accounts-v2", child_root_name)
                            _copy_file_record_tree(store_fds[child["source_store"]], child, child_records,
                                                   container_fd, child_children, child_root_name,
                                                   child_target_prefix,
                                                   source_device, stage_info.st_dev, copy_name_state,
                                                   identities, copy_state)
                    finally:
                        _close(container_fd)
                _apply_directory_metadata(stage_fd, target_root_name, expected, stage_info.st_dev, identities)
                target_identities[main["id"]] = identities
            finally:
                _close(target_root_fd)
            try:
                _fsync(stage_fd)
            except OSError:
                _fail()

        target_state = {"names": 0, "bytes": 0}
        for main, children, expected, source_device, copy_required in expected_groups:
            target_name = main["_target_components"][0]
            if copy_required:
                target_fd = _open(target_name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC
                                  | os.O_NOATIME, dir_fd=stage_fd)
            else:
                target_fd, _ = _open_source_root(store_fds["native"], main)
            try:
                target_info = _fstat(target_fd)
                if target_info.st_dev != source_device:
                    _fail("manifest_mismatch")
                _scan_target_root(target_fd, expected, source_device, target_state,
                                  target_identities[main["id"]] if copy_required else None,
                                  not copy_required)
                after = _fstat(target_fd)
                if _manifest.stat_signature(target_info) != _manifest.stat_signature(after):
                    _fail("manifest_mismatch")
                if copy_required:
                    try:
                        path_info = _stat(target_name, dir_fd=stage_fd, follow_symlinks=False)
                        reopened = _open(target_name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
                                         | os.O_CLOEXEC | os.O_NOATIME, dir_fd=stage_fd)
                    except OSError:
                        _fail("manifest_mismatch")
                    try:
                        if (_manifest.stat_signature(path_info) != _manifest.stat_signature(after)
                                or _manifest.stat_signature(_fstat(reopened)) != _manifest.stat_signature(after)):
                            _fail("manifest_mismatch")
                    finally:
                        _close(reopened)
            finally:
                _close(target_fd)

        for name, store_fd in store_fds.items():
            if _manifest.stat_signature(source_store_stats[name]) != _manifest.stat_signature(_fstat(store_fd)):
                _fail("manifest_mismatch")
        # Staging-root mtime/ctime changes when a private main root is added.
        # Its identity, permissions, owner, ACL, and pathname must still match.
        current_stage = _fstat(stage_fd)
        current_stage_acl = _manifest.acl_snapshot(stage_fd, True)
        _known_xattrs(stage_fd, True, current_stage_acl)
        if (current_stage.st_dev != stage_info.st_dev or current_stage.st_ino != stage_info.st_ino
                or current_stage.st_uid != stage_info.st_uid or current_stage.st_gid != stage_info.st_gid
                or stat.S_IMODE(current_stage.st_mode) != stat.S_IMODE(stage_info.st_mode)
                or current_stage_acl != {"access": None, "default": None}):
            _fail("target_collision")
        _known_xattrs(stage_fd, True, {"access": None, "default": None})
        try:
            stage_names, _ = _manifest.directory_names(stage_fd)
        except Exception:
            _fail("target_collision")
        expected_stage_names = sorted(main["_target_components"][0] for main, _children, _expected,
                                      _device in copied_groups)
        if stage_names != expected_stage_names:
            _fail("target_collision")
        try:
            stage_path_fd, stage_path_canonical = _open_absolute_directory(staging_root, no_atime=True)
        except Exception:
            _fail("target_collision")
        try:
            stage_path_info = _fstat(stage_path_fd)
            if (stage_path_canonical != stage_path or stage_path_info.st_dev != current_stage.st_dev
                    or stage_path_info.st_ino != current_stage.st_ino):
                _fail("target_collision")
        finally:
            _close(stage_path_fd)
        source_after_copy = _capture_source_signatures(
            store_fds, roots, records_by_root, groups, source_object["entry_count"])
        if source_after_copy != source_snapshot:
            _fail("manifest_mismatch")
        _verify_source_unchanged(stable_plan, store_paths, roots, source_manifest_bytes)
        source_after_validation = _capture_source_signatures(
            store_fds, roots, records_by_root, groups, source_object["entry_count"])
        if source_after_validation != source_snapshot:
            _fail("manifest_mismatch")
    finally:
        close_error = False
        for fd in store_fds.values():
            try:
                _close(fd)
            except OSError:
                close_error = True
        try:
            _close(stage_fd)
        except OSError:
            close_error = True
        if close_error:
            _fail()

    return {"status": "ok", "code": "staged_copy_verified"}


def copy_and_verify(source_manifest_bytes, plan, staging_root):
    """Copy a validated M2.2 source snapshot into an empty private stage root.

    This function is intentionally import-only. It does not publish, recover,
    clean up, or resume a stage, and no product call site invokes it before M2.4.
    Callers must provide only isolated synthetic test roots until the later
    transaction and quiescence gates are implemented.
    """
    try:
        return _copy_and_verify(source_manifest_bytes, plan, staging_root)
    except StagedCopyError:
        raise
    except Exception:
        _fail("staged_copy_refused")
