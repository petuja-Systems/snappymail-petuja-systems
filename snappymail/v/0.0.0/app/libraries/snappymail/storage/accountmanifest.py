#!/usr/bin/env python3
"""Build and verify private M2.2 account-storage manifests on Linux."""

import errno
import hashlib
import json
import os
import re
import stat
import struct
import sys


FORMAT = "petuja.email/account-storage-manifest"
VERSION = 1
CHUNK_BYTES = 1024 * 1024
MAX_PLAN_BYTES = 32 * 1024 * 1024
MAX_MANIFEST_BYTES = 128 * 1024 * 1024
MAX_ROOTS = 100000
MAX_ENTRIES = 200000
MAX_DEPTH = 64
MAX_COMPONENT_BYTES = 255
MAX_PATH_HEX_BYTES = 16 * 1024 * 1024
MAX_ENUMERATED_NAME_BYTES = MAX_PATH_HEX_BYTES // 2
MAX_FILE_BYTES = 16 * 1024 * 1024 * 1024
MAX_TOTAL_HASH_BYTES = 64 * 1024 * 1024 * 1024
MAX_ACL_ENTRIES = 4096
MAX_MOUNTINFO_BYTES = 16 * 1024 * 1024
MAX_MOUNTINFO_ENTRIES = 200000
MAX_FDINFO_BYTES = 4096
DIRECTORY_DOMAIN = b"petuja.email/account-storage-manifest/directory/v1\0"
ENTRY_DOMAIN = b"petuja.email/account-storage-manifest/entry/v1\0"


class ManifestError(Exception):
    def __init__(self, code="manifest_refused"):
        super().__init__(code)
        self.code = code


def fail(code="manifest_refused"):
    raise ManifestError(code)


def canonical_json(value):
    try:
        encoded = json.dumps(value, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
    except (TypeError, ValueError, UnicodeError):
        fail()
    if len(encoded) > MAX_MANIFEST_BYTES:
        fail()
    return encoded


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            fail()
        result[key] = value
    return result


def load_json(data):
    try:
        return json.loads(data.decode("ascii"), object_pairs_hook=unique_object,
                          parse_constant=lambda _value: fail())
    except ManifestError:
        raise
    except (UnicodeError, ValueError, TypeError):
        fail()


def exact_keys(value, expected):
    return isinstance(value, dict) and list(value.keys()) == expected


def absolute_parts(value, allow_root=False):
    if not isinstance(value, str) or not value.startswith("/") or "\0" in value:
        fail()
    encoded = os.fsencode(value)
    if encoded == b"/" and allow_root:
        return []
    if encoded.startswith(b"//") or encoded.endswith(b"/"):
        fail()
    parts = encoded.split(b"/")[1:]
    if any(part in (b"", b".", b"..") or len(part) > MAX_COMPONENT_BYTES for part in parts):
        fail()
    return parts


def canonical_absolute(parts):
    return b"/" + b"/".join(parts)


def directory_flags(no_atime=False):
    required = (os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC)
    if no_atime:
        required |= os.O_NOATIME
    return required


def open_absolute_directory(path, no_atime=False):
    parts = absolute_parts(path, allow_root=True)
    flags = directory_flags(no_atime=False)
    try:
        fd = os.open(b"/", flags)
        for index, part in enumerate(parts):
            next_flags = directory_flags(no_atime=no_atime and index == len(parts) - 1)
            next_fd = os.open(part, next_flags, dir_fd=fd)
            os.close(fd)
            fd = next_fd
        info = os.fstat(fd)
        if not stat.S_ISDIR(info.st_mode):
            os.close(fd)
            fail()
        return fd, canonical_absolute(parts)
    except ManifestError:
        raise
    except OSError:
        fail()


def private_parent(path):
    parts = absolute_parts(path)
    if not parts:
        fail()
    name = parts[-1]
    if len(name) == 0:
        fail()
    parent_fd, canonical_parent = open_absolute_directory(os.fsdecode(canonical_absolute(parts[:-1])))
    info = os.fstat(parent_fd)
    mode = stat.S_IMODE(info.st_mode)
    if (not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid()
            or mode & 0o077 or mode & 0o700 != 0o700 or mode & 0o7000):
        os.close(parent_fd)
        fail()
    return parent_fd, name, canonical_parent + b"/" + name


def within(path, root):
    return path == root or path.startswith(root.rstrip(b"/") + b"/")


def decode_mount_field(value):
    decoded = bytearray()
    index = 0
    while index < len(value):
        if value[index] != 0x5C:
            decoded.append(value[index])
            index += 1
            continue
        escaped = value[index + 1:index + 4]
        if (len(escaped) != 3 or any(byte < 0x30 or byte > 0x37 for byte in escaped)):
            fail()
        decoded.append(int(escaped, 8))
        index += 4
    return bytes(decoded)


def mountinfo_snapshot():
    descriptor = None
    chunks = bytearray()
    try:
        descriptor = os.open(b"/proc/self/mountinfo", os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW)
        while True:
            chunk = os.read(descriptor, min(65536, MAX_MOUNTINFO_BYTES + 1 - len(chunks)))
            if not chunk:
                break
            chunks.extend(chunk)
            if len(chunks) > MAX_MOUNTINFO_BYTES:
                fail()
    except ManifestError:
        raise
    except OSError:
        fail()
    finally:
        if descriptor is not None:
            try:
                os.close(descriptor)
            except OSError:
                fail()

    snapshot = bytes(chunks)
    lines = snapshot.splitlines()
    if not lines or len(lines) > MAX_MOUNTINFO_ENTRIES or not snapshot.endswith(b"\n"):
        fail()
    mount_ids = set()
    mountpoints = []
    for line in lines:
        before_separator, separator, after_separator = line.partition(b" - ")
        fields = before_separator.split()
        filesystem_fields = after_separator.split()
        if (not separator or len(fields) < 6 or len(filesystem_fields) < 3
                or len(fields[0]) > 20 or len(fields[1]) > 20
                or not fields[0].isdigit() or not fields[1].isdigit()
                or re.fullmatch(rb"[0-9]+:[0-9]+", fields[2]) is None):
            fail()
        mount_id = int(fields[0])
        if mount_id in mount_ids:
            fail()
        mount_ids.add(mount_id)
        decoded_root = decode_mount_field(fields[3])
        decoded_mountpoint = decode_mount_field(fields[4])
        for decoded_path in (decoded_root, decoded_mountpoint):
            if (not decoded_path.startswith(b"/") or b"\0" in decoded_path
                    or len(decoded_path) > MAX_PATH_HEX_BYTES
                    or os.path.normpath(decoded_path) != decoded_path):
                fail()
        mountpoints.append(decoded_mountpoint)
    return snapshot, tuple(mountpoints)


def descriptor_mount_id(target_fd):
    if not isinstance(target_fd, int) or isinstance(target_fd, bool) or target_fd < 0:
        fail()
    info_fd = None
    chunks = bytearray()
    try:
        info_path = b"/proc/self/fdinfo/" + str(target_fd).encode("ascii")
        info_fd = os.open(info_path, os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW)
        if not stat.S_ISREG(os.fstat(info_fd).st_mode):
            fail()
        while True:
            chunk = os.read(info_fd, min(4096, MAX_FDINFO_BYTES + 1 - len(chunks)))
            if not chunk:
                break
            chunks.extend(chunk)
            if len(chunks) > MAX_FDINFO_BYTES:
                fail()
    except ManifestError:
        raise
    except OSError:
        fail()
    finally:
        if info_fd is not None:
            try:
                os.close(info_fd)
            except OSError:
                fail()

    mount_ids = []
    for line in bytes(chunks).splitlines():
        key, separator, value = line.partition(b":")
        if key != b"mnt_id":
            continue
        value = value.strip()
        if not separator or re.fullmatch(rb"[0-9]{1,20}", value) is None:
            fail()
        mount_ids.append(int(value))
    if len(mount_ids) != 1 or mount_ids[0] <= 0:
        fail()
    return mount_ids[0]


def stat_signature(info):
    return (info.st_mode, info.st_uid, info.st_gid, info.st_dev, info.st_ino,
            info.st_nlink, info.st_size, info.st_atime_ns, info.st_mtime_ns, info.st_ctime_ns)


def bounded_names(entries, entry_limit, name_byte_limit):
    names = []
    name_bytes = 0
    try:
        for entry in entries:
            name = os.fsencode(entry.name)
            if (not name or name in (b".", b"..") or b"/" in name or b"\0" in name
                    or len(name) > MAX_COMPONENT_BYTES):
                fail()
            if len(names) >= entry_limit:
                fail()
            name_bytes += len(name)
            if name_bytes > name_byte_limit:
                fail()
            names.append(name)
    except OSError:
        fail()
    names.sort()
    for index in range(1, len(names)):
        if names[index - 1] == names[index]:
            fail()
    return names, name_bytes


def directory_names(fd, name_byte_limit=MAX_ENUMERATED_NAME_BYTES):
    scan_fd = None
    try:
        scan_fd = os.open(b".", directory_flags(no_atime=True), dir_fd=fd)
        with os.scandir(scan_fd) as entries:
            return bounded_names(entries, MAX_ENTRIES, name_byte_limit)
    except ManifestError:
        raise
    except OSError:
        fail()
    finally:
        if scan_fd is not None:
            try:
                os.close(scan_fd)
            except OSError:
                fail()


def open_relative_directory(store_fd, components, expected_device, expected_mount_id=None):
    current = os.dup(store_fd)
    try:
        store_mount_id = descriptor_mount_id(current)
        if expected_mount_id is None:
            expected_mount_id = store_mount_id
        elif store_mount_id != expected_mount_id:
            fail()
        for component in components:
            next_fd = os.open(component, directory_flags(no_atime=True), dir_fd=current)
            os.close(current)
            current = next_fd
            info = os.fstat(current)
            if (not stat.S_ISDIR(info.st_mode) or info.st_dev != expected_device
                    or descriptor_mount_id(current) != expected_mount_id):
                fail()
        return current
    except ManifestError:
        os.close(current)
        raise
    except OSError:
        os.close(current)
        fail()


def parse_components(value):
    if not isinstance(value, list) or not value or len(value) > MAX_DEPTH:
        fail()
    components = []
    for part in value:
        if not isinstance(part, str) or not re.fullmatch(r"(?:[0-9a-f]{2}){1,255}", part):
            fail()
        raw = bytes.fromhex(part)
        if raw in (b".", b"..") or b"/" in raw or b"\0" in raw or len(raw) > MAX_COMPONENT_BYTES:
            fail()
        components.append(raw)
    return components


def validate_plan(plan):
    if (not exact_keys(plan, ["operation", "side", "artifact_path", "stores", "roots"])
            or plan["operation"] not in ("create", "verify")
            or plan["side"] not in ("source", "target")
            or not isinstance(plan["artifact_path"], str)
            or not exact_keys(plan["stores"], ["legacy", "native"])
            or not isinstance(plan["roots"], list) or len(plan["roots"]) > MAX_ROOTS):
        fail()
    store_paths = {}
    for label in ("legacy", "native"):
        store_paths[label] = absolute_parts(plan["stores"][label])
    for path in (plan["artifact_path"],):
        absolute_parts(path)

    roots = []
    seen_ids = set()
    seen_side_paths = {"source": set(), "target": set()}
    expected_id = 1
    for value in plan["roots"]:
        if not exact_keys(value, ["id", "kind", "parent", "source_store", "source_path",
                                  "target_store", "target_path"]):
            fail()
        root_id = value["id"]
        if not isinstance(root_id, str) or root_id != "r%08d" % expected_id:
            fail()
        expected_id += 1
        if root_id in seen_ids or value["kind"] not in ("main", "child"):
            fail()
        seen_ids.add(root_id)
        if value["source_store"] not in ("legacy", "native") or value["target_store"] != "native":
            fail()
        if value["kind"] == "main":
            if value["parent"] is not None:
                fail()
        elif (not isinstance(value["parent"], str) or value["parent"] == root_id):
            fail()
        source_parts = parse_components(value["source_path"])
        target_parts = parse_components(value["target_path"])
        source_key = (value["source_store"], tuple(source_parts))
        target_key = (value["target_store"], tuple(target_parts))
        if source_key in seen_side_paths["source"] or target_key in seen_side_paths["target"]:
            fail()
        seen_side_paths["source"].add(source_key)
        seen_side_paths["target"].add(target_key)
        roots.append({
            "id": root_id,
            "kind": value["kind"],
            "parent": value["parent"],
            "source_store": value["source_store"],
            "source_path_hex": value["source_path"],
            "target_store": value["target_store"],
            "target_path_hex": value["target_path"],
            "_source_components": source_parts,
            "_target_components": target_parts,
        })
    root_by_id = {root["id"]: root for root in roots}
    for root in roots:
        if root["parent"] is not None:
            parent = root_by_id.get(root["parent"])
            if (parent is None or parent["kind"] != "main"
                    or parent["source_store"] != root["source_store"]
                    or parent["target_store"] != root["target_store"]
                    or root["_source_components"][:len(parent["_source_components"])] != parent["_source_components"]
                    or len(root["_source_components"]) not in (len(parent["_source_components"]) + 1,
                                                               len(parent["_source_components"]) + 2)
                    or (len(root["_source_components"]) == len(parent["_source_components"]) + 2
                        and root["_source_components"][len(parent["_source_components"])] != b".accounts-v2")
                    or root["_target_components"][:len(parent["_target_components"])] != parent["_target_components"]
                    or len(root["_target_components"]) != len(parent["_target_components"]) + 2
                    or root["_target_components"][len(parent["_target_components"])] != b".accounts-v2"):
                fail()
    return store_paths, roots


def acl_entries(fd, name):
    try:
        raw = os.getxattr(fd, name)
    except OSError as error:
        if error.errno == errno.ENODATA:
            return None
        fail()
    if len(raw) < 4 or (len(raw) - 4) % 8 or (len(raw) - 4) // 8 > MAX_ACL_ENTRIES:
        fail()
    if struct.unpack_from("<I", raw, 0)[0] != 2:
        fail()
    tags = {1: "user_obj", 2: "user", 4: "group_obj", 8: "group", 16: "mask", 32: "other"}
    entries = []
    prior = None
    seen = set()
    named = False
    for offset in range(4, len(raw), 8):
        tag_value, permissions, qualifier = struct.unpack_from("<HHI", raw, offset)
        tag = tags.get(tag_value)
        if tag is None or permissions & ~7:
            fail()
        if tag in ("user_obj", "group_obj", "mask", "other"):
            if qualifier != 0xFFFFFFFF:
                fail()
            identity = None
            sort_id = -1
        else:
            if qualifier == 0xFFFFFFFF:
                fail()
            identity = qualifier
            sort_id = qualifier
            named = True
        ordering = (tag_value, sort_id)
        if prior is not None and ordering <= prior:
            fail()
        prior = ordering
        if tag in ("user_obj", "group_obj", "mask", "other"):
            if tag in seen:
                fail()
        else:
            key = (tag, identity)
            if key in seen:
                fail()
            seen.add(key)
        entries.append([tag, identity, permissions])
    base = [entry[0] for entry in entries]
    for required in ("user_obj", "group_obj", "other"):
        if base.count(required) != 1:
            fail()
    if named and base.count("mask") != 1:
        fail()
    return entries


def acl_snapshot(fd, is_directory):
    access = acl_entries(fd, "system.posix_acl_access")
    default = acl_entries(fd, "system.posix_acl_default") if is_directory else None
    return {"access": access, "default": default}


def metadata(info, acl):
    seconds, nanoseconds = divmod(info.st_mtime_ns, 1000000000)
    return {
        "size": info.st_size if stat.S_ISREG(info.st_mode) else None,
        "children": None,
        "mode": stat.S_IMODE(info.st_mode),
        "uid": info.st_uid,
        "gid": info.st_gid,
        "acl": acl,
        "device": str(info.st_dev),
        "inode": str(info.st_ino),
        "links": str(info.st_nlink),
        "mtime_seconds": seconds,
        "mtime_nanoseconds": nanoseconds,
    }


def record_without_digest(root_id, relative, kind, info, acl, children=None):
    values = metadata(info, acl)
    values["children"] = len(children) if children is not None else None
    return {
        "root": root_id,
        "path_hex": [part.hex() for part in relative],
        "type": kind,
        "size": values["size"],
        "children": values["children"],
        "mode": values["mode"],
        "uid": values["uid"],
        "gid": values["gid"],
        "acl": values["acl"],
        "device": values["device"],
        "inode": values["inode"],
        "links": values["links"],
        "mtime_seconds": values["mtime_seconds"],
        "mtime_nanoseconds": values["mtime_nanoseconds"],
    }


def measure_root(root_id, root_fd, expected_device, expected_mount_id, state, snapshot):
    def visit(fd, relative, depth):
        if depth > MAX_DEPTH:
            fail()
        before = os.fstat(fd)
        if (not stat.S_ISDIR(before.st_mode) or before.st_dev != expected_device
                or descriptor_mount_id(fd) != expected_mount_id):
            fail()
        acl_before = acl_snapshot(fd, True)
        names_before, names_bytes = directory_names(
            fd, MAX_ENUMERATED_NAME_BYTES - state["directory_name_bytes"])
        state["directory_name_bytes"] += names_bytes
        directory_key = (root_id, relative)
        snapshot[directory_key] = ("directory", stat_signature(before), acl_before, tuple(names_before))
        for name in names_before:
            next_relative = relative + (name,)
            state["path_bytes"] += sum(len(part) * 2 for part in next_relative)
            if state["path_bytes"] > MAX_PATH_HEX_BYTES:
                fail()
            try:
                path_info = os.stat(name, dir_fd=fd, follow_symlinks=False)
            except OSError:
                fail()
            state["entries"] += 1
            if state["entries"] > MAX_ENTRIES or path_info.st_dev != expected_device:
                fail()
            if stat.S_ISDIR(path_info.st_mode):
                if depth >= MAX_DEPTH:
                    fail()
                try:
                    child_fd = os.open(name, directory_flags(no_atime=True), dir_fd=fd)
                except OSError:
                    fail()
                try:
                    child_info = os.fstat(child_fd)
                    if (stat_signature(path_info) != stat_signature(child_info)
                            or descriptor_mount_id(child_fd) != expected_mount_id):
                        fail()
                    visit(child_fd, next_relative, depth + 1)
                    try:
                        path_after = os.stat(name, dir_fd=fd, follow_symlinks=False)
                    except OSError:
                        fail()
                    if stat_signature(path_after) != stat_signature(os.fstat(child_fd)):
                        fail()
                finally:
                    os.close(child_fd)
            elif stat.S_ISREG(path_info.st_mode):
                if path_info.st_nlink != 1 or path_info.st_size < 0 or path_info.st_size > MAX_FILE_BYTES:
                    fail()
                state["bytes_hashed"] += path_info.st_size
                if state["bytes_hashed"] > MAX_TOTAL_HASH_BYTES:
                    fail()
                flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK | os.O_NOATIME
                try:
                    file_fd = os.open(name, flags, dir_fd=fd)
                except OSError:
                    fail()
                try:
                    file_info = os.fstat(file_fd)
                    if (not stat.S_ISREG(file_info.st_mode) or file_info.st_nlink != 1
                            or stat_signature(path_info) != stat_signature(file_info)
                            or file_info.st_dev != expected_device
                            or descriptor_mount_id(file_fd) != expected_mount_id):
                        fail()
                    acl_file = acl_snapshot(file_fd, False)
                    file_after = os.fstat(file_fd)
                    acl_after = acl_snapshot(file_fd, False)
                    try:
                        path_after = os.stat(name, dir_fd=fd, follow_symlinks=False)
                    except OSError:
                        fail()
                    if (stat_signature(file_info) != stat_signature(file_after)
                            or acl_file != acl_after or stat_signature(path_after) != stat_signature(file_after)):
                        fail()
                    snapshot[(root_id, next_relative)] = ("file", stat_signature(file_info), acl_file)
                finally:
                    os.close(file_fd)
            else:
                fail()
        names_after, _names_after_bytes = directory_names(fd)
        after = os.fstat(fd)
        acl_after = acl_snapshot(fd, True)
        if (names_before != names_after or stat_signature(before) != stat_signature(after)
                or acl_before != acl_after):
            fail()

    visit(root_fd, (), 0)


def entry_digest(record):
    return hashlib.sha256(ENTRY_DOMAIN + canonical_json(record)).hexdigest()


def inspect_root(root_id, root_fd, expected_device, expected_mount_id, entry_state, baseline):
    records = []

    def visit(fd, relative, depth):
        if depth > MAX_DEPTH or entry_state["entries"] > MAX_ENTRIES:
            fail()
        before = os.fstat(fd)
        if (not stat.S_ISDIR(before.st_mode) or before.st_dev != expected_device
                or descriptor_mount_id(fd) != expected_mount_id):
            fail()
        acl_before = acl_snapshot(fd, True)
        names_before, names_bytes = directory_names(
            fd, MAX_ENUMERATED_NAME_BYTES - entry_state["directory_name_bytes"])
        entry_state["directory_name_bytes"] += names_bytes
        directory_key = (root_id, relative)
        if baseline.get(directory_key) != ("directory", stat_signature(before), acl_before, tuple(names_before)):
            fail()
        child_records = []
        for name in names_before:
            next_relative = relative + (name,)
            entry_state["path_bytes"] += sum(len(part) * 2 for part in next_relative)
            if entry_state["path_bytes"] > MAX_PATH_HEX_BYTES:
                fail()
            try:
                path_info = os.stat(name, dir_fd=fd, follow_symlinks=False)
            except OSError:
                fail()
            entry_state["entries"] += 1
            if entry_state["entries"] > MAX_ENTRIES or path_info.st_dev != expected_device:
                fail()
            if stat.S_ISDIR(path_info.st_mode):
                if depth >= MAX_DEPTH:
                    fail()
                try:
                    child_fd = os.open(name, directory_flags(no_atime=True), dir_fd=fd)
                except OSError:
                    fail()
                try:
                    child_info = os.fstat(child_fd)
                    if (not stat.S_ISDIR(child_info.st_mode) or stat_signature(path_info) != stat_signature(child_info)
                            or child_info.st_dev != expected_device
                            or descriptor_mount_id(child_fd) != expected_mount_id):
                        fail()
                    child_record = visit(child_fd, next_relative, depth + 1)
                    try:
                        path_after = os.stat(name, dir_fd=fd, follow_symlinks=False)
                    except OSError:
                        fail()
                    if stat_signature(path_after) != stat_signature(os.fstat(child_fd)):
                        fail()
                finally:
                    os.close(child_fd)
            elif stat.S_ISREG(path_info.st_mode):
                if path_info.st_nlink != 1 or path_info.st_size < 0 or path_info.st_size > MAX_FILE_BYTES:
                    fail()
                entry_state["bytes_hashed"] += path_info.st_size
                if entry_state["bytes_hashed"] > MAX_TOTAL_HASH_BYTES:
                    fail()
                flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK | os.O_NOATIME
                try:
                    file_fd = os.open(name, flags, dir_fd=fd)
                except OSError:
                    fail()
                try:
                    file_before = os.fstat(file_fd)
                    if (not stat.S_ISREG(file_before.st_mode) or file_before.st_nlink != 1
                            or stat_signature(path_info) != stat_signature(file_before)
                            or file_before.st_dev != expected_device
                            or descriptor_mount_id(file_fd) != expected_mount_id):
                        fail()
                    acl_file_before = acl_snapshot(file_fd, False)
                    if baseline.get((root_id, next_relative)) != ("file", stat_signature(file_before), acl_file_before):
                        fail()
                    digest = hashlib.sha256()
                    read_bytes = 0
                    while True:
                        try:
                            chunk = os.read(file_fd, CHUNK_BYTES)
                        except OSError:
                            fail()
                        if not chunk:
                            break
                        read_bytes += len(chunk)
                        if read_bytes > file_before.st_size or read_bytes > MAX_FILE_BYTES:
                            fail()
                        digest.update(chunk)
                    file_after = os.fstat(file_fd)
                    acl_file_after = acl_snapshot(file_fd, False)
                    try:
                        path_after = os.stat(name, dir_fd=fd, follow_symlinks=False)
                    except OSError:
                        fail()
                    if (read_bytes != file_before.st_size or stat_signature(file_before) != stat_signature(file_after)
                            or acl_file_before != acl_file_after or stat_signature(path_after) != stat_signature(file_after)):
                        fail()
                    child_record = record_without_digest(root_id, next_relative, "file", file_after, acl_file_after)
                    child_record["sha256"] = digest.hexdigest()
                    entry_state["files"] += 1
                finally:
                    os.close(file_fd)
            else:
                fail()
            records.append(child_record)
            child_records.append((name, child_record))

        names_after, _names_after_bytes = directory_names(fd)
        after = os.fstat(fd)
        acl_after = acl_snapshot(fd, True)
        if (names_before != names_after or stat_signature(before) != stat_signature(after)
                or acl_before != acl_after):
            fail()
        record = record_without_digest(root_id, relative, "directory", after, acl_after, child_records)
        directory_payload = {
            "entry": record,
            "children": [[name.hex(), entry_digest(child)] for name, child in child_records],
        }
        record["sha256"] = hashlib.sha256(DIRECTORY_DOMAIN + canonical_json(directory_payload)).hexdigest()
        entry_state["directories"] += 1
        return record

    root_record = visit(root_fd, (), 0)
    records.append(root_record)
    return root_record, records


def open_artifact(path, for_write):
    parent_fd, name, canonical = private_parent(path)
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC | os.O_NOATIME
    if for_write:
        flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC
        try:
            fd = os.open(name, flags, 0o600, dir_fd=parent_fd)
        except OSError:
            os.close(parent_fd)
            fail()
        created = None
        try:
            created = os.fstat(fd)
            os.fchmod(fd, 0o600)
            info = os.fstat(fd)
            if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                    or stat.S_IMODE(info.st_mode) != 0o600 or info.st_nlink != 1
                    or info.st_dev != created.st_dev or info.st_ino != created.st_ino):
                fail()
        except Exception:
            try:
                if created is not None:
                    current = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
                    if current.st_dev == created.st_dev and current.st_ino == created.st_ino:
                        os.unlink(name, dir_fd=parent_fd)
                        os.fsync(parent_fd)
            except Exception:
                pass
            os.close(fd)
            os.close(parent_fd)
            fail()
        return parent_fd, name, canonical, fd
    try:
        info = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                or stat.S_IMODE(info.st_mode) & 0o077 or stat.S_IMODE(info.st_mode) & 0o7000
                or not stat.S_IMODE(info.st_mode) & 0o400 or info.st_nlink != 1
                or info.st_size < 0 or info.st_size > MAX_MANIFEST_BYTES):
            fail()
        fd = os.open(name, flags, dir_fd=parent_fd)
        opened = os.fstat(fd)
        if stat_signature(info) != stat_signature(opened):
            os.close(fd)
            fail()
        return parent_fd, name, canonical, fd
    except ManifestError:
        os.close(parent_fd)
        raise
    except OSError:
        os.close(parent_fd)
        fail()


def read_artifact(path):
    parent_fd, name, canonical, fd = open_artifact(path, False)
    try:
        before = os.fstat(fd)
        chunks = []
        total = 0
        while True:
            try:
                chunk = os.read(fd, CHUNK_BYTES)
            except OSError:
                fail()
            if not chunk:
                break
            total += len(chunk)
            if total > MAX_MANIFEST_BYTES:
                fail()
            chunks.append(chunk)
        after = os.fstat(fd)
        try:
            path_after = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
        except OSError:
            fail()
        if (stat_signature(before) != stat_signature(after)
                or stat_signature(path_after) != stat_signature(after) or total != after.st_size):
            fail()
        data = b"".join(chunks)
        parsed = load_json(data)
        if not isinstance(parsed, dict) or parsed.get("format") != FORMAT or parsed.get("version") != VERSION:
            fail()
        if canonical_json(parsed) != data:
            fail()
        return data
    finally:
        os.close(fd)
        os.close(parent_fd)


def validate_manifest_object(manifest, side, roots):
    top_keys = ["format", "version", "side", "algorithm", "root_count", "entry_count",
                "file_count", "directory_count", "bytes_hashed", "roots", "entries"]
    if not exact_keys(manifest, top_keys):
        fail()
    if (manifest["format"] != FORMAT or type(manifest["version"]) is not int or manifest["version"] != VERSION
            or manifest["side"] != side or manifest["algorithm"] != "sha-256"):
        fail("manifest_mismatch")
    for field in ("root_count", "entry_count", "file_count", "directory_count", "bytes_hashed"):
        if type(manifest[field]) is not int or manifest[field] < 0:
            fail()
    manifest_roots = manifest["roots"]
    records = manifest["entries"]
    if (not isinstance(manifest_roots, list) or len(manifest_roots) != len(roots)
            or len(manifest_roots) > MAX_ROOTS or not isinstance(records, list)
            or len(records) > MAX_ENTRIES or manifest["root_count"] != len(roots)
            or manifest["entry_count"] != len(records) or manifest["file_count"] > len(records)
            or manifest["directory_count"] > len(records) or manifest["bytes_hashed"] > MAX_TOTAL_HASH_BYTES):
        fail()

    root_keys = ["id", "kind", "parent", "source_store", "source_path_hex", "target_store",
                 "target_path_hex", "entry_count", "tree_sha256"]
    roots_by_id = {}
    for index, (entry, root) in enumerate(zip(manifest_roots, roots)):
        expected_mapping = {
            "id": root["id"],
            "kind": root["kind"],
            "parent": root["parent"],
            "source_store": root["source_store"],
            "source_path_hex": root["source_path_hex"],
            "target_store": root["target_store"],
            "target_path_hex": root["target_path_hex"],
        }
        if (not exact_keys(entry, root_keys)
                or any(entry[key] != expected_mapping[key] for key in expected_mapping)
                or type(entry["entry_count"]) is not int or entry["entry_count"] < 1
                or entry["entry_count"] > MAX_ENTRIES
                or not isinstance(entry["tree_sha256"], str)
                or re.fullmatch(r"[0-9a-f]{64}", entry["tree_sha256"]) is None):
            fail("manifest_mismatch")
        if entry["id"] in roots_by_id:
            fail()
        roots_by_id[entry["id"]] = {"entry": entry, "count": 0, "root_record": None}

    entry_keys = ["root", "path_hex", "type", "size", "children", "mode", "uid", "gid", "acl",
                  "device", "inode", "links", "mtime_seconds", "mtime_nanoseconds", "sha256"]
    records_by_key = {}
    root_order = {root["id"]: index for index, root in enumerate(roots)}
    path_hex_bytes = 0
    file_count = 0
    directory_count = 0
    bytes_hashed = 0
    order_keys = []
    for entry in records:
        if not exact_keys(entry, entry_keys):
            fail()
        root_id = entry["root"]
        root_state = roots_by_id.get(root_id)
        if root_state is None:
            fail()
        components = entry["path_hex"]
        if not isinstance(components, list) or len(components) > MAX_DEPTH:
            fail()
        if components:
            parsed_components = parse_components(components)
        else:
            parsed_components = []
        if not isinstance(entry["type"], str) or entry["type"] not in ("file", "directory"):
            fail()
        if entry["type"] == "directory":
            if entry["size"] is not None or type(entry["children"]) is not int or entry["children"] < 0:
                fail()
            directory_count += 1
        else:
            if (not parsed_components or type(entry["size"]) is not int or entry["size"] < 0
                    or entry["size"] > MAX_FILE_BYTES or entry["children"] is not None):
                fail()
            file_count += 1
            bytes_hashed += entry["size"]
        if (type(entry["mode"]) is not int or not 0 <= entry["mode"] <= 0o7777
                or type(entry["uid"]) is not int or not 0 <= entry["uid"] <= 0xFFFFFFFF
                or type(entry["gid"]) is not int or not 0 <= entry["gid"] <= 0xFFFFFFFF
                or type(entry["mtime_seconds"]) is not int or not -(1 << 63) <= entry["mtime_seconds"] < (1 << 63)
                or type(entry["mtime_nanoseconds"]) is not int or not 0 <= entry["mtime_nanoseconds"] < 1000000000
                or not isinstance(entry["sha256"], str) or re.fullmatch(r"[0-9a-f]{64}", entry["sha256"]) is None):
            fail()
        for field in ("device", "inode", "links"):
            value = entry[field]
            if (not isinstance(value, str) or len(value) > 20 or re.fullmatch(r"(?:0|[1-9][0-9]*)", value) is None
                    or int(value) > 0xFFFFFFFFFFFFFFFF):
                fail()
        acl = entry["acl"]
        if not exact_keys(acl, ["access", "default"]):
            fail()
        for name in ("access", "default"):
            acl_list = acl[name]
            if acl_list is None:
                continue
            if name == "default" and entry["type"] != "directory":
                fail()
            if not isinstance(acl_list, list) or len(acl_list) < 3 or len(acl_list) > MAX_ACL_ENTRIES:
                fail()
            tag_order = {"user_obj": 1, "user": 2, "group_obj": 4, "group": 8, "mask": 16, "other": 32}
            prior = None
            tag_counts = {}
            has_named = False
            seen_acl = set()
            for acl_entry in acl_list:
                if not isinstance(acl_entry, list) or len(acl_entry) != 3:
                    fail()
                tag, identity, permissions = acl_entry
                if tag not in tag_order or type(permissions) is not int or not 0 <= permissions <= 7:
                    fail()
                if tag in ("user_obj", "group_obj", "mask", "other"):
                    if identity is not None:
                        fail()
                    sort_id = -1
                    if tag in seen_acl:
                        fail()
                    seen_acl.add(tag)
                else:
                    if type(identity) is not int or not 0 <= identity < 0xFFFFFFFF:
                        fail()
                    sort_id = identity
                    key = (tag, identity)
                    if key in seen_acl:
                        fail()
                    seen_acl.add(key)
                    has_named = True
                ordering = (tag_order[tag], sort_id)
                if prior is not None and ordering <= prior:
                    fail()
                prior = ordering
                tag_counts[tag] = tag_counts.get(tag, 0) + 1
            if any(tag_counts.get(required, 0) != 1 for required in ("user_obj", "group_obj", "other")):
                fail()
            if has_named and tag_counts.get("mask", 0) != 1:
                fail()
        raw_path = tuple(parsed_components)
        key = (root_id, raw_path)
        if key in records_by_key:
            fail()
        records_by_key[key] = entry
        root_state["count"] += 1
        if not raw_path:
            if entry["type"] != "directory" or root_state["root_record"] is not None:
                fail()
            root_state["root_record"] = entry
        path_hex_bytes += sum(len(part) * 2 for part in raw_path)
        if path_hex_bytes > MAX_PATH_HEX_BYTES:
            fail()
        order_keys.append((root_order[root_id], raw_path))
    if (file_count != manifest["file_count"] or directory_count != manifest["directory_count"]
            or bytes_hashed != manifest["bytes_hashed"] or file_count + directory_count != len(records)
            or directory_count < len(roots) or order_keys != sorted(order_keys)):
        fail()

    direct_children = {}
    for (root_id, raw_path), entry in records_by_key.items():
        root_state = roots_by_id[root_id]
        if raw_path:
            parent_key = (root_id, raw_path[:-1])
            parent = records_by_key.get(parent_key)
            if parent is None or parent["type"] != "directory":
                fail()
            direct_children[parent_key] = direct_children.get(parent_key, 0) + 1
        if not raw_path:
            if entry["sha256"] != root_state["entry"]["tree_sha256"]:
                fail("manifest_mismatch")
    for (root_id, raw_path), entry in records_by_key.items():
        root_state = roots_by_id[root_id]
        if entry["type"] == "directory" and entry["children"] != direct_children.get((root_id, raw_path), 0):
            fail()
    for root_id, root_state in roots_by_id.items():
        if (root_state["count"] != root_state["entry"]["entry_count"]
                or root_state["root_record"] is None):
            fail()


def write_artifact(path, data):
    parent_fd, name, _canonical, fd = open_artifact(path, True)
    created_info = os.fstat(fd)
    try:
        position = 0
        while position < len(data):
            try:
                written = os.write(fd, data[position:position + CHUNK_BYTES])
            except OSError:
                fail()
            if written <= 0:
                fail()
            position += written
        os.fsync(fd)
        after = os.fstat(fd)
        try:
            path_after = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
        except OSError:
            fail()
        if (stat_signature(after) != stat_signature(path_after) or after.st_ino != created_info.st_ino
                or after.st_dev != created_info.st_dev or after.st_size != len(data)):
            fail()
        os.fsync(parent_fd)
    except Exception:
        try:
            current = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
            if current.st_dev == created_info.st_dev and current.st_ino == created_info.st_ino:
                os.unlink(name, dir_fd=parent_fd)
                os.fsync(parent_fd)
        except OSError:
            pass
        raise
    finally:
        os.close(fd)
        os.close(parent_fd)


def require_absent_private_artifact(path):
    parent_fd, name, _canonical = private_parent(path)
    try:
        try:
            os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
        except FileNotFoundError:
            return
        fail()
    except ManifestError:
        raise
    except OSError:
        fail()
    finally:
        os.close(parent_fd)


def build_manifest(plan, store_paths, roots):
    side = plan["side"]
    artifact = os.fsencode(plan["artifact_path"])
    canonical_artifact = os.path.normpath(artifact)
    if canonical_artifact != artifact:
        fail()
    store_names = {}
    for name, parts in store_paths.items():
        store_names[name] = canonical_absolute(parts)
    if any(within(artifact, root) for root in store_names.values()):
        fail()
    # st_dev is identical on same-device bind mounts, so require a readable,
    # valid mount table and reject every mount nested below a designated store.
    mountinfo_before, mountpoints = mountinfo_snapshot()
    if any(mountpoint != store_path and within(mountpoint, store_path)
           for store_path in store_names.values() for mountpoint in mountpoints):
        fail()

    selected_store_by_root = {}
    for root in roots:
        selected_store_by_root[root["id"]] = root[side + "_store"]
    store_fds = {}
    store_stats = {}
    try:
        for name in sorted(set(selected_store_by_root.values())):
            fd, canonical = open_absolute_directory(os.fsdecode(store_names[name]))
            if canonical != store_names[name]:
                os.close(fd)
                fail()
            store_fds[name] = fd
            store_stats[name] = os.fstat(fd)

        def open_root(root):
            store_name = selected_store_by_root[root["id"]]
            components = root["_" + side + "_components"]
            store_info = os.fstat(store_fds[store_name])
            store_mount_id = descriptor_mount_id(store_fds[store_name])
            root_fd = open_relative_directory(store_fds[store_name], components, store_info.st_dev,
                                              store_mount_id)
            root_info = os.fstat(root_fd)
            if (not stat.S_ISDIR(root_info.st_mode) or root_info.st_dev != store_info.st_dev
                    or descriptor_mount_id(root_fd) != store_mount_id):
                os.close(root_fd)
                fail()
            return store_name, components, store_info, store_mount_id, root_fd, root_info

        def close_and_recheck_root(store_name, components, store_info, store_mount_id, root_fd, root_info):
            root_after = os.fstat(root_fd)
            if stat_signature(root_info) != stat_signature(root_after):
                fail()
            verify_fd = open_relative_directory(store_fds[store_name], components, store_info.st_dev,
                                                store_mount_id)
            try:
                if (stat_signature(root_after) != stat_signature(os.fstat(verify_fd))
                        or descriptor_mount_id(verify_fd) != store_mount_id):
                    fail()
            finally:
                os.close(verify_fd)

        measure_state = {"entries": 0, "bytes_hashed": 0, "path_bytes": 0, "directory_name_bytes": 0}
        baseline = {}
        for root in roots:
            store_name, components, store_info, store_mount_id, root_fd, root_info = open_root(root)
            try:
                measure_state["entries"] += 1
                if measure_state["entries"] > MAX_ENTRIES:
                    fail()
                measure_root(root["id"], root_fd, store_info.st_dev, store_mount_id, measure_state, baseline)
                close_and_recheck_root(store_name, components, store_info, store_mount_id, root_fd, root_info)
            finally:
                os.close(root_fd)

        entry_state = {"entries": 0, "files": 0, "directories": 0, "bytes_hashed": 0,
                       "path_bytes": 0, "directory_name_bytes": 0}
        manifest_roots = []
        all_records = []
        for root in roots:
            store_name, components, store_info, store_mount_id, root_fd, root_info = open_root(root)
            try:
                entry_state["entries"] += 1
                if entry_state["entries"] > MAX_ENTRIES:
                    fail()
                root_record, records = inspect_root(root["id"], root_fd, store_info.st_dev, store_mount_id,
                                                    entry_state, baseline)
                close_and_recheck_root(store_name, components, store_info, store_mount_id, root_fd, root_info)
            finally:
                os.close(root_fd)
            manifest_roots.append({
                "id": root["id"],
                "kind": root["kind"],
                "parent": root["parent"],
                "source_store": root["source_store"],
                "source_path_hex": root["source_path_hex"],
                "target_store": root["target_store"],
                "target_path_hex": root["target_path_hex"],
                "entry_count": len(records),
                "tree_sha256": root_record["sha256"],
            })
            all_records.extend(records)

        final_state = {"entries": 0, "bytes_hashed": 0, "path_bytes": 0, "directory_name_bytes": 0}
        final_snapshot = {}
        for root in roots:
            store_name, components, store_info, store_mount_id, root_fd, root_info = open_root(root)
            try:
                final_state["entries"] += 1
                if final_state["entries"] > MAX_ENTRIES:
                    fail()
                measure_root(root["id"], root_fd, store_info.st_dev, store_mount_id, final_state, final_snapshot)
                close_and_recheck_root(store_name, components, store_info, store_mount_id, root_fd, root_info)
            finally:
                os.close(root_fd)
        if (baseline != final_snapshot or entry_state["entries"] != measure_state["entries"]
                or entry_state["files"] + entry_state["directories"] != entry_state["entries"]
                or entry_state["bytes_hashed"] != measure_state["bytes_hashed"]):
            fail()
        for name, fd in store_fds.items():
            if stat_signature(store_stats[name]) != stat_signature(os.fstat(fd)):
                fail()
        if mountinfo_snapshot()[0] != mountinfo_before:
            fail()
    finally:
        for fd in store_fds.values():
            os.close(fd)

    root_order = {root["id"]: index for index, root in enumerate(roots)}
    all_records.sort(key=lambda record: (root_order[record["root"]], tuple(bytes.fromhex(part) for part in record["path_hex"])))
    manifest = {
        "format": FORMAT,
        "version": VERSION,
        "side": side,
        "algorithm": "sha-256",
        "root_count": len(manifest_roots),
        "entry_count": entry_state["entries"],
        "file_count": entry_state["files"],
        "directory_count": entry_state["directories"],
        "bytes_hashed": entry_state["bytes_hashed"],
        "roots": manifest_roots,
        "entries": all_records,
    }
    return manifest


def process(data):
    if sys.platform != "linux" or struct.calcsize("P") != 8:
        fail("unsupported_platform_or_runtime")
    required = ("O_NOFOLLOW", "O_NOATIME", "O_DIRECTORY", "O_CLOEXEC", "O_NONBLOCK")
    if any(not hasattr(os, item) for item in required):
        fail("unsupported_platform_or_runtime")
    if (os.open not in os.supports_dir_fd or os.stat not in os.supports_dir_fd
            or os.stat not in os.supports_follow_symlinks or os.scandir not in os.supports_fd
            or not callable(getattr(os, "getxattr", None))):
        fail("unsupported_platform_or_runtime")
    plan = load_json(data)
    store_paths, roots = validate_plan(plan)
    artifact_path = plan["artifact_path"]
    artifact_parts = absolute_parts(artifact_path)
    artifact_canonical = canonical_absolute(artifact_parts)
    store_names = {name: canonical_absolute(parts) for name, parts in store_paths.items()}
    if any(within(artifact_canonical, root) for root in store_names.values()):
        fail()

    existing = None
    if plan["operation"] == "verify":
        existing = read_artifact(artifact_path)
        parsed = load_json(existing)
        validate_manifest_object(parsed, plan["side"], roots)
    else:
        require_absent_private_artifact(artifact_path)

    manifest = build_manifest(plan, store_paths, roots)
    encoded = canonical_json(manifest)
    if plan["operation"] == "verify":
        if existing != encoded:
            fail("manifest_mismatch")
        code = "manifest_verified"
    else:
        write_artifact(artifact_path, encoded)
        code = "manifest_created"
    return {
        "status": "ok",
        "code": code,
    }


def main():
    raw = sys.stdin.buffer.read(MAX_PLAN_BYTES + 1)
    if len(raw) > MAX_PLAN_BYTES:
        fail()
    result = process(raw)
    sys.stdout.buffer.write(canonical_json(result))
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except ManifestError as error:
        response = {"status": "error", "code": error.code}
        sys.stdout.buffer.write(canonical_json(response))
        raise SystemExit(1 if error.code != "unsupported_platform_or_runtime" else 3)
    except Exception:
        sys.stdout.buffer.write(canonical_json({"status": "error", "code": "manifest_refused"}))
        raise SystemExit(1)
