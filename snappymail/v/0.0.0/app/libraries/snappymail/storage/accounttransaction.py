#!/usr/bin/env python3
"""Private, import-only M2.4 transaction-v1/v2 primitives for synthetic rehearsal.

There is deliberately no command-line entry point or application caller. The
repository has no service-admission attestation capable of proving global
quiescence, so callers must not use these mutators against live account data.
"""

import errno
import ctypes
import fcntl
import hashlib
import hmac
import importlib.util
import json
import os
import re
import secrets
import base64
import shutil
import stat
import struct
import subprocess
import sys
from contextlib import contextmanager


FORMAT = "petuja.email/account-storage-transaction"
VERSION = 2
MAX_TRANSACTION_BYTES = 64 * 1024
MAX_MAP_BYTES = 8 * 1024 * 1024
MAX_MAP_ENTRIES = 50000
MAX_SUPPORTED_RUNTIME_BINDINGS = 512
MAX_REGISTRY_BYTES = 8 * 1024 * 1024
MAX_MANIFEST_BYTES = 128 * 1024 * 1024
MAX_DIRECTORY_ENTRIES = 100000
MAX_NAME_BYTES = 8 * 1024 * 1024
CONTROL_ROOT = ".account-storage-m9"
CONTROL_DIRECTORY = "transaction-v1"
MAP_MAIN_DIRS = frozenset((".sessions", ".sign_me", ".pgp", ".gnupg", ".smime", ".files"))
MAP_RESERVED_CHILD_NAMES = MAP_MAIN_DIRS | frozenset((
    ".accounts-v2", ".pending", ".identity.json", ".identity.lock", "sign_me",
))
ABSENT_SNAPSHOT = (
    b'{"format":"petuja.email/account-storage-registry-snapshot",'
    b'"version":1,"state":"absent"}\n'
)
TRANSACTION_KEYS_V1 = [
    "format", "version", "transaction_id", "storage_binding", "storage_instance",
    "generation", "map_sha256", "original_registry", "evidence_refs", "phase",
]
REFERENCE_KEYS_V1 = [
    "registry_snapshot", "source_manifest", "target_manifest", "rollback_record", "acceptance_record",
]
TRANSACTION_KEYS = list(TRANSACTION_KEYS_V1)
REFERENCE_KEYS = list(REFERENCE_KEYS_V1)
REFERENCE_KEYS.append("compatibility_proof")
REFERENCE_KEYS.append("rollback_plan")
TRANSACTION_PHASES_V2 = ("ROLLBACK_RESTORING", "ROLLED_BACK")
COMPATIBILITY_FORMAT = "petuja.email/account-storage-rollback-compatibility"
COMPATIBILITY_VERSION = 1
COMPATIBILITY_PROFILE = "petuja.email/account-storage-legacy-native-crypto/v1"
COMPATIBILITY_CASES = (
    "legacy-main-read",
    "legacy-child-read",
    "native-main-read",
    "native-child-read",
    "crypto-decrypt-roundtrip",
    "private-config-context",
)
COMPATIBILITY_CONTEXT_DOMAIN = b"petuja.email/account-storage-m9/rollback-context/v1\0"
COMPATIBILITY_FINGERPRINT_DOMAIN = b"petuja.email/account-storage-m9/rollback-authority-key/v1\0"
PHASES = (
    "PREFLIGHTED", "QUIESCED", "PENDING", "RECOVERY_RENAMING", "STAGING", "TARGET_VERIFIED",
    "NATIVE_PATHS_PUBLISHED", "REGISTRY_PUBLISHED", "ROLLBACK_RESTORING", "ROLLED_BACK",
    "CONTROL_RETIRED", "PRETRAFFIC_READY", "TRAFFIC_ACCEPTED",
)
ADVANCEMENTS = {("PREFLIGHTED", "QUIESCED"), ("QUIESCED", "PENDING")}
MUST_HAVE_PENDING = {
    "PENDING", "RECOVERY_RENAMING", "STAGING", "TARGET_VERIFIED", "NATIVE_PATHS_PUBLISHED",
    "ROLLBACK_RESTORING",
}
MUST_NOT_HAVE_PENDING = {"PREFLIGHTED", "QUIESCED", "ROLLED_BACK", "PRETRAFFIC_READY", "TRAFFIC_ACCEPTED"}
STORAGE_BINDING_DOMAIN = b"petuja.email/account-storage-m9/storage-binding/v1\0"
M25_PHASES = frozenset((
    "STAGING", "TARGET_VERIFIED", "RECOVERY_RENAMING", "NATIVE_PATHS_PUBLISHED", "REGISTRY_PUBLISHED",
))
M25_STAGING_PREFIX = "stage-"
M25_RECOVERY_PREFIX = "recovery-"
M25_PARENT_RECOVERY_PREFIX = "recovery-parent-"
M25_RECOVERY_FORMAT = "petuja.email/account-storage-recovery"
M25_SNAPSHOT_DOMAIN = b"petuja.email/account-storage-m9/acceptance-snapshot/v1\0"
M26_ROLLBACK_PLAN_FORMAT = "petuja.email/account-storage-rollback-plan"
M26_ROLLBACK_PHASES = frozenset(("ROLLBACK_RESTORING", "ROLLED_BACK"))


class TransactionError(Exception):
    """A fixed-code refusal that never includes private paths or input data."""

    def __init__(self, code="transaction_refused"):
        super().__init__(code)
        self.code = code


def _fail(code="transaction_refused"):
    raise TransactionError(code) from None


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


def _load_stagedcopy_module():
    path = os.path.join(os.path.dirname(__file__), "accountstagedcopy.py")
    spec = importlib.util.spec_from_file_location(__name__ + "_accountstagedcopy", path)
    if spec is None or spec.loader is None:
        _fail("unsupported_platform_or_runtime")
    module = importlib.util.module_from_spec(spec)
    try:
        spec.loader.exec_module(module)
    except Exception:
        _fail("unsupported_platform_or_runtime")
    return module

# Private syscall seams support deterministic synthetic fault injection. There
# is no environment-variable or production runtime switch for these seams.
_open = os.open
_read = os.read
_write = os.write
_fstat = os.fstat
_stat = os.stat
_fchmod = os.fchmod
_fsync = os.fsync
_rename = os.rename
_replace = os.replace
_unlink = os.unlink
_rmdir = os.rmdir
_flock = fcntl.flock
_getxattr = getattr(os, "getxattr", None)
_entropy = secrets.token_bytes

_libc = ctypes.CDLL(None, use_errno=True)
_renameat2 = getattr(_libc, "renameat2", None)
if _renameat2 is not None:
    _renameat2.argtypes = (ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint)
    _renameat2.restype = ctypes.c_int


def _rename_noreplace(source, target, *, src_dir_fd, dst_dir_fd):
    """Linux same-device rename that refuses to replace an existing entry."""
    if _renameat2 is None:
        _fail("transaction_unsupported_filesystem")
    result = _renameat2(src_dir_fd, os.fsencode(source), dst_dir_fd, os.fsencode(target), 1)
    if result:
        error_number = ctypes.get_errno()
        raise OSError(error_number, os.strerror(error_number))


def _platform_supported():
    required_flags = ("O_NOFOLLOW", "O_DIRECTORY", "O_CLOEXEC", "O_NONBLOCK", "O_NOATIME")
    required_functions = ("open", "read", "write", "fstat", "stat", "fchmod", "fsync", "rename", "replace")
    if (sys.platform != "linux" or struct.calcsize("P") != 8 or sys.byteorder != "little"
            or any(not hasattr(os, item) for item in required_flags)
            or any(not callable(getattr(os, item, None)) for item in required_functions)
            or not callable(_getxattr)):
        _fail("unsupported_platform_or_runtime")
    if (os.open not in os.supports_dir_fd or os.stat not in os.supports_dir_fd
            or os.stat not in os.supports_follow_symlinks):
        _fail("unsupported_platform_or_runtime")


def _stat_signature(info):
    return (
        info.st_mode, info.st_uid, info.st_gid, info.st_dev, info.st_ino,
        info.st_nlink, info.st_size, info.st_atime_ns, info.st_mtime_ns, info.st_ctime_ns,
    )


def _implementation_file_signature(info):
    return (
        info.st_mode, info.st_uid, info.st_gid, info.st_dev, info.st_ino,
        info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns,
    )


def _unique_object(pairs):
    value = {}
    for key, item in pairs:
        if key in value:
            _fail("transaction_invalid")
        value[key] = item
    return value


def _canonical_json(value):
    try:
        result = json.dumps(value, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
    except (TypeError, ValueError, UnicodeError):
        _fail("transaction_invalid")
    if len(result) > MAX_TRANSACTION_BYTES:
        _fail("transaction_invalid")
    return result


def _check_json_depth(data, max_depth=8):
    depth = 0
    in_string = False
    escaped = False
    for byte in data:
        if in_string:
            if escaped:
                escaped = False
            elif byte == 0x5C:
                escaped = True
            elif byte == 0x22:
                in_string = False
        elif byte == 0x22:
            in_string = True
        elif byte in (0x7B, 0x5B):
            depth += 1
            if depth > max_depth:
                _fail("transaction_invalid")
        elif byte in (0x7D, 0x5D):
            depth -= 1
            if depth < 0:
                _fail("transaction_invalid")


def _exact_keys(value, keys):
    return isinstance(value, dict) and list(value.keys()) == keys


def _hex(value, length):
    return isinstance(value, str) and re.fullmatch(r"[0-9a-f]{%d}" % length, value) is not None


def _validate_transaction(value):
    if not isinstance(value, dict) or type(value.get("version")) is not int:
        _fail("transaction_invalid")
    version = value["version"]
    transaction_keys = TRANSACTION_KEYS_V1 if version == 1 else TRANSACTION_KEYS
    reference_keys = REFERENCE_KEYS_V1 if version == 1 else REFERENCE_KEYS
    if version not in (1, VERSION) or not _exact_keys(value, transaction_keys):
        _fail("transaction_invalid")
    phases = tuple(item for item in PHASES if item not in TRANSACTION_PHASES_V2) if version == 1 else PHASES
    if (value["format"] != FORMAT or value["phase"] not in phases
            or not _hex(value["transaction_id"], 32) or not _hex(value["storage_binding"], 64)
            or not _hex(value["storage_instance"], 32) or not _hex(value["generation"], 32)
            or not _hex(value["map_sha256"], 64)):
        _fail("transaction_invalid")
    original = value["original_registry"]
    if not isinstance(original, dict) or original.get("state") not in ("absent", "present"):
        _fail("transaction_invalid")
    if original["state"] == "absent":
        if not _exact_keys(original, ["state"]):
            _fail("transaction_invalid")
    elif (not _exact_keys(original, ["state", "byte_length", "sha256"])
            or type(original["byte_length"]) is not int or not 0 <= original["byte_length"] <= MAX_REGISTRY_BYTES
            or not _hex(original["sha256"], 64)):
        _fail("transaction_invalid")
    refs = value["evidence_refs"]
    if not _exact_keys(refs, reference_keys):
        _fail("transaction_invalid")
    if any(item is not None and not _hex(item, 32) for item in refs.values()):
        _fail("transaction_invalid")
    phase = value["phase"]
    if phase == "PREFLIGHTED" and any(item is not None for item in refs.values()):
        _fail("transaction_invalid")
    if phase in ("QUIESCED", "PENDING") and any(refs[key] is None for key in ("registry_snapshot", "source_manifest")):
        _fail("transaction_invalid")
    if version == VERSION:
        if (phase in M25_PHASES | frozenset(TRANSACTION_PHASES_V2) or phase == "PENDING") \
                and refs["compatibility_proof"] is None:
            _fail("transaction_invalid")
        if phase == "PREFLIGHTED" and refs["compatibility_proof"] is not None:
            _fail("transaction_invalid")
        if phase in M26_ROLLBACK_PHASES and refs["acceptance_record"] is not None:
            _fail("transaction_invalid")
        if phase in ("ROLLBACK_RESTORING", "ROLLED_BACK") and refs["rollback_plan"] is None:
            _fail("transaction_invalid")
        if phase in ("PREFLIGHTED", "QUIESCED", "PENDING") and refs["rollback_plan"] is not None:
            _fail("transaction_invalid")
    return value


def parse_transaction(data):
    if not isinstance(data, bytes) or not data or len(data) > MAX_TRANSACTION_BYTES or data.startswith(b"\xef\xbb\xbf"):
        _fail("transaction_invalid")
    _check_json_depth(data)
    try:
        value = json.loads(data.decode("ascii"), object_pairs_hook=_unique_object,
                           parse_constant=lambda _value: _fail("transaction_invalid"))
    except TransactionError:
        raise
    except (UnicodeError, ValueError, TypeError, RecursionError):
        _fail("transaction_invalid")
    _validate_transaction(value)
    if _canonical_json(value) != data:
        _fail("transaction_invalid")
    return value


def transition_allowed(current, target):
    return isinstance(current, str) and isinstance(target, str) and (current, target) in ADVANCEMENTS


def _transaction_bytes(value):
    _validate_transaction(value)
    return _canonical_json(value)


def _absolute_parts(path):
    try:
        parts = _manifest.absolute_parts(path, allow_root=True)
    except Exception:
        _fail()
    encoded = _manifest.canonical_absolute(parts)
    if os.fsencode(path) != encoded:
        _fail()
    return parts, encoded


def _open_absolute_directory(path):
    parts, canonical = _absolute_parts(path)
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC
    fd = None
    try:
        fd = _open(b"/", flags)
        for part in parts:
            next_fd = _open(part, flags, dir_fd=fd)
            prior = fd
            fd = next_fd
            os.close(prior)
        info = _fstat(fd)
        if not stat.S_ISDIR(info.st_mode):
            _fail()
        return fd, canonical
    except TransactionError:
        if fd is not None:
            try:
                os.close(fd)
            except OSError:
                pass
        raise
    except OSError:
        if fd is not None:
            try:
                os.close(fd)
            except OSError:
                pass
        _fail()


def _assert_private_acl(fd, is_directory):
    try:
        acl = _manifest.acl_entries(fd, "system.posix_acl_access")
        default_acl = _manifest.acl_entries(fd, "system.posix_acl_default") if is_directory else None
    except Exception:
        _fail()
    if default_acl is not None:
        _fail("transaction_unsafe_permissions")
    if acl is not None:
        for tag, identity, permissions in acl:
            if tag == "user_obj":
                if identity is not None or permissions != 7:
                    _fail("transaction_unsafe_permissions")
            elif tag in ("group_obj", "other"):
                if identity is not None or permissions != 0:
                    _fail("transaction_unsafe_permissions")
            else:
                _fail("transaction_unsafe_permissions")


def _assert_private_directory(fd, expected_device=None):
    info = _fstat(fd)
    if (not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid()
            or stat.S_IMODE(info.st_mode) != 0o700 or info.st_mode & 0o7000
            or (expected_device is not None and info.st_dev != expected_device)):
        _fail("transaction_unsafe_permissions")
    _assert_private_acl(fd, True)
    return info


def _assert_private_file(fd, expected_device, expected_mode=0o600):
    info = _fstat(fd)
    if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
            or stat.S_IMODE(info.st_mode) != expected_mode or info.st_mode & 0o7000
            or info.st_nlink != 1 or info.st_dev != expected_device):
        _fail("transaction_unsafe_object")
    _assert_private_acl(fd, False)
    return info


def _safe_directory_at(parent_fd, name, expected_device=None, create=False):
    try:
        info = _stat(name, dir_fd=parent_fd, follow_symlinks=False)
    except FileNotFoundError:
        if not create:
            _fail("transaction_missing_control")
        try:
            os.mkdir(name, 0o700, dir_fd=parent_fd)
            _fsync(parent_fd)
            info = _stat(name, dir_fd=parent_fd, follow_symlinks=False)
        except OSError:
            _fail()
    except OSError:
        _fail()
    if not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode):
        _fail("transaction_unsafe_object")
    try:
        fd = _open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_NOATIME | os.O_CLOEXEC,
                    dir_fd=parent_fd)
    except OSError:
        _fail("transaction_unsafe_object")
    try:
        opened = _assert_private_directory(fd, expected_device)
        if _stat_signature(info) != _stat_signature(opened):
            _fail("transaction_object_replaced")
        return fd, opened
    except Exception:
        os.close(fd)
        raise


def _close_descriptors(descriptors):
    failed = False
    for fd in descriptors:
        if fd is None:
            continue
        try:
            os.close(fd)
        except OSError:
            failed = True
    return failed


def _storage_layout(storage_path, create_control):
    _platform_supported()
    parts, storage_bytes = _absolute_parts(storage_path)
    if not parts:
        _fail()
    storage_fd = namespace_fd = parent_fd = m9_fd = control_fd = None
    try:
        storage_fd, opened_storage = _open_absolute_directory(storage_path)
        base_info = _assert_private_directory(storage_fd)
        if opened_storage != storage_bytes:
            _fail()
        namespace_path = os.fsdecode(storage_bytes + b"-v2")
        namespace_fd, namespace_canonical = _open_absolute_directory(namespace_path)
        namespace_info = _assert_private_directory(namespace_fd, base_info.st_dev)
        if namespace_canonical != os.fsencode(namespace_path) or namespace_info.st_dev != base_info.st_dev:
            _fail("transaction_unsupported_filesystem")
        parent_path = os.fsdecode(b"/" + b"/".join(parts[:-1])) if len(parts) > 1 else "/"
        parent_fd, _parent_path_bytes = _open_absolute_directory(parent_path)
        parent_info = _assert_private_directory(parent_fd, base_info.st_dev)
        if parent_info.st_dev != namespace_info.st_dev:
            _fail("transaction_unsupported_filesystem")
        m9_fd, _ = _safe_directory_at(parent_fd, CONTROL_ROOT, parent_info.st_dev, create_control)
        control_fd, _ = _safe_directory_at(m9_fd, CONTROL_DIRECTORY, parent_info.st_dev, create_control)
        control_info = _assert_private_directory(control_fd, base_info.st_dev)
        layout = {
            "storage_fd": storage_fd,
            "namespace_fd": namespace_fd,
            "control_fd": control_fd,
            "storage_path": os.fsdecode(storage_bytes),
            "namespace_path": namespace_path,
            "storage_device": base_info.st_dev,
            "control_device": control_info.st_dev,
        }
        if _close_descriptors((m9_fd, parent_fd)):
            _fail("transaction_descriptor_refused")
        m9_fd = parent_fd = None
        storage_fd = namespace_fd = control_fd = None
        return layout
    finally:
        if _close_descriptors((control_fd, m9_fd, parent_fd, namespace_fd, storage_fd)):
            _fail("transaction_descriptor_refused")


def _close_layout(layout):
    failed = False
    for name in ("control_fd", "namespace_fd", "storage_fd"):
        try:
            os.close(layout[name])
        except OSError:
            failed = True
    if failed:
        _fail()


def _directory_names(fd):
    try:
        total = 0
        encoded = []
        with os.scandir(fd) as entries:
            for entry in entries:
                name = entry.name
                raw = os.fsencode(name)
                if not raw or raw in (b".", b"..") or b"/" in raw or b"\0" in raw or len(raw) > 255:
                    _fail("transaction_unsafe_scratch")
                total += len(raw)
                if total > MAX_NAME_BYTES or len(encoded) >= MAX_DIRECTORY_ENTRIES:
                    _fail("transaction_unsafe_scratch")
                encoded.append((raw, name))
    except OSError:
        _fail()
    encoded.sort()
    if len({raw for raw, _name in encoded}) != len(encoded):
        _fail("transaction_unsafe_scratch")
    return [name for _raw, name in encoded]


def _validate_control_names(control_fd, transaction_id=None, refs=None, allow_empty=False,
                            phase=None, extra_names=(), optional_names=()):
    names = set(_directory_names(control_fd))
    allowed = set()
    optional = set()
    if transaction_id:
        allowed.add("transaction-" + transaction_id + ".json")
    if refs:
        if refs.get("registry_snapshot") is not None:
            allowed.add("snapshot-" + refs["registry_snapshot"] + ".bin")
        if refs.get("source_manifest") is not None:
            allowed.add("source-" + refs["source_manifest"] + ".json")
        if refs.get("target_manifest") is not None:
            allowed.add("target-" + refs["target_manifest"] + ".json")
        if refs.get("rollback_record") is not None:
            allowed.add("rollback-" + refs["rollback_record"] + ".json")
        if refs.get("compatibility_proof") is not None:
            allowed.add("compatibility-" + refs["compatibility_proof"] + ".json")
    if phase in M25_PHASES | M26_ROLLBACK_PHASES | frozenset(("PENDING",)) and transaction_id:
        stage_name = M25_STAGING_PREFIX + transaction_id
        allowed.add(stage_name)
        optional.add(stage_name)
    if phase in M25_PHASES | M26_ROLLBACK_PHASES | frozenset(("PENDING",)) and transaction_id:
        plan_name = "rollback-plan-" + transaction_id + ".json"
        allowed.add(plan_name)
        if phase not in M26_ROLLBACK_PHASES:
            optional.add(plan_name)
    if phase in M26_ROLLBACK_PHASES:
        optional.update(extra_names)
    allowed.update(extra_names)
    if phase == "RECOVERY_RENAMING":
        optional.update(extra_names)
    optional.update(optional_names)
    allowed.update(optional_names)
    if allow_empty and not names:
        return
    if names - allowed or (allowed - names) - optional:
        _fail("transaction_unsafe_scratch")


def _parse_recovery_record(data, transaction):
    if not isinstance(data, bytes) or not data or len(data) > MAX_MANIFEST_BYTES:
        _fail("transaction_recovery_refused")
    try:
        value = json.loads(data.decode("ascii"), object_pairs_hook=_unique_object,
                           parse_constant=lambda _value: _fail("transaction_recovery_refused"))
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_recovery_refused")
    try:
        canonical = json.dumps(value, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
    except Exception:
        _fail("transaction_recovery_refused")
    if (canonical != data
            or not isinstance(value, dict)
            or value.get("version") not in (1, 2)
            or not _exact_keys(value, ["format", "version", "transaction_id", "storage_binding", "map_sha256", "roots"]
                               + (["parents"] if value.get("version") == 2 else []))
            or value["format"] != M25_RECOVERY_FORMAT or type(value["version"]) is not int
            or value["transaction_id"] != transaction["transaction_id"]
            or value["storage_binding"] != transaction["storage_binding"]
            or value["map_sha256"] != transaction["map_sha256"] or not isinstance(value["roots"], list)
            or len(value["roots"]) > MAX_MAP_ENTRIES):
        _fail("transaction_recovery_refused")
    names = []
    prior_id = ""
    for root in value["roots"]:
        if (not _exact_keys(root, ["id", "source_store", "source_path", "target_path", "recovery_name", "device", "inode"])
                or not isinstance(root["id"], str) or not re.fullmatch(r"r[0-9]{8}", root["id"])
                or root["id"] <= prior_id or root["source_store"] not in ("legacy", "native")
                or not isinstance(root["source_path"], list) or not isinstance(root["target_path"], list)
                or not isinstance(root["recovery_name"], str)
                or not re.fullmatch(r"recovery-[a-f0-9]{32}", root["recovery_name"])
                or type(root["device"]) is not int or root["device"] < 0
                or type(root["inode"]) is not int or root["inode"] < 0):
            _fail("transaction_recovery_refused")
        for path in (root["source_path"], root["target_path"]):
            if not path or any(not isinstance(part, str) or not re.fullmatch(r"(?:[0-9a-f]{2}){1,255}", part)
                               for part in path):
                _fail("transaction_recovery_refused")
        prior_id = root["id"]
        names.append(root["recovery_name"])
    if len(set(names)) != len(names):
        _fail("transaction_recovery_refused")
    parent_names = []
    parent_paths = []
    if value["version"] == 2:
        if not isinstance(value["parents"], list) or len(value["parents"]) > MAX_MAP_ENTRIES:
            _fail("transaction_recovery_refused")
        prior_path = None
        for parent in value["parents"]:
            if (not _exact_keys(parent, ["source_path", "recovery_name", "device", "inode"])
                    or not isinstance(parent["source_path"], list) or len(parent["source_path"]) != 1
                    or not isinstance(parent["source_path"][0], str)
                    or not re.fullmatch(r"(?:[0-9a-f]{2}){1,255}", parent["source_path"][0])
                    or not isinstance(parent["recovery_name"], str)
                    or not re.fullmatch(r"recovery-parent-[a-f0-9]{32}", parent["recovery_name"])
                    or type(parent["device"]) is not int or parent["device"] < 0
                    or type(parent["inode"]) is not int or parent["inode"] < 0):
                _fail("transaction_recovery_refused")
            source_path = tuple(parent["source_path"])
            if prior_path is not None and source_path <= prior_path:
                _fail("transaction_recovery_refused")
            prior_path = source_path
            parent_paths.append(source_path)
            parent_names.append(parent["recovery_name"])
        if len(set(parent_names)) != len(parent_names) or set(names) & set(parent_names):
            _fail("transaction_recovery_refused")
    return value


def _read_recovery_record(control_fd, transaction):
    reference = transaction["evidence_refs"]["rollback_record"]
    if reference is None:
        return None
    data, _info = _read_file_at(control_fd, "rollback-" + reference + ".json",
                                _fstat(control_fd).st_dev, MAX_MANIFEST_BYTES)
    return _parse_recovery_record(data, transaction)


def _parse_rollback_plan(data, transaction):
    if not isinstance(data, bytes) or not data or len(data) > MAX_MANIFEST_BYTES:
        _fail("transaction_rollback_refused")
    try:
        value = json.loads(data.decode("ascii"), object_pairs_hook=_unique_object,
                           parse_constant=lambda _value: _fail("transaction_rollback_refused"))
        encoded = json.dumps(value, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_rollback_refused")
    if (encoded != data or not isinstance(value, dict)
            or type(value.get("version")) is not int or value["version"] not in (1, 2)
            or not _exact_keys(value, [
                "format", "version", "transaction_id", "storage_binding", "map_sha256", "generation",
                "phase_before", "original_registry", "stage", "registry_target", "roots"]
                + (["parents"] if value["version"] == 2 else []))
            or value["format"] != M26_ROLLBACK_PLAN_FORMAT or value["transaction_id"] != transaction["transaction_id"]
            or value["storage_binding"] != transaction["storage_binding"]
            or value["map_sha256"] != transaction["map_sha256"]
            or value["generation"] != transaction["generation"]
            or value["phase_before"] not in ("PENDING",) + tuple(M25_PHASES)
            or value["original_registry"] != transaction["original_registry"]
            or not isinstance(value["roots"], list) or len(value["roots"]) > MAX_MAP_ENTRIES):
        _fail("transaction_rollback_refused")
    for label, item, required in (("stage", value["stage"], ["present", "device", "inode", "quarantine_name"]),
                                  ("registry_target", value["registry_target"],
                                   ["present", "sha256", "device", "inode", "quarantine_name"])):
        if not _exact_keys(item, required) or type(item["present"]) is not bool:
            _fail("transaction_rollback_refused")
        if item["present"]:
            if (type(item["device"]) is not int or item["device"] < 0
                    or type(item["inode"]) is not int or item["inode"] < 0
                    or not isinstance(item["quarantine_name"], str)):
                _fail("transaction_rollback_refused")
            if label == "stage":
                expected_name = "rollback-stage-" + transaction["transaction_id"]
            else:
                expected_name = "rollback-registry-" + transaction["transaction_id"]
                if not _hex(item["sha256"], 64):
                    _fail("transaction_rollback_refused")
            if item["quarantine_name"] != expected_name:
                _fail("transaction_rollback_refused")
        elif (item["device"] is not None or item["inode"] is not None or item["quarantine_name"] is not None
              or (label == "registry_target" and item["sha256"] is not None)):
            _fail("transaction_rollback_refused")
    prior_id = ""
    for item in value["roots"]:
        if (not _exact_keys(item, ["id", "source_store", "source_path", "target_path", "recovery_name",
                                   "source_device", "source_inode", "target_present", "target_device",
                                   "target_inode", "quarantine_name"])
                or not isinstance(item["id"], str) or not re.fullmatch(r"r[0-9]{8}", item["id"])
                or item["id"] <= prior_id or item["source_store"] not in ("legacy", "native")
                or not isinstance(item["source_path"], list) or not isinstance(item["target_path"], list)
                or any(not isinstance(part, str) or not re.fullmatch(r"(?:[0-9a-f]{2}){1,255}", part)
                       for part in item["source_path"] + item["target_path"])
                or not item["source_path"] or not item["target_path"]
                or (item["recovery_name"] is not None and not re.fullmatch(r"recovery-[a-f0-9]{32}", item["recovery_name"]))
                or type(item["source_device"]) is not int or item["source_device"] < 0
                or type(item["source_inode"]) is not int or item["source_inode"] < 0
                or type(item["target_present"]) is not bool
                or item["quarantine_name"] != "rollback-target-" + transaction["transaction_id"] + "-" + item["id"]):
            _fail("transaction_rollback_refused")
        if item["target_present"]:
            if (type(item["target_device"]) is not int or item["target_device"] < 0
                    or type(item["target_inode"]) is not int or item["target_inode"] < 0):
                _fail("transaction_rollback_refused")
        elif item["target_device"] is not None or item["target_inode"] is not None:
            _fail("transaction_rollback_refused")
        prior_id = item["id"]
    if value["version"] == 2:
        if not isinstance(value["parents"], list) or len(value["parents"]) > MAX_MAP_ENTRIES:
            _fail("transaction_rollback_refused")
        prior_path = None
        parent_names = []
        for parent in value["parents"]:
            if (not _exact_keys(parent, ["source_path", "recovery_name", "device", "inode"])
                    or not isinstance(parent["source_path"], list) or len(parent["source_path"]) != 1
                    or not isinstance(parent["source_path"][0], str)
                    or not re.fullmatch(r"(?:[0-9a-f]{2}){1,255}", parent["source_path"][0])
                    or not isinstance(parent["recovery_name"], str)
                    or not re.fullmatch(r"recovery-parent-[a-f0-9]{32}", parent["recovery_name"])
                    or type(parent["device"]) is not int or parent["device"] < 0
                    or type(parent["inode"]) is not int or parent["inode"] < 0):
                _fail("transaction_rollback_refused")
            source_path = tuple(parent["source_path"])
            if prior_path is not None and source_path <= prior_path:
                _fail("transaction_rollback_refused")
            prior_path = source_path
            parent_names.append(parent["recovery_name"])
        if len(set(parent_names)) != len(parent_names):
            _fail("transaction_rollback_refused")
    return value


def _read_rollback_plan(control_fd, storage_device, transaction, optional=False):
    if transaction["version"] != VERSION:
        if transaction["version"] == 1:
            return None
        _fail("transaction_rollback_refused")
    reference = transaction["evidence_refs"].get("rollback_plan")
    if reference is not None and not _hex(reference, 32):
        _fail("transaction_rollback_refused")
    name = "rollback-plan-" + transaction["transaction_id"] + ".json"
    try:
        data, _info = _read_file_at(control_fd, name, storage_device, MAX_MANIFEST_BYTES)
    except TransactionError as error:
        if optional and reference is None and error.code == "transaction_missing_evidence":
            return None
        raise
    plan = _parse_rollback_plan(data, transaction)
    if reference is not None and hashlib.sha256(data).hexdigest()[:32] != reference:
        _fail("transaction_rollback_refused")
    if reference is None and not optional:
        _fail("transaction_rollback_refused")
    return plan


def _open_regular_at(parent_fd, name, expected_device, max_bytes, expected_mode=0o600, writable=False):
    try:
        before = _stat(name, dir_fd=parent_fd, follow_symlinks=False)
    except OSError:
        _fail("transaction_missing_evidence")
    if not stat.S_ISREG(before.st_mode) or stat.S_ISLNK(before.st_mode):
        _fail("transaction_unsafe_object")
    flags = (os.O_RDWR if writable else os.O_RDONLY) | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC
    if not writable:
        flags |= os.O_NOATIME
    try:
        fd = _open(name, flags, dir_fd=parent_fd)
    except OSError:
        _fail("transaction_unsafe_object")
    try:
        opened = _assert_private_file(fd, expected_device, expected_mode)
        if _stat_signature(before) != _stat_signature(opened) or opened.st_size < 0 or opened.st_size > max_bytes:
            _fail("transaction_object_replaced")
        return fd, opened
    except Exception:
        os.close(fd)
        raise


def _read_file_at(parent_fd, name, expected_device, max_bytes, expected_mode=0o600):
    fd, before = _open_regular_at(parent_fd, name, expected_device, max_bytes, expected_mode)
    try:
        chunks = []
        total = 0
        while True:
            try:
                part = _read(fd, 64 * 1024)
            except OSError as error:
                if error.errno == errno.EINTR:
                    continue
                _fail("transaction_read_refused")
            if not part:
                break
            total += len(part)
            if total > max_bytes:
                _fail("transaction_invalid")
            chunks.append(part)
        after = _fstat(fd)
        try:
            named = _stat(name, dir_fd=parent_fd, follow_symlinks=False)
        except OSError:
            _fail("transaction_object_replaced")
        if (_stat_signature(before) != _stat_signature(after)
                or _stat_signature(after) != _stat_signature(named) or total != after.st_size):
            _fail("transaction_object_replaced")
        return b"".join(chunks), after
    finally:
        os.close(fd)


def _write_all(fd, data):
    offset = 0
    while offset < len(data):
        try:
            count = _write(fd, data[offset:offset + 64 * 1024])
        except OSError as error:
            if error.errno == errno.EINTR:
                continue
            _fail("transaction_write_refused")
        if not isinstance(count, int) or count <= 0:
            _fail("transaction_write_refused")
        offset += count


def _new_temp_name(target):
    try:
        token = _entropy(16).hex()
    except Exception:
        _fail("transaction_entropy_unavailable")
    if not _hex(token, 32):
        _fail("transaction_entropy_unavailable")
    return "." + target + "." + token + ".tmp"


def _discard_owned_temp(control_fd, temporary, expected_device, expected_inode):
    """Remove only a private temporary file whose inode receipt is still exact."""
    if not isinstance(temporary, str) or not isinstance(expected_inode, int):
        return
    fd = None
    try:
        named = _stat(temporary, dir_fd=control_fd, follow_symlinks=False)
        if (not stat.S_ISREG(named.st_mode) or stat.S_ISLNK(named.st_mode)
                or named.st_uid != os.geteuid() or stat.S_IMODE(named.st_mode) != 0o600
                or named.st_mode & 0o7000 or named.st_nlink != 1
                or (named.st_dev, named.st_ino) != (expected_device, expected_inode)):
            return
        fd = _open(temporary, os.O_RDONLY | os.O_NOFOLLOW | os.O_NOATIME | os.O_CLOEXEC,
                   dir_fd=control_fd)
        opened = _assert_private_file(fd, expected_device)
        if opened.st_ino != expected_inode:
            return
        current = _stat(temporary, dir_fd=control_fd, follow_symlinks=False)
        if (current.st_ino, current.st_dev, current.st_nlink, current.st_uid,
                stat.S_IMODE(current.st_mode)) != (opened.st_ino, opened.st_dev, 1,
                                                   os.geteuid(), 0o600):
            return
        _unlink(temporary, dir_fd=control_fd)
        _fsync(control_fd)
    except (OSError, TransactionError):
        # A failed cleanup leaves the object in place; the next strict control
        # directory check will refuse instead of guessing about its ownership.
        return
    finally:
        if fd is not None:
            try:
                os.close(fd)
            except OSError:
                pass


def _write_temp(control_fd, target, data):
    if not isinstance(data, bytes) or not data or len(data) > max(MAX_TRANSACTION_BYTES, MAX_MANIFEST_BYTES):
        _fail("transaction_invalid")
    temporary = _new_temp_name(target)
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC
    try:
        fd = _open(temporary, flags, 0o600, dir_fd=control_fd)
    except OSError:
        _fail("transaction_scratch_collision")
    created = None
    try:
        try:
            created = _assert_private_file(fd, _fstat(control_fd).st_dev)
            _fchmod(fd, 0o600)
            _write_all(fd, data)
            _fsync(fd)
            after = _assert_private_file(fd, created.st_dev)
            try:
                named = _stat(temporary, dir_fd=control_fd, follow_symlinks=False)
            except OSError:
                _fail("transaction_object_replaced")
            if (_stat_signature(after) != _stat_signature(named) or after.st_ino != created.st_ino
                    or after.st_dev != created.st_dev or after.st_size != len(data)):
                _fail("transaction_object_replaced")
            return temporary, after
        except TransactionError:
            if created is not None:
                _discard_owned_temp(control_fd, temporary, created.st_dev, created.st_ino)
            raise
        except OSError:
            if created is not None:
                _discard_owned_temp(control_fd, temporary, created.st_dev, created.st_ino)
            _fail("transaction_durability_refused")
    finally:
        try:
            os.close(fd)
        except OSError:
            _fail("transaction_durability_refused")


def _publish_artifact(control_fd, target, data, replace_existing=False, expected_old=None, no_replace=False):
    if "/" in target or target in ("", ".", ".."):
        _fail()
    if no_replace and replace_existing:
        _fail("transaction_invalid")
    expected_device = _fstat(control_fd).st_dev
    if replace_existing:
        old_limit = MAX_REGISTRY_BYTES if target == ".identity.json" else MAX_TRANSACTION_BYTES
        old_bytes, old_info = _read_file_at(control_fd, target, expected_device, old_limit)
        if expected_old is None or old_bytes != expected_old:
            _fail("transaction_object_replaced")
    else:
        try:
            _stat(target, dir_fd=control_fd, follow_symlinks=False)
            _fail("transaction_scratch_collision")
        except FileNotFoundError:
            old_info = None
        except TransactionError:
            raise
        except OSError:
            _fail()
    temporary = None
    temp_info = None
    try:
        temporary, temp_info = _write_temp(control_fd, target, data)
        if replace_existing:
            try:
                current = _stat(target, dir_fd=control_fd, follow_symlinks=False)
            except OSError:
                _fail("transaction_object_replaced")
            if _stat_signature(current) != _stat_signature(old_info):
                _fail("transaction_object_replaced")
            _replace(temporary, target, src_dir_fd=control_fd, dst_dir_fd=control_fd)
        else:
            try:
                _stat(target, dir_fd=control_fd, follow_symlinks=False)
                _fail("transaction_scratch_collision")
            except FileNotFoundError:
                try:
                    if no_replace:
                        _rename_noreplace(temporary, target, src_dir_fd=control_fd, dst_dir_fd=control_fd)
                    else:
                        _rename(temporary, target, src_dir_fd=control_fd, dst_dir_fd=control_fd)
                except FileExistsError:
                    _fail("transaction_scratch_collision")
            except TransactionError:
                raise
        _fsync(control_fd)
        if target.startswith("snapshot-"):
            read_limit = MAX_REGISTRY_BYTES + 256
        elif target.endswith(".json") and not target.startswith("transaction-"):
            read_limit = MAX_MANIFEST_BYTES
        else:
            read_limit = MAX_TRANSACTION_BYTES
        reread, _info = _read_file_at(control_fd, target, expected_device, read_limit)
        if reread != data:
            _fail("transaction_object_replaced")
        return reread
    except TransactionError:
        if temporary is not None and temp_info is not None:
            _discard_owned_temp(control_fd, temporary, temp_info.st_dev, temp_info.st_ino)
        raise
    except OSError:
        if temporary is not None and temp_info is not None:
            _discard_owned_temp(control_fd, temporary, temp_info.st_dev, temp_info.st_ino)
        _fail("transaction_durability_refused")


def _read_registry(namespace_fd, expected_device):
    try:
        _stat(".identity.json", dir_fd=namespace_fd, follow_symlinks=False)
    except FileNotFoundError:
        return None
    except OSError:
        _fail("transaction_registry_refused")
    data, _info = _read_file_at(namespace_fd, ".identity.json", expected_device, MAX_REGISTRY_BYTES)
    return data


def _registry_binding(data):
    if data is None:
        return {"state": "absent"}
    return {"state": "present", "byte_length": len(data), "sha256": hashlib.sha256(data).hexdigest()}


def _binding(storage_path):
    return hashlib.sha256(STORAGE_BINDING_DOMAIN + os.fsencode(storage_path)).hexdigest()


def _new_token():
    try:
        value = _entropy(16).hex()
    except Exception:
        _fail("transaction_entropy_unavailable")
    if not _hex(value, 32):
        _fail("transaction_entropy_unavailable")
    return value


def _unique_tokens(count, forbidden=()):
    values = []
    reserved = set(forbidden)
    for _index in range(count):
        value = _new_token()
        if value in reserved or value in values:
            _fail("transaction_entropy_unavailable")
        values.append(value)
    return values


def _journal_name(transaction_id):
    if not _hex(transaction_id, 32):
        _fail("transaction_invalid")
    return "transaction-" + transaction_id + ".json"


def _assert_expected(transaction, storage_path, map_bytes, transaction_id=None,
                     expected_storage_instance=None, expected_generation=None):
    if (transaction["storage_binding"] != _binding(storage_path)
            or transaction["map_sha256"] != hashlib.sha256(map_bytes).hexdigest()
            or (transaction_id is not None and transaction["transaction_id"] != transaction_id)
            or (expected_storage_instance is not None and transaction["storage_instance"] != expected_storage_instance)
            or (expected_generation is not None and transaction["generation"] != expected_generation)):
        _fail("transaction_binding_mismatch")


def _read_transaction(control_fd, storage_device, transaction_id):
    name = _journal_name(transaction_id)
    data, _info = _read_file_at(control_fd, name, storage_device, MAX_TRANSACTION_BYTES)
    value = parse_transaction(data)
    if value["transaction_id"] != transaction_id:
        _fail("transaction_binding_mismatch")
    return value, data


def _validate_source_manifest(map_bytes, source_manifest_bytes, plan, storage_path, namespace_path):
    try:
        if not isinstance(plan, dict) or plan.get("operation") != "verify" or plan.get("side") != "source":
            _fail("transaction_manifest_mismatch")
        if plan.get("stores", {}).get("legacy") != storage_path or plan.get("stores", {}).get("native") != namespace_path:
            _fail("transaction_manifest_mismatch")
        store_paths, roots = _manifest.validate_plan(plan)
        _validate_map_plan(map_bytes, plan)
        source_manifest = _manifest.load_json(source_manifest_bytes)
        if _manifest.canonical_json(source_manifest) != source_manifest_bytes:
            _fail("transaction_manifest_mismatch")
        _manifest.validate_manifest_object(source_manifest, "source", roots)
        fresh = _manifest.build_manifest(plan, store_paths, roots)
        if _manifest.canonical_json(fresh) != source_manifest_bytes:
            _fail("transaction_manifest_mismatch")
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_manifest_mismatch")


def _lock_file(namespace_fd, name, expected_device, lock_type, held):
    try:
        before = _stat(name, dir_fd=namespace_fd, follow_symlinks=False)
    except OSError:
        _fail("transaction_lock_refused")
    if not stat.S_ISREG(before.st_mode) or stat.S_ISLNK(before.st_mode):
        _fail("transaction_unsafe_object")
    try:
        fd = _open(name, os.O_RDWR | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC, dir_fd=namespace_fd)
    except OSError:
        _fail("transaction_lock_refused")
    try:
        opened = _assert_private_file(fd, expected_device)
        if _stat_signature(before) != _stat_signature(opened) or opened.st_size != 0:
            _fail("transaction_object_replaced")
        try:
            _flock(fd, lock_type | fcntl.LOCK_NB)
        except OSError:
            _fail("transaction_lock_contended")
        after = _fstat(fd)
        try:
            named = _stat(name, dir_fd=namespace_fd, follow_symlinks=False)
        except OSError:
            _fail("transaction_object_replaced")
        if _stat_signature(opened) != _stat_signature(after) or _stat_signature(after) != _stat_signature(named):
            _fail("transaction_object_replaced")
        held.append(fd)
    except Exception:
        os.close(fd)
        raise


@contextmanager
def _offline_locks(layout, exclusive=True):
    held = []
    mode = fcntl.LOCK_EX if exclusive else fcntl.LOCK_SH
    try:
        _lock_file(layout["namespace_fd"], ".identity.lock", layout["storage_device"], mode, held)
        base_before = _fstat(layout["storage_fd"])
        signme_fd = None
        try:
            info = _stat(".signme-locks", dir_fd=layout["storage_fd"], follow_symlinks=False)
        except FileNotFoundError:
            info = None
        except OSError:
            _fail("transaction_lock_refused")
        if info is not None:
            if not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode):
                _fail("transaction_unsafe_object")
            try:
                signme_fd = _open(".signme-locks", os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_NOATIME | os.O_CLOEXEC,
                                  dir_fd=layout["storage_fd"])
            except OSError:
                _fail("transaction_object_replaced")
            signme_info = _assert_private_directory(signme_fd, layout["storage_device"])
            if _stat_signature(info) != _stat_signature(signme_info):
                _fail("transaction_object_replaced")
            names_before = _directory_names(signme_fd)
            if any(re.fullmatch(r"[0-9a-f]{64}\.lock", name) is None for name in names_before):
                _fail("transaction_unsafe_scratch")
            for name in names_before:
                _lock_file(signme_fd, name, layout["storage_device"], mode, held)
            names_after = _directory_names(signme_fd)
            after_info = _fstat(signme_fd)
            if names_before != names_after or _stat_signature(signme_info) != _stat_signature(after_info):
                _fail("transaction_object_replaced")
        base_after = _fstat(layout["storage_fd"])
        if _stat_signature(base_before) != _stat_signature(base_after):
            _fail("transaction_object_replaced")
        yield
    finally:
        failed = False
        for fd in reversed(held):
            try:
                _flock(fd, fcntl.LOCK_UN)
            except OSError:
                failed = True
            try:
                os.close(fd)
            except OSError:
                failed = True
        if 'signme_fd' in locals() and signme_fd is not None:
            try:
                os.close(signme_fd)
            except OSError:
                failed = True
        if failed:
            _fail()


def _pending_state(namespace_fd, expected_device):
    try:
        info = _stat(".pending", dir_fd=namespace_fd, follow_symlinks=False)
    except FileNotFoundError:
        return False
    except OSError:
        _fail("transaction_pending_refused")
    if not stat.S_ISREG(info.st_mode) or stat.S_ISLNK(info.st_mode):
        _fail("transaction_unsafe_object")
    data, _opened = _read_file_at(namespace_fd, ".pending", expected_device, 0)
    if data != b"":
        _fail("transaction_pending_refused")
    return True


def _create_pending(namespace_fd, expected_device):
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC
    try:
        fd = _open(".pending", flags, 0o600, dir_fd=namespace_fd)
    except OSError:
        _fail("transaction_pending_refused")
    try:
        created = _assert_private_file(fd, expected_device)
        _fchmod(fd, 0o600)
        _fsync(fd)
        after = _assert_private_file(fd, expected_device)
        try:
            named = _stat(".pending", dir_fd=namespace_fd, follow_symlinks=False)
        except OSError:
            _fail("transaction_object_replaced")
        if (_stat_signature(after) != _stat_signature(named) or after.st_ino != created.st_ino
                or after.st_dev != created.st_dev or after.st_size != 0):
            _fail("transaction_object_replaced")
        _fsync(namespace_fd)
        present = _pending_state(namespace_fd, expected_device)
        if not present:
            _fail("transaction_pending_refused")
    except TransactionError:
        # Once created, the marker is deliberately retained after every error.
        raise
    except OSError:
        _fail("transaction_durability_refused")
    finally:
        os.close(fd)


def _read_snapshot(control_fd, reference, original_registry, storage_device):
    name = "snapshot-" + reference + ".bin"
    data, _info = _read_file_at(control_fd, name, storage_device, MAX_REGISTRY_BYTES + 256)
    if original_registry["state"] == "absent":
        if data != ABSENT_SNAPSHOT:
            _fail("transaction_registry_mismatch")
    elif (len(data) != original_registry["byte_length"]
            or hashlib.sha256(data).hexdigest() != original_registry["sha256"]):
        _fail("transaction_registry_mismatch")
    return data


def _read_source_evidence(control_fd, reference, storage_device):
    data, _info = _read_file_at(control_fd, "source-" + reference + ".json", storage_device, MAX_MANIFEST_BYTES)
    return data


def _verify_evidence(layout, transaction, storage_path, map_bytes, plan):
    refs = transaction["evidence_refs"]
    if refs["registry_snapshot"] is None or refs["source_manifest"] is None:
        _fail("transaction_evidence_missing")
    snapshot = _read_snapshot(layout["control_fd"], refs["registry_snapshot"],
                              transaction["original_registry"], layout["storage_device"])
    current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
    if transaction["original_registry"]["state"] == "absent":
        if current_registry is not None or snapshot != ABSENT_SNAPSHOT:
            _fail("transaction_registry_mismatch")
    elif current_registry != snapshot:
        _fail("transaction_registry_mismatch")
    source = _read_source_evidence(layout["control_fd"], refs["source_manifest"], layout["storage_device"])
    _validate_source_manifest(map_bytes, source, plan, storage_path, layout["namespace_path"])
    return snapshot, source


def compatibility_context_hmac(app_salt, private_data_name, encrypt_cipher, config_bytes):
    """Commit to app crypto/config context without persisting any secret bytes."""
    if (not isinstance(app_salt, bytes) or not app_salt or len(app_salt) > 4096
            or not isinstance(private_data_name, str) or not re.fullmatch(r"[A-Za-z0-9_-]{1,128}", private_data_name)
            or not isinstance(encrypt_cipher, str) or not re.fullmatch(r"[A-Za-z0-9_-]{1,128}", encrypt_cipher)
            or not isinstance(config_bytes, bytes) or len(config_bytes) > MAX_MAP_BYTES):
        _fail("transaction_compatibility_refused")
    context = {
        "private_data_name": private_data_name,
        "encrypt_cipher": encrypt_cipher,
        "configuration_sha256": hashlib.sha256(config_bytes).hexdigest(),
    }
    encoded = json.dumps(context, ensure_ascii=True, sort_keys=True, separators=(",", ":"), allow_nan=False).encode("ascii")
    return hmac.new(app_salt, COMPATIBILITY_CONTEXT_DOMAIN + encoded, hashlib.sha256).hexdigest()


def installed_implementation_hashes(release_root=None):
    """Hash the app-path, storage, crypto, bootstrap, and config readers.

    Production rollback supplies the independently selected compatible
    release root. The default remains the importing release for the isolated
    M2.6 synthetic harness.
    """
    if release_root is None:
        release_root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(
            os.path.abspath(__file__))))))
    if not isinstance(release_root, str) or not os.path.isabs(release_root):
        _fail("transaction_compatibility_release_refused")
    relative_files = [
        ("account_path", "app/libraries/snappymail/storage/accountpath.php"),
        ("file_storage", "app/libraries/RainLoop/Providers/Storage/FileStorage.php"),
        ("crypt", "app/libraries/snappymail/crypt.php"),
        ("bootstrap", "include.php"),
        ("configuration", "app/libraries/RainLoop/Config/Application.php"),
    ]
    result = {}
    try:
        root_fd, canonical = _manifest.open_absolute_directory(release_root)
    except Exception:
        _fail("transaction_compatibility_release_refused")
    try:
        if canonical != os.fsencode(release_root):
            _fail("transaction_compatibility_release_refused")
        for key, relative in relative_files:
            parts = [os.fsencode(item) for item in relative.split("/")]
            directory_fd = root_fd
            owned_fds = []
            try:
                for part in parts[:-1]:
                    next_fd = _open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                                    dir_fd=directory_fd)
                    owned_fds.append(next_fd)
                    directory_fd = next_fd
                try:
                    before = _stat(parts[-1], dir_fd=directory_fd, follow_symlinks=False)
                except OSError:
                    _fail("transaction_compatibility_release_refused")
                if not stat.S_ISREG(before.st_mode) or stat.S_ISLNK(before.st_mode) or before.st_size > MAX_MANIFEST_BYTES:
                    _fail("transaction_compatibility_release_refused")
                fd = _open(parts[-1], os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=directory_fd)
                try:
                    opened = _fstat(fd)
                    if _implementation_file_signature(before) != _implementation_file_signature(opened):
                        _fail("transaction_object_replaced")
                    digest = hashlib.sha256()
                    total = 0
                    while True:
                        block = _read(fd, 64 * 1024)
                        if not block:
                            break
                        total += len(block)
                        if total > MAX_MANIFEST_BYTES:
                            _fail("transaction_compatibility_release_refused")
                        digest.update(block)
                    if _implementation_file_signature(opened) != _implementation_file_signature(_fstat(fd)):
                        _fail("transaction_object_replaced")
                    result[key] = digest.hexdigest()
                finally:
                    os.close(fd)
            finally:
                for fd in reversed(owned_fds):
                    os.close(fd)
    finally:
        os.close(root_fd)
    return result


def _compatibility_fields(release, implementation, suite, context_hmac):
    release_keys = [
        "product", "version", "snappymail_version", "minimum_php_version", "source_commit",
        "deployment_control_commit", "release_manifest_sha256", "artifact_sha256",
    ]
    implementation_keys = ["account_path", "file_storage", "crypt", "bootstrap", "configuration"]
    if not _exact_keys(release, release_keys) or release["product"] != "petuja.email":
        _fail("transaction_compatibility_refused")
    for key in ("version", "snappymail_version", "minimum_php_version"):
        if not isinstance(release[key], str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9.+_-]{0,63}", release[key]):
            _fail("transaction_compatibility_refused")
    if (not isinstance(release["source_commit"], str) or not re.fullmatch(r"[0-9a-f]{40}", release["source_commit"])
            or not isinstance(release["deployment_control_commit"], str)
            or not re.fullmatch(r"[0-9a-f]{40}", release["deployment_control_commit"])
            or any(not _hex(release[key], 64) for key in ("release_manifest_sha256", "artifact_sha256"))):
        _fail("transaction_compatibility_refused")
    if not _exact_keys(implementation, implementation_keys) or any(not _hex(item, 64) for item in implementation.values()):
        _fail("transaction_compatibility_refused")
    if (not _exact_keys(suite, ["profile", "case_ids", "report_sha256"])
            or suite["profile"] != COMPATIBILITY_PROFILE or suite["case_ids"] != list(COMPATIBILITY_CASES)
            or not _hex(suite["report_sha256"], 64) or not _hex(context_hmac, 64)):
        _fail("transaction_compatibility_refused")
    return release, implementation, suite, context_hmac


def _canonical_digest(value, maximum=MAX_MAP_BYTES):
    try:
        encoded = json.dumps(value, ensure_ascii=True, sort_keys=True, separators=(",", ":"),
                             allow_nan=False).encode("ascii")
    except Exception:
        _fail("transaction_compatibility_refused")
    if not encoded or len(encoded) > maximum:
        _fail("transaction_compatibility_refused")
    return hashlib.sha256(encoded).hexdigest()


def _compatibility_request(transaction, map_bytes, plan, source_manifest_bytes,
                           release, implementation, suite, context_hmac):
    release, implementation, suite, context_hmac = _compatibility_fields(
        release, implementation, suite, context_hmac)
    if transaction["version"] != VERSION or not isinstance(plan, dict):
        _fail("transaction_compatibility_missing")
    _validate_map_plan(map_bytes, plan)
    try:
        _store_paths, roots = _manifest.validate_plan(plan)
        source_object = _manifest.load_json(source_manifest_bytes)
        if _manifest.canonical_json(source_object) != source_manifest_bytes:
            _fail("transaction_manifest_mismatch")
        _manifest.validate_manifest_object(source_object, "source", roots)
        path_binding = {"stores": plan["stores"], "roots": plan["roots"]}
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_manifest_mismatch")
    original_registry = dict(transaction["original_registry"])
    request = {
        "format": COMPATIBILITY_FORMAT,
        "version": COMPATIBILITY_VERSION,
        "profile": COMPATIBILITY_PROFILE,
        "transaction_id": transaction["transaction_id"],
        "storage_binding": transaction["storage_binding"],
        "storage_instance": transaction["storage_instance"],
        "generation": transaction["generation"],
        "map_sha256": hashlib.sha256(map_bytes).hexdigest(),
        "path_plan_sha256": _canonical_digest(path_binding),
        "original_registry": original_registry,
        "source_manifest_sha256": hashlib.sha256(source_manifest_bytes).hexdigest(),
        "release": release,
        "reader_crypto_implementation_sha256": implementation,
        "synthetic_suite": suite,
        "application_context_hmac_sha256": context_hmac,
    }
    return request


def _public_key_der(public_key_pem):
    if not isinstance(public_key_pem, bytes) or len(public_key_pem) > 64 * 1024:
        _fail("transaction_compatibility_trust_refused")
    match = re.fullmatch(
        br"\s*-----BEGIN PUBLIC KEY-----\s*([A-Za-z0-9+/=\r\n]+)-----END PUBLIC KEY-----\s*",
        public_key_pem)
    if not match:
        _fail("transaction_compatibility_trust_refused")
    try:
        der = base64.b64decode(re.sub(br"\s+", b"", match.group(1)), validate=True)
    except Exception:
        _fail("transaction_compatibility_trust_refused")
    if not der:
        _fail("transaction_compatibility_trust_refused")
    return der


def compatibility_public_key_fingerprint(public_key_pem):
    return hashlib.sha256(COMPATIBILITY_FINGERPRINT_DOMAIN + _public_key_der(public_key_pem)).hexdigest()


def _php_openssl_verify(public_key_pem, message, signature):
    php = os.environ.get("PETUJA_PHP_CLI") or shutil.which("php")
    if (not php or not os.path.isabs(php) or not os.access(php, os.X_OK)
            or not isinstance(message, bytes) or len(message) > MAX_TRANSACTION_BYTES
            or not isinstance(signature, bytes) or len(signature) > 16 * 1024):
        _fail("transaction_compatibility_runtime_refused")
    program = (
        '$pem=base64_decode($argv[1],true);$sig=base64_decode($argv[2],true);'
        '$key=$pem===false?false:openssl_pkey_get_public($pem);'
        '$details=$key?openssl_pkey_get_details($key):false;'
        '$data=stream_get_contents(STDIN);'
        'if(!$details||$details["type"]!==OPENSSL_KEYTYPE_RSA||$details["bits"]<3072||$sig===false)exit(2);'
        'echo openssl_verify($data,$sig,$key,OPENSSL_ALGO_SHA256)===1?"1":"0";'
    )
    try:
        result = subprocess.run(
            [php, "-d", "display_errors=0", "-d", "log_errors=0", "-r", program, "--",
             base64.b64encode(public_key_pem).decode("ascii"), base64.b64encode(signature).decode("ascii")],
            input=message, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=10, check=False,
            env={"PATH": os.environ.get("PATH", os.defpath), "SystemRoot": os.environ.get("SystemRoot", "")})
    except Exception:
        _fail("transaction_compatibility_runtime_refused")
    if result.returncode != 0 or result.stdout != b"1":
        _fail("transaction_compatibility_invalid")


def _verify_compatibility_envelope(data, public_key_pem, expected_fingerprint):
    if (not isinstance(expected_fingerprint, str) or not _hex(expected_fingerprint, 64)
            or compatibility_public_key_fingerprint(public_key_pem) != expected_fingerprint):
        _fail("transaction_compatibility_trust_refused")
    try:
        value = json.loads(data.decode("ascii"), object_pairs_hook=_unique_object,
                           parse_constant=lambda _value: _fail("transaction_compatibility_invalid"))
        encoded = json.dumps(value, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
        signature_text = value["signature"]
        signature = base64.b64decode(signature_text, validate=True)
        request_bytes = _canonical_json(value["request"])
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_compatibility_invalid")
    if (encoded != data or not _exact_keys(value, ["format", "version", "authority_fingerprint", "request", "signature"])
            or value["format"] != COMPATIBILITY_FORMAT or type(value["version"]) is not int
            or value["version"] != COMPATIBILITY_VERSION or value["authority_fingerprint"] != expected_fingerprint
            or not signature or base64.b64encode(signature).decode("ascii") != signature_text):
        _fail("transaction_compatibility_invalid")
    _php_openssl_verify(public_key_pem, request_bytes, signature)
    return value


def _read_compatibility_attestation(layout, transaction, map_bytes, plan, public_key_pem,
                                    expected_fingerprint, expected_environment=None):
    if transaction["version"] != VERSION:
        _fail("transaction_compatibility_missing")
    reference = transaction["evidence_refs"].get("compatibility_proof")
    if reference is None:
        _fail("transaction_compatibility_missing")
    name = "compatibility-" + reference + ".json"
    data, _info = _read_file_at(layout["control_fd"], name, layout["storage_device"], MAX_TRANSACTION_BYTES)
    if hashlib.sha256(data).hexdigest()[:32] != reference:
        _fail("transaction_compatibility_invalid")
    envelope = _verify_compatibility_envelope(data, public_key_pem, expected_fingerprint)
    request = envelope["request"]
    if not _exact_keys(request, [
        "format", "version", "profile", "transaction_id", "storage_binding", "storage_instance",
        "generation", "map_sha256", "path_plan_sha256", "original_registry", "source_manifest_sha256",
        "release", "reader_crypto_implementation_sha256", "synthetic_suite", "application_context_hmac_sha256",
    ]):
        _fail("transaction_compatibility_invalid")
    if (request["format"] != COMPATIBILITY_FORMAT or type(request["version"]) is not int
            or request["version"] != COMPATIBILITY_VERSION or request["profile"] != COMPATIBILITY_PROFILE
            or request["transaction_id"] != transaction["transaction_id"]
            or request["storage_binding"] != transaction["storage_binding"]
            or request["storage_instance"] != transaction["storage_instance"]
            or request["generation"] != transaction["generation"]
            or request["map_sha256"] != hashlib.sha256(map_bytes).hexdigest()
            or request["original_registry"] != transaction["original_registry"]):
        _fail("transaction_binding_mismatch")
    release, implementation, suite, context_hmac = _compatibility_fields(
        request["release"], request["reader_crypto_implementation_sha256"], request["synthetic_suite"],
        request["application_context_hmac_sha256"])
    refs = transaction["evidence_refs"]
    source_bytes = _read_source_evidence(layout["control_fd"], refs["source_manifest"], layout["storage_device"])
    _read_snapshot(layout["control_fd"], refs["registry_snapshot"], transaction["original_registry"],
                   layout["storage_device"])
    expected_request = _compatibility_request(transaction, map_bytes, plan, source_bytes,
                                              release, implementation, suite, context_hmac)
    if expected_request != request:
        _fail("transaction_compatibility_mismatch")
    if expected_environment is not None:
        expected_keys = ["release", "implementation", "app_context_hmac_sha256"]
        if _exact_keys(expected_environment, ["release", "implementation", "suite", "app_context_hmac_sha256"]):
            expected_keys = ["release", "implementation", "suite", "app_context_hmac_sha256"]
        elif not _exact_keys(expected_environment, expected_keys):
            _fail("transaction_compatibility_mismatch")
        if "suite" in expected_environment:
            _compatibility_fields(expected_environment["release"], expected_environment["implementation"],
                                  expected_environment["suite"], expected_environment["app_context_hmac_sha256"])
        if (expected_environment["release"] != release or expected_environment["implementation"] != implementation
                or expected_environment["app_context_hmac_sha256"] != context_hmac):
            _fail("transaction_compatibility_mismatch")
        if "suite" in expected_environment and expected_environment["suite"] != suite:
            _fail("transaction_compatibility_mismatch")
    return request


def prepare_compatibility_request_synthetic(storage_path, transaction_id, map_bytes, plan,
                                            release, implementation, suite, app_context_hmac_sha256,
                                            expected_storage_instance=None, expected_generation=None):
    """Capture the exact QUIESCED pre-cutover state for an external signer.

    The caller receives only canonical commitments. Secret context values and
    private storage paths are never serialized into the request.
    """
    _read_map_bytes(map_bytes)
    layout = _storage_layout(storage_path, create_control=False)
    try:
        with _offline_locks(layout, exclusive=True):
            transaction, _old_bytes = _read_transaction(
                layout["control_fd"], layout["storage_device"], transaction_id)
            _assert_expected(transaction, storage_path, map_bytes, transaction_id,
                             expected_storage_instance, expected_generation)
            _expected_control_names(layout["control_fd"], transaction)
            if (transaction["version"] != VERSION or transaction["phase"] != "QUIESCED"
                    or transaction["evidence_refs"]["compatibility_proof"] is not None
                    or _pending_state(layout["namespace_fd"], layout["storage_device"])):
                _fail("transaction_compatibility_transition_refused")
            _snapshot_bytes, source_bytes = _verify_evidence(layout, transaction, storage_path, map_bytes, plan)
            request = _compatibility_request(transaction, map_bytes, plan, source_bytes,
                                             release, implementation, suite, app_context_hmac_sha256)
            return _canonical_json(request)
    except TransactionError:
        raise
    finally:
        _close_layout(layout)


def bind_compatibility_attestation_synthetic(storage_path, transaction_id, map_bytes, plan,
                                            request_bytes, signature, public_key_pem, expected_fingerprint,
                                            release, implementation, suite, app_context_hmac_sha256,
                                            expected_storage_instance=None, expected_generation=None):
    """Bind an external authority signature to the unchanged QUIESCED journal."""
    _read_map_bytes(map_bytes)
    layout = _storage_layout(storage_path, create_control=False)
    try:
        with _offline_locks(layout, exclusive=True):
            transaction, old_bytes = _read_transaction(
                layout["control_fd"], layout["storage_device"], transaction_id)
            _assert_expected(transaction, storage_path, map_bytes, transaction_id,
                             expected_storage_instance, expected_generation)
            _expected_control_names(layout["control_fd"], transaction)
            if (transaction["version"] != VERSION or transaction["phase"] != "QUIESCED"
                    or _pending_state(layout["namespace_fd"], layout["storage_device"])):
                _fail("transaction_compatibility_transition_refused")
            _snapshot_bytes, source_bytes = _verify_evidence(layout, transaction, storage_path, map_bytes, plan)
            expected_request = _compatibility_request(
                transaction, map_bytes, plan, source_bytes, release, implementation, suite,
                app_context_hmac_sha256)
            canonical_request = _canonical_json(expected_request)
            if request_bytes != canonical_request or not isinstance(signature, bytes):
                _fail("transaction_compatibility_mismatch")
            if transaction["evidence_refs"]["compatibility_proof"] is not None:
                existing = _read_compatibility_attestation(
                    layout, transaction, map_bytes, plan, public_key_pem, expected_fingerprint,
                    {"release": release, "implementation": implementation, "suite": suite,
                     "app_context_hmac_sha256": app_context_hmac_sha256})
                if existing != expected_request:
                    _fail("transaction_compatibility_mismatch")
                return {"status": "ok", "code": "transaction_compatibility_already_bound"}
            fingerprint = compatibility_public_key_fingerprint(public_key_pem)
            if fingerprint != expected_fingerprint:
                _fail("transaction_compatibility_trust_refused")
            _php_openssl_verify(public_key_pem, canonical_request, signature)
            envelope = {
                "format": COMPATIBILITY_FORMAT,
                "version": COMPATIBILITY_VERSION,
                "authority_fingerprint": fingerprint,
                "request": expected_request,
                "signature": base64.b64encode(signature).decode("ascii"),
            }
            envelope_bytes = _canonical_json(envelope)
            reference = hashlib.sha256(envelope_bytes).hexdigest()[:32]
            artifact = "compatibility-" + reference + ".json"
            _publish_artifact(layout["control_fd"], artifact, envelope_bytes, no_replace=True)
            next_refs = dict(transaction["evidence_refs"])
            next_refs["compatibility_proof"] = reference
            transaction, _new_bytes = _replace_phase(
                layout, transaction, old_bytes, {"evidence_refs": next_refs})
            _expected_control_names(layout["control_fd"], transaction)
            _read_compatibility_attestation(layout, transaction, map_bytes, plan, public_key_pem,
                                            expected_fingerprint,
                                            {"release": release, "implementation": implementation, "suite": suite,
                                             "app_context_hmac_sha256": app_context_hmac_sha256})
            return {"status": "ok", "code": "transaction_compatibility_bound_synthetic"}
    except TransactionError:
        raise
    finally:
        _close_layout(layout)


def _registry_object(data):
    if data is None:
        return None
    if not isinstance(data, bytes) or not data or len(data) > MAX_REGISTRY_BYTES:
        _fail("transaction_registry_refused")
    _check_json_depth(data, 16)
    try:
        value = json.loads(data.decode("utf-8"), object_pairs_hook=_unique_object,
                           parse_constant=lambda _value: _fail("transaction_registry_refused"))
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_registry_refused")
    if (not isinstance(value, dict) or set(value) != {"version", "owners"}
            or type(value["version"]) is not int or value["version"] != 2):
        _fail("transaction_registry_refused")
    owners = value["owners"]
    if isinstance(owners, list) and not owners:
        value["owners"] = {}
    elif not isinstance(owners, dict):
        _fail("transaction_registry_refused")
    owner_count = len(value["owners"])
    if owner_count > MAX_MAP_ENTRIES:
        _fail("transaction_registry_refused")
    binding_count = owner_count
    for owner in value["owners"].values():
        if not isinstance(owner, dict):
            _fail("transaction_registry_refused")
        children = owner.get("children")
        if isinstance(children, list) and not children:
            children = {}
            owner["children"] = children
        if not isinstance(children, dict):
            _fail("transaction_registry_refused")
        binding_count += len(children)
        if binding_count > MAX_MAP_ENTRIES:
            _fail("transaction_registry_refused")
    return value


def _open_plan_root(layout, root, side="source"):
    store_name = root[side + "_store"]
    store_fd = layout["storage_fd"] if store_name == "legacy" else layout["namespace_fd"]
    components = root.get("_" + side + "_components")
    if components is None:
        path_hex = root.get(side + "_path_hex", root.get(side + "_path"))
        components = [bytes.fromhex(part) for part in path_hex]
    try:
        return _manifest.open_relative_directory(store_fd, components, layout["storage_device"])
    except Exception:
        _fail("transaction_manifest_mismatch")


def _root_identity_receipt(layout, root, side="source"):
    fd = _open_plan_root(layout, root, side)
    try:
        info = _fstat(fd)
        if (not stat.S_ISDIR(info.st_mode) or info.st_dev != layout["storage_device"]
                or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) & 0o077):
            _fail("transaction_unsafe_permissions")
        return int(info.st_dev), int(info.st_ino)
    finally:
        os.close(fd)


def _check_legacy_root_set(layout, map_object):
    expected = {owner["source"] for owner in map_object["accounts"] if owner["layout"] == "legacy"}
    actual = set()
    for domain in _directory_names(layout["storage_fd"]):
        if domain in ("__nobody__", ".signme-locks"):
            try:
                fd = _manifest.open_relative_directory(layout["storage_fd"], [os.fsencode(domain)],
                                                       layout["storage_device"])
            except Exception:
                _fail("transaction_unsafe_object")
            else:
                os.close(fd)
            continue
        if (not domain or domain.startswith(".") or domain in ("cfg", "data", "files")
                or len(os.fsencode(domain)) > 255):
            _fail("transaction_manifest_mismatch")
        try:
            domain_fd = _manifest.open_relative_directory(layout["storage_fd"], [os.fsencode(domain)],
                                                          layout["storage_device"])
        except Exception:
            _fail("transaction_manifest_mismatch")
        try:
            locals_found = _directory_names(domain_fd)
            if not locals_found:
                _fail("transaction_manifest_mismatch")
            for local in locals_found:
                relative = domain + "/" + local
                if (not local or local.startswith(".") or len(os.fsencode(local)) > 255
                        or relative not in expected):
                    _fail("transaction_manifest_mismatch")
                actual.add(relative)
                try:
                    root_fd = _manifest.open_relative_directory(domain_fd, [os.fsencode(local)],
                                                                layout["storage_device"])
                except Exception:
                    _fail("transaction_manifest_mismatch")
                else:
                    os.close(root_fd)
        finally:
            os.close(domain_fd)
    if actual != expected:
        _fail("transaction_manifest_mismatch")


def _validate_m25_source_registry(layout, map_object, registry_bytes, roots):
    registry = _registry_object(registry_bytes)
    if registry is not None and "m9" in registry:
        _fail("transaction_registry_refused")
    owners = {} if registry is None else registry["owners"]
    expected_ids = {_map_identity(owner["identity"]): owner for owner in map_object["accounts"]}
    if registry is None:
        if any(owner["layout"] != "legacy"
               or any(child["layout"] != "legacy" for child in owner["children"])
               for owner in map_object["accounts"]):
            _fail("transaction_registry_refused")
    elif set(owners) != set(expected_ids):
        _fail("transaction_registry_refused")

    roots_by_id = {root["id"]: root for root in roots}
    roots_by_main = {root["id"]: [] for root in roots if root["kind"] == "main"}
    for root in roots:
        if root["kind"] == "child":
            roots_by_main[root["parent"]].append(root)
    physical = set()
    for owner_id, owner in expected_ids.items():
        main_root = next((root for root in roots_by_id.values()
                          if root["kind"] == "main"
                          and root["_target_components"] == [owner_id.encode("ascii")]), None)
        if main_root is None:
            _fail("transaction_manifest_mismatch")
        owner_receipt = _root_identity_receipt(layout, main_root)
        if owner_receipt in physical:
            _fail("transaction_registry_refused")
        physical.add(owner_receipt)
        if registry is None:
            continue
        record = owners.get(owner_id)
        if not isinstance(record, dict):
            _fail("transaction_registry_refused")
        required_owner_keys = {"identity", "dev", "ino", "children"}
        if owner["layout"] == "legacy":
            required_owner_keys.update(("legacy", "parent"))
        if set(record) != required_owner_keys or record.get("identity") != owner["identity"]:
            _fail("transaction_registry_refused")
        if (type(record.get("dev")) is not int or type(record.get("ino")) is not int
                or (record["dev"], record["ino"]) != owner_receipt):
            _fail("transaction_registry_refused")
        if owner["layout"] == "legacy":
            if (record["legacy"] != owner["source"] or not isinstance(record["parent"], dict)
                    or set(record["parent"]) != {"dev", "ino"}):
                _fail("transaction_registry_refused")
            parent_parts = [os.fsencode(part) for part in owner["source"].split("/")[:-1]]
            try:
                parent_fd = _manifest.open_relative_directory(layout["storage_fd"], parent_parts,
                                                              layout["storage_device"])
            except Exception:
                _fail("transaction_registry_refused")
            try:
                parent_info = _fstat(parent_fd)
                if (type(record["parent"]["dev"]) is not int or type(record["parent"]["ino"]) is not int
                        or (record["parent"]["dev"], record["parent"]["ino"])
                        != (parent_info.st_dev, parent_info.st_ino)):
                    _fail("transaction_registry_refused")
            finally:
                os.close(parent_fd)
        children = record.get("children")
        if isinstance(children, list) and not children:
            children = {}
        if not isinstance(children, dict):
            _fail("transaction_registry_refused")
        expected_children = {_map_identity(owner["identity"], child["identity"]): child
                             for child in owner["children"]}
        if set(children) != set(expected_children):
            _fail("transaction_registry_refused")
        for child_root in roots_by_main[main_root["id"]]:
            child_id = child_root["_target_components"][-1].decode("ascii")
            child = expected_children.get(child_id)
            child_record = children.get(child_id)
            if child is None or not isinstance(child_record, dict):
                _fail("transaction_registry_refused")
            child_keys = {"identity", "dev", "ino"}
            if child["layout"] == "legacy":
                child_keys.add("legacy")
            child_receipt = _root_identity_receipt(layout, child_root)
            if child_receipt in physical:
                _fail("transaction_registry_refused")
            physical.add(child_receipt)
            if (set(child_record) != child_keys or child_record.get("identity") != child["identity"]
                    or type(child_record.get("dev")) is not int or type(child_record.get("ino")) is not int
                    or (child_record["dev"], child_record["ino"]) != child_receipt
                    or (child["layout"] == "legacy" and child_record.get("legacy") != child["source"])):
                _fail("transaction_registry_refused")

    expected_namespace = {".identity.lock", ".pending"}
    if registry_bytes is not None:
        expected_namespace.add(".identity.json")
    expected_namespace.update(owner_id for owner_id, owner in expected_ids.items() if owner["layout"] == "v2")
    if set(_directory_names(layout["namespace_fd"])) != expected_namespace:
        _fail("transaction_unsafe_scratch")
    _check_legacy_root_set(layout, map_object)


def _m25_copy_groups(stagedcopy, roots):
    groups = stagedcopy._root_groups(roots)
    selected = []
    for main, children in groups:
        items = [main] + children
        copy_required = any(root["source_store"] != "native"
                            or root["_source_components"] != root["_target_components"] for root in items)
        if copy_required:
            selected.append((main, children))
    return groups, selected


def _m25_control_path(layout):
    return os.path.join(os.path.dirname(layout["storage_path"]), CONTROL_ROOT, CONTROL_DIRECTORY)


def _m25_stage_path(layout, transaction_id):
    return os.path.join(_m25_control_path(layout), M25_STAGING_PREFIX + transaction_id)


def _open_parent_for_components(store_fd, components, expected_device):
    if not components:
        try:
            return _open(b".", os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_NOATIME | os.O_CLOEXEC,
                         dir_fd=store_fd)
        except OSError:
            _fail("transaction_unsafe_object")
    try:
        return _manifest.open_relative_directory(store_fd, components, expected_device)
    except Exception:
        _fail("transaction_manifest_mismatch")


def _m25_recovery_record(layout, transaction, roots, selected_groups, forbidden_tokens):
    root_by_id = {root["id"]: root for root in roots}
    entries = []
    parent_sources = {}
    for main, _children in selected_groups:
        root = root_by_id[main["id"]]
        components = root["_source_components"]
        store_fd = layout["storage_fd"] if root["source_store"] == "legacy" else layout["namespace_fd"]
        source_fd = _open_plan_root(layout, root, "source")
        try:
            info = _fstat(source_fd)
            if (not stat.S_ISDIR(info.st_mode) or info.st_dev != layout["storage_device"]
                    or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) & 0o077):
                _fail("transaction_unsafe_permissions")
            token = _unique_tokens(1, forbidden_tokens + [item["recovery_name"][len(M25_RECOVERY_PREFIX):]
                                                          for item in entries])[0]
            entries.append({
                "id": root["id"],
                "source_store": root["source_store"],
                "source_path": list(root["source_path_hex"]),
                "target_path": list(root["target_path_hex"]),
                "recovery_name": M25_RECOVERY_PREFIX + token,
                "device": int(info.st_dev),
                "inode": int(info.st_ino),
            })
            if root["source_store"] == "legacy":
                if len(components) != 2:
                    _fail("transaction_recovery_refused")
                parent_components = components[:-1]
                parent_fd = _open_parent_for_components(store_fd, parent_components,
                                                        layout["storage_device"])
                try:
                    parent_info = _fstat(parent_fd)
                    if (not stat.S_ISDIR(parent_info.st_mode)
                            or parent_info.st_dev != layout["storage_device"]
                            or parent_info.st_uid != os.geteuid()):
                        _fail("transaction_unsafe_permissions")
                    parent_sources[tuple(os.fsencode(item).hex() for item in parent_components)] = (
                        list(os.fsencode(item).hex() for item in parent_components),
                        int(parent_info.st_dev), int(parent_info.st_ino))
                finally:
                    os.close(parent_fd)
        finally:
            os.close(source_fd)
        del store_fd
    entries.sort(key=lambda item: item["id"])
    parents = []
    for _path, (source_path, device, inode) in sorted(parent_sources.items()):
        token = _unique_tokens(1, forbidden_tokens +
                               [item["recovery_name"][len(M25_RECOVERY_PREFIX):] for item in entries] +
                               [item["recovery_name"][len(M25_PARENT_RECOVERY_PREFIX):]
                                for item in parents])[0]
        parents.append({
            "source_path": source_path,
            "recovery_name": M25_PARENT_RECOVERY_PREFIX + token,
            "device": device,
            "inode": inode,
        })
    value = {
        "format": M25_RECOVERY_FORMAT,
        "version": 2,
        "transaction_id": transaction["transaction_id"],
        "storage_binding": transaction["storage_binding"],
        "map_sha256": transaction["map_sha256"],
        "roots": entries,
        "parents": parents,
    }
    try:
        encoded = json.dumps(value, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
    except Exception:
        _fail("transaction_recovery_refused")
    if len(encoded) > MAX_MANIFEST_BYTES:
        _fail("transaction_recovery_refused")
    _parse_recovery_record(encoded, transaction)
    return value, encoded


def _m25_snapshot_digest(registry):
    try:
        if (not isinstance(registry, dict) or set(registry) != {"version", "owners", "m9"}
                or type(registry["version"]) is not int or registry["version"] != 2
                or not isinstance(registry["owners"], dict) or not isinstance(registry["m9"], dict)):
            _fail("transaction_registry_refused")
        m9 = registry["m9"]
        snapshot = m9.get("acceptance_snapshot")
        if (set(m9) != {"schema_version", "storage_binding", "storage_instance", "generation", "acceptance_snapshot"}
                or type(m9["schema_version"]) is not int or m9["schema_version"] != 1
                or not _hex(m9["storage_binding"], 64) or not _hex(m9["storage_instance"], 32)
                or not _hex(m9["generation"], 32) or not isinstance(snapshot, dict)
                or set(snapshot) != {"algorithm", "version", "digest"}
                or snapshot["algorithm"] != "sha-256" or type(snapshot["version"]) is not int
                or snapshot["version"] != 1 or not _hex(snapshot["digest"], 64)):
            _fail("transaction_registry_refused")
        owner_keys = sorted(registry["owners"])
        if any(not _hex(key, 64) for key in owner_keys):
            _fail("transaction_registry_refused")
        binding_count = len(owner_keys)
        if binding_count > MAX_MAP_ENTRIES:
            _fail("transaction_registry_refused")
        records = []
        physical = set()
        for owner_id in owner_keys:
            owner = registry["owners"][owner_id]
            if (not isinstance(owner, dict) or set(owner) != {"identity", "dev", "ino", "children"}
                    or not isinstance(owner["identity"], str) or _map_identity(owner["identity"]) != owner_id
                    or type(owner["dev"]) is not int or owner["dev"] < 0
                    or type(owner["ino"]) is not int or owner["ino"] < 0
                    or not isinstance(owner["children"], dict)):
                _fail("transaction_registry_refused")
            binding_count += len(owner["children"])
            if binding_count > MAX_MAP_ENTRIES:
                _fail("transaction_registry_refused")
            receipt = (owner["dev"], owner["ino"])
            if receipt in physical:
                _fail("transaction_registry_refused")
            physical.add(receipt)
            records.append((b"M", b"", owner_id.encode("ascii"), owner["identity"].encode("utf-8"),
                            str(owner["dev"]).encode("ascii"), str(owner["ino"]).encode("ascii")))
            for child_id in sorted(owner["children"]):
                child = owner["children"][child_id]
                if (not _hex(child_id, 64) or not isinstance(child, dict)
                        or set(child) != {"identity", "dev", "ino"}
                        or not isinstance(child["identity"], str)
                        or _map_identity(owner["identity"], child["identity"]) != child_id
                        or type(child["dev"]) is not int or child["dev"] < 0
                        or type(child["ino"]) is not int or child["ino"] < 0):
                    _fail("transaction_registry_refused")
                receipt = (child["dev"], child["ino"])
                if receipt in physical:
                    _fail("transaction_registry_refused")
                physical.add(receipt)
                records.append((b"C", owner_id.encode("ascii"), child_id.encode("ascii"),
                                child["identity"].encode("utf-8"), str(child["dev"]).encode("ascii"),
                                str(child["ino"]).encode("ascii")))
        if len(records) > MAX_MAP_ENTRIES:
            _fail("transaction_registry_refused")
        digest = hashlib.sha256()
        digest.update(M25_SNAPSHOT_DOMAIN)
        digest.update(struct.pack(">III", 2, 1, len(records)))
        for item in (m9["storage_binding"], m9["storage_instance"], m9["generation"]):
            encoded = item.encode("utf-8")
            digest.update(struct.pack(">I", len(encoded)))
            digest.update(encoded)
        for record in records:
            digest.update(record[0])
            for field in record[1:]:
                digest.update(struct.pack(">I", len(field)))
                digest.update(field)
        return digest.hexdigest()
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_registry_refused")


def _m25_assert_supported_runtime_bindings(map_object):
    if not isinstance(map_object, dict) or not isinstance(map_object.get("accounts"), list):
        _fail("transaction_registry_refused")
    count = 0
    for owner in map_object["accounts"]:
        if not isinstance(owner, dict) or not isinstance(owner.get("children"), list):
            _fail("transaction_registry_refused")
        count += 1 + len(owner["children"])
        if count > MAX_SUPPORTED_RUNTIME_BINDINGS:
            _fail("transaction_runtime_binding_limit")


def _m25_build_registry(layout, transaction, map_object, roots, enforce_runtime_cap=True):
    if enforce_runtime_cap:
        _m25_assert_supported_runtime_bindings(map_object)
    root_by_id = {root["id"]: root for root in roots}
    main_roots = {}
    children_by_main = {}
    for root in roots:
        if root["kind"] == "main":
            main_roots[root["id"]] = root
            children_by_main[root["id"]] = []
    for root in roots:
        if root["kind"] == "child":
            if root["parent"] not in children_by_main:
                _fail("transaction_manifest_mismatch")
            children_by_main[root["parent"]].append(root)
    owners = {}
    for owner in map_object["accounts"]:
        owner_id = _map_identity(owner["identity"])
        main_root = next((root for root in main_roots.values()
                          if root["_target_components"][0].decode("ascii") == owner_id), None)
        if main_root is None:
            _fail("transaction_manifest_mismatch")
        main_dev, main_ino = _root_identity_receipt(layout, main_root, "target")
        children = {}
        expected_children = {_map_identity(owner["identity"], child["identity"]): child
                             for child in owner["children"]}
        for child_root in children_by_main[main_root["id"]]:
            child_id = child_root["_target_components"][-1].decode("ascii")
            child = expected_children.get(child_id)
            if child is None:
                _fail("transaction_manifest_mismatch")
            child_dev, child_ino = _root_identity_receipt(layout, child_root, "target")
            children[child_id] = {"identity": child["identity"], "dev": child_dev, "ino": child_ino}
        if set(children) != set(expected_children):
            _fail("transaction_manifest_mismatch")
        owners[owner_id] = {
            "identity": owner["identity"],
            "dev": main_dev,
            "ino": main_ino,
            "children": children,
        }
    m9 = {
        "schema_version": 1,
        "storage_binding": transaction["storage_binding"],
        "storage_instance": transaction["storage_instance"],
        "generation": transaction["generation"],
        "acceptance_snapshot": {"algorithm": "sha-256", "version": 1, "digest": "0" * 64},
    }
    registry = {"version": 2, "owners": owners, "m9": m9}
    m9["acceptance_snapshot"]["digest"] = _m25_snapshot_digest(registry)
    try:
        encoded = json.dumps(registry, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
    except Exception:
        _fail("transaction_registry_refused")
    if not encoded or len(encoded) > MAX_REGISTRY_BYTES:
        _fail("transaction_registry_refused")
    return registry, encoded


def _m25_namespace_state(layout, map_object, registry_present, pending_present):
    expected = {".identity.lock"}
    if registry_present:
        expected.add(".identity.json")
    if pending_present:
        expected.add(".pending")
    expected.update(_map_identity(owner["identity"]) for owner in map_object["accounts"])
    if set(_directory_names(layout["namespace_fd"])) != expected:
        _fail("transaction_unsafe_scratch")


def _m25_verify_final_trees(layout, map_bytes, source_manifest_bytes, plan, stagedcopy, roots,
                            selected_groups):
    try:
        source_object = _manifest.load_json(source_manifest_bytes)
        groups = stagedcopy._root_groups(roots)
        _entries, records_by_root = stagedcopy._validate_overlapping_roots(groups, source_object)
        copied_main_ids = {main["id"] for main, _children in selected_groups}
        target_state = {"names": 0, "bytes": 0}
        for main, children in groups:
            expected = stagedcopy._source_expected((main, children), records_by_root)
            target_components = list(main["_target_components"])
            target_fd = _manifest.open_relative_directory(layout["namespace_fd"], target_components,
                                                          layout["storage_device"])
            try:
                stagedcopy._scan_target_root(target_fd, expected, layout["storage_device"],
                                             target_state, None,
                                             main["id"] not in copied_main_ids)
            finally:
                os.close(target_fd)
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_manifest_mismatch")


def _m25_target_manifest(layout, plan, artifact_path):
    target_plan = dict(plan)
    target_plan["operation"] = "create"
    target_plan["side"] = "target"
    target_plan["artifact_path"] = artifact_path
    target_plan["stores"] = dict(plan["stores"])
    target_plan["stores"]["native"] = layout["namespace_path"]
    try:
        store_paths, roots = _manifest.validate_plan(target_plan)
        value = _manifest.build_manifest(target_plan, store_paths, roots)
        encoded = _manifest.canonical_json(value)
        if not isinstance(encoded, bytes) or not encoded:
            _fail("transaction_manifest_mismatch")
        return encoded
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_manifest_mismatch")


def _m25_check_recovery_record_matches(record, roots, selected_groups):
    expected = {}
    root_by_id = {root["id"]: root for root in roots}
    for main, _children in selected_groups:
        root = root_by_id[main["id"]]
        expected[root["id"]] = root
    if record is None or len(record["roots"]) != len(expected):
        _fail("transaction_recovery_refused")
    for entry in record["roots"]:
        root = expected.get(entry["id"])
        if (root is None or entry["source_store"] != root["source_store"]
                or entry["source_path"] != root["source_path_hex"]
                or entry["target_path"] != root["target_path_hex"]):
            _fail("transaction_recovery_refused")
    if record["version"] == 2:
        expected_parents = {
            tuple(root_by_id[main["id"]]["source_path_hex"][:-1])
            for main, _children in selected_groups
            if root_by_id[main["id"]]["source_store"] == "legacy"
        }
        actual_parents = {tuple(item["source_path"]) for item in record["parents"]}
        if actual_parents != expected_parents:
            _fail("transaction_recovery_refused")


def _m25_recovery_parent_states(layout, record, phase):
    if record["version"] != 2:
        return {}
    states = {}
    for parent in record["parents"]:
        source_path = tuple(parent["source_path"])
        source_name = os.fsdecode(bytes.fromhex(parent["source_path"][0]))
        try:
            source_info = _stat(source_name, dir_fd=layout["storage_fd"], follow_symlinks=False)
            source_present = True
        except FileNotFoundError:
            source_info = None
            source_present = False
        except OSError:
            _fail("transaction_recovery_refused")
        try:
            recovery_info = _stat(parent["recovery_name"], dir_fd=layout["control_fd"],
                                  follow_symlinks=False)
            recovery_present = True
        except FileNotFoundError:
            recovery_info = None
            recovery_present = False
        except OSError:
            _fail("transaction_recovery_refused")
        if source_present == recovery_present:
            _fail("transaction_recovery_refused")
        for info in (source_info, recovery_info):
            if info is not None and (not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode)
                                     or (info.st_dev, info.st_ino) != (parent["device"], parent["inode"])):
                _fail("transaction_recovery_refused")
        expected_children = {
            os.fsdecode(bytes.fromhex(root["source_path"][-1]))
            for root in record["roots"]
            if root["source_store"] == "legacy" and tuple(root["source_path"][:-1]) == source_path
        }
        if source_present:
            parent_fd = _open_parent_for_components(layout["storage_fd"],
                                                    [bytes.fromhex(parent["source_path"][0])],
                                                    layout["storage_device"])
            try:
                if set(_directory_names(parent_fd)) - expected_children:
                    _fail("transaction_recovery_refused")
            finally:
                os.close(parent_fd)
        else:
            parent_fd = _open_parent_for_components(layout["control_fd"],
                                                    [os.fsencode(parent["recovery_name"])],
                                                    layout["storage_device"])
            try:
                if _directory_names(parent_fd):
                    _fail("transaction_recovery_refused")
            finally:
                os.close(parent_fd)
        if phase != "RECOVERY_RENAMING" and source_present:
            _fail("transaction_recovery_refused")
        states[source_path] = source_present
    return states


def _m25_move_roots(layout, record, roots, stagedcopy, selected_groups, stage_fd):
    root_by_id = {root["id"]: root for root in roots}
    entries = {entry["id"]: entry for entry in record["roots"]}
    for main, _children in selected_groups:
        root = root_by_id[main["id"]]
        entry = entries[root["id"]]
        source_components = root["_source_components"]
        source_name = os.fsdecode(source_components[-1])
        store_fd = layout["storage_fd"] if root["source_store"] == "legacy" else layout["namespace_fd"]
        parent_fd = _open_parent_for_components(store_fd, source_components[:-1], layout["storage_device"])
        try:
            try:
                source_info = _stat(source_name, dir_fd=parent_fd, follow_symlinks=False)
            except OSError:
                _fail("transaction_object_replaced")
            if (not stat.S_ISDIR(source_info.st_mode) or source_info.st_dev != entry["device"]
                    or source_info.st_ino != entry["inode"] or stat.S_ISLNK(source_info.st_mode)):
                _fail("transaction_object_replaced")
            try:
                _stat(entry["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
                _fail("transaction_scratch_collision")
            except FileNotFoundError:
                pass
            try:
                _rename_noreplace(source_name, entry["recovery_name"], src_dir_fd=parent_fd,
                                  dst_dir_fd=layout["control_fd"])
            except FileExistsError:
                _fail("transaction_scratch_collision")
            except OSError:
                _fail("transaction_rename_refused")
            try:
                source_after = _stat(source_name, dir_fd=parent_fd, follow_symlinks=False)
            except FileNotFoundError:
                source_after = None
            except OSError:
                _fail("transaction_object_replaced")
            if source_after is not None:
                _fail("transaction_object_replaced")
            try:
                moved = _stat(entry["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
            except OSError:
                _fail("transaction_object_replaced")
            if (not stat.S_ISDIR(moved.st_mode) or moved.st_dev != entry["device"]
                    or moved.st_ino != entry["inode"]):
                _fail("transaction_object_replaced")
            try:
                _fsync(parent_fd)
                _fsync(layout["control_fd"])
            except OSError:
                _fail("transaction_durability_refused")
            moved_after = _stat(entry["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
            if moved_after.st_dev != entry["device"] or moved_after.st_ino != entry["inode"]:
                _fail("transaction_object_replaced")
        finally:
            os.close(parent_fd)

    for main, _children in selected_groups:
        target_name = os.fsdecode(main["_target_components"][0])
        stage_info = _stat(target_name, dir_fd=stage_fd, follow_symlinks=False)
        if not stat.S_ISDIR(stage_info.st_mode) or stage_info.st_dev != layout["storage_device"]:
            _fail("transaction_manifest_mismatch")
        try:
            _stat(target_name, dir_fd=layout["namespace_fd"], follow_symlinks=False)
            _fail("transaction_target_collision")
        except FileNotFoundError:
            pass
        try:
            _rename_noreplace(target_name, target_name, src_dir_fd=stage_fd,
                              dst_dir_fd=layout["namespace_fd"])
        except FileExistsError:
            _fail("transaction_target_collision")
        except OSError:
            _fail("transaction_rename_refused")
        try:
            _fsync(stage_fd)
            _fsync(layout["namespace_fd"])
        except OSError:
            _fail("transaction_durability_refused")
        try:
            _stat(target_name, dir_fd=stage_fd, follow_symlinks=False)
            _fail("transaction_object_replaced")
        except FileNotFoundError:
            pass
        target_after = _stat(target_name, dir_fd=layout["namespace_fd"], follow_symlinks=False)
        if (not stat.S_ISDIR(target_after.st_mode) or target_after.st_dev != stage_info.st_dev
                or target_after.st_ino != stage_info.st_ino):
            _fail("transaction_object_replaced")


def _m25_move_legacy_parents(layout, record):
    if record["version"] != 2:
        return
    for parent in record["parents"]:
        source_name = os.fsdecode(bytes.fromhex(parent["source_path"][0]))
        try:
            source_info = _stat(source_name, dir_fd=layout["storage_fd"], follow_symlinks=False)
            source_present = True
        except FileNotFoundError:
            source_info = None
            source_present = False
        except OSError:
            _fail("transaction_recovery_refused")
        try:
            recovery_info = _stat(parent["recovery_name"], dir_fd=layout["control_fd"],
                                  follow_symlinks=False)
            recovery_present = True
        except FileNotFoundError:
            recovery_info = None
            recovery_present = False
        except OSError:
            _fail("transaction_recovery_refused")
        if source_present == recovery_present:
            _fail("transaction_recovery_refused")
        current = source_info if source_present else recovery_info
        if (not stat.S_ISDIR(current.st_mode) or stat.S_ISLNK(current.st_mode)
                or (current.st_dev, current.st_ino) != (parent["device"], parent["inode"])):
            _fail("transaction_recovery_refused")
        if not source_present:
            continue
        source_fd = _open_parent_for_components(layout["storage_fd"],
                                                [bytes.fromhex(parent["source_path"][0])],
                                                layout["storage_device"])
        try:
            if _directory_names(source_fd):
                _fail("transaction_recovery_refused")
            try:
                _rename_noreplace(source_name, parent["recovery_name"],
                                  src_dir_fd=layout["storage_fd"], dst_dir_fd=layout["control_fd"])
                _fsync(layout["storage_fd"])
                _fsync(layout["control_fd"])
            except OSError:
                _fail("transaction_durability_refused")
        finally:
            os.close(source_fd)
        try:
            _stat(source_name, dir_fd=layout["storage_fd"], follow_symlinks=False)
            _fail("transaction_object_replaced")
        except FileNotFoundError:
            pass
        moved = _stat(parent["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
        if (moved.st_dev, moved.st_ino) != (parent["device"], parent["inode"]):
            _fail("transaction_object_replaced")
        moved_fd = _open_parent_for_components(layout["control_fd"],
                                               [os.fsencode(parent["recovery_name"])],
                                               layout["storage_device"])
        try:
            if _directory_names(moved_fd):
                _fail("transaction_recovery_refused")
        finally:
            os.close(moved_fd)


def _m25_restore_pending(layout):
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC
    try:
        fd = _open(".pending", flags, 0o600, dir_fd=layout["namespace_fd"])
    except FileExistsError:
        if not _pending_state(layout["namespace_fd"], layout["storage_device"]):
            _fail("transaction_pending_refused")
        return
    except OSError:
        _fail("transaction_pending_refused")
    try:
        _assert_private_file(fd, layout["storage_device"])
        _fsync(fd)
    except OSError:
        os.close(fd)
        _fail("transaction_pending_refused")
    except TransactionError:
        os.close(fd)
        raise
    try:
        os.close(fd)
    except OSError:
        _fail("transaction_pending_refused")
    try:
        _fsync(layout["namespace_fd"])
    except OSError:
        _fail("transaction_pending_refused")
    if not _pending_state(layout["namespace_fd"], layout["storage_device"]):
        _fail("transaction_pending_refused")


def _m25_remove_pending_after_publication(layout):
    if not _pending_state(layout["namespace_fd"], layout["storage_device"]):
        _fail("transaction_pending_refused")
    try:
        _unlink(".pending", dir_fd=layout["namespace_fd"])
    except OSError:
        if not _pending_state(layout["namespace_fd"], layout["storage_device"]):
            _m25_restore_pending(layout)
        _fail("transaction_pending_refused")
    try:
        _fsync(layout["namespace_fd"])
    except OSError:
        _m25_restore_pending(layout)
        _fail("transaction_durability_refused")
    if _pending_state(layout["namespace_fd"], layout["storage_device"]):
        _fail("transaction_pending_refused")


def _expected_control_names(control_fd, transaction):
    record = _read_recovery_record(control_fd, transaction)
    recovery_names = ([] if record is None else
                      [item["recovery_name"] for item in record["roots"]] +
                      [item["recovery_name"] for item in record.get("parents", [])])
    plan = _read_rollback_plan(control_fd, _fstat(control_fd).st_dev, transaction, optional=True)
    optional_names = []
    if plan is not None:
        optional_names.extend(item["quarantine_name"] for item in plan["roots"] if item["target_present"])
        if plan["stage"]["present"]:
            optional_names.append(plan["stage"]["quarantine_name"])
        if plan["registry_target"]["present"]:
            optional_names.append(plan["registry_target"]["quarantine_name"])
    if transaction["phase"] in M26_ROLLBACK_PHASES:
        optional_names.extend(recovery_names)
    _validate_control_names(control_fd, transaction["transaction_id"], transaction["evidence_refs"],
                            phase=transaction["phase"], extra_names=recovery_names,
                            optional_names=optional_names)
    return record


def _m25_static_source_evidence(layout, transaction, map_bytes, plan):
    refs = transaction["evidence_refs"]
    if refs["registry_snapshot"] is None or refs["source_manifest"] is None:
        _fail("transaction_evidence_missing")
    snapshot = _read_snapshot(layout["control_fd"], refs["registry_snapshot"],
                              transaction["original_registry"], layout["storage_device"])
    source_bytes = _read_source_evidence(layout["control_fd"], refs["source_manifest"],
                                         layout["storage_device"])
    try:
        _store_paths, roots = _manifest.validate_plan(plan)
        _validate_map_plan(map_bytes, plan)
        source_object = _manifest.load_json(source_bytes)
        if _manifest.canonical_json(source_object) != source_bytes:
            _fail("transaction_manifest_mismatch")
        _manifest.validate_manifest_object(source_object, "source", roots)
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_manifest_mismatch")
    return snapshot, source_bytes, source_object, roots


def _m25_original_registry_still_present(layout, transaction, snapshot):
    current = _read_registry(layout["namespace_fd"], layout["storage_device"])
    if transaction["original_registry"]["state"] == "absent":
        if current is not None or snapshot != ABSENT_SNAPSHOT:
            _fail("transaction_registry_mismatch")
    elif current != snapshot:
        _fail("transaction_registry_mismatch")


def _m25_source_root_matches(layout, root, entry):
    components = root["_source_components"]
    store_fd = layout["storage_fd"] if root["source_store"] == "legacy" else layout["namespace_fd"]
    if root["source_store"] == "legacy" and len(components) == 2:
        try:
            _stat(os.fsdecode(components[0]), dir_fd=store_fd, follow_symlinks=False)
        except FileNotFoundError:
            return False
        except OSError:
            _fail("transaction_object_replaced")
    parent_fd = _open_parent_for_components(store_fd, components[:-1], layout["storage_device"])
    try:
        try:
            info = _stat(os.fsdecode(components[-1]), dir_fd=parent_fd, follow_symlinks=False)
        except FileNotFoundError:
            return False
        except OSError:
            _fail("transaction_object_replaced")
        if not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode) or info.st_dev != entry["device"]:
            _fail("transaction_object_replaced")
        if info.st_ino != entry["inode"]:
            if (root["source_store"] == root["target_store"] == "native"
                    and root["_source_components"] == root["_target_components"]):
                return False
            _fail("transaction_object_replaced")
        return True
    finally:
        os.close(parent_fd)


def _m25_recovery_state(layout, transaction, record, roots, selected_groups, phase):
    _m25_check_recovery_record_matches(record, roots, selected_groups)
    entries = {entry["id"]: entry for entry in record["roots"]}
    root_by_id = {root["id"]: root for root in roots}
    parent_states = _m25_recovery_parent_states(layout, record, phase)
    for main, _children in selected_groups:
        entry = entries[main["id"]]
        root = root_by_id[main["id"]]
        parent_present = True
        if root["source_store"] == "legacy" and record["version"] == 2:
            parent_path = tuple(root["source_path_hex"][:-1])
            parent_present = parent_states.get(parent_path, False)
        source_present = parent_present and _m25_source_root_matches(layout, root, entry)
        try:
            recovery_info = _stat(entry["recovery_name"], dir_fd=layout["control_fd"],
                                  follow_symlinks=False)
            recovery_present = True
        except FileNotFoundError:
            recovery_info = None
            recovery_present = False
        except OSError:
            _fail("transaction_recovery_refused")
        if source_present == recovery_present:
            _fail("transaction_recovery_refused")
        if recovery_present:
            if (not stat.S_ISDIR(recovery_info.st_mode) or stat.S_ISLNK(recovery_info.st_mode)
                    or recovery_info.st_dev != entry["device"] or recovery_info.st_ino != entry["inode"]):
                _fail("transaction_recovery_refused")
        if phase != "RECOVERY_RENAMING" and (source_present or not recovery_present):
            _fail("transaction_recovery_refused")


def _m25_stage_state(layout, transaction, roots, selected_groups, source_object, phase):
    stage_name = M25_STAGING_PREFIX + transaction["transaction_id"]
    try:
        stage_fd, _stage_info = _safe_directory_at(layout["control_fd"], stage_name,
                                                   layout["storage_device"], create=False)
    except TransactionError as error:
        if error.code == "transaction_missing_control" and phase in ("STAGING", "REGISTRY_PUBLISHED"):
            return
        raise
    try:
        names = set(_directory_names(stage_fd))
        expected = {os.fsdecode(main["_target_components"][0]) for main, _children in selected_groups}
        if names - expected:
            _fail("transaction_unsafe_scratch")
        if phase == "TARGET_VERIFIED" and names != expected:
            _fail("transaction_manifest_mismatch")
        if phase in ("NATIVE_PATHS_PUBLISHED", "REGISTRY_PUBLISHED") and names:
            _fail("transaction_unsafe_scratch")
        if phase == "RECOVERY_RENAMING" and not names <= expected:
            _fail("transaction_unsafe_scratch")
        if phase in ("TARGET_VERIFIED", "RECOVERY_RENAMING"):
            stagedcopy = _load_stagedcopy_module()
            groups = stagedcopy._root_groups(roots)
            _entries, records_by_root = stagedcopy._validate_overlapping_roots(groups, source_object)
            selected_ids = {main["id"] for main, _children in selected_groups}
            state = {"names": 0, "bytes": 0}
            for main, children in groups:
                if main["id"] not in selected_ids:
                    continue
                target_name = os.fsdecode(main["_target_components"][0])
                if target_name not in names:
                    continue
                target_fd = _manifest.open_relative_directory(stage_fd, [os.fsencode(target_name)],
                                                              layout["storage_device"])
                try:
                    expected_tree = stagedcopy._source_expected((main, children), records_by_root)
                    stagedcopy._scan_target_root(target_fd, expected_tree, layout["storage_device"],
                                                 state, None, False)
                finally:
                    os.close(target_fd)
            if phase == "TARGET_VERIFIED" and len(names) != len(expected):
                _fail("transaction_manifest_mismatch")
    finally:
        os.close(stage_fd)


def _m25_target_manifest_matches(layout, transaction, plan):
    reference = transaction["evidence_refs"]["target_manifest"]
    if reference is None:
        _fail("transaction_evidence_missing")
    name = "target-" + reference + ".json"
    artifact_path = os.path.join(_m25_control_path(layout), name)
    actual, _info = _read_file_at(layout["control_fd"], name, layout["storage_device"], MAX_MANIFEST_BYTES)
    expected = _m25_target_manifest(layout, plan, artifact_path)
    if actual != expected:
        _fail("transaction_manifest_mismatch")


def _m26_acceptance_absent(layout):
    parent_path = os.path.dirname(layout["storage_path"]) or "/"
    try:
        parent_fd, _canonical = _open_absolute_directory(parent_path)
    except Exception:
        _fail("transaction_acceptance_refused")
    try:
        try:
            _stat(".account-storage-m9-acceptance.json", dir_fd=parent_fd, follow_symlinks=False)
            _fail("transaction_acceptance_refused")
        except FileNotFoundError:
            return
        except TransactionError:
            raise
        except OSError:
            _fail("transaction_acceptance_refused")
    finally:
        os.close(parent_fd)


def _m26_root_stat(layout, store_name, components):
    store_fd = layout["storage_fd"] if store_name == "legacy" else layout["namespace_fd"]
    if store_name == "legacy" and len(components) == 2:
        try:
            _stat(os.fsdecode(components[0]), dir_fd=store_fd, follow_symlinks=False)
        except FileNotFoundError:
            return None
        except OSError:
            _fail("transaction_object_replaced")
    parent_fd = _open_parent_for_components(store_fd, components[:-1], layout["storage_device"])
    try:
        try:
            info = _stat(os.fsdecode(components[-1]), dir_fd=parent_fd, follow_symlinks=False)
        except FileNotFoundError:
            return None
        except OSError:
            _fail("transaction_object_replaced")
        if (not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode)
                or info.st_dev != layout["storage_device"]):
            _fail("transaction_object_replaced")
        return info
    finally:
        os.close(parent_fd)


def _m26_scan_target(layout, main, children, records_by_root, source_object, store_fd, root_name,
                     expected_device, expected_inode=None):
    stagedcopy = _load_stagedcopy_module()
    try:
        root_fd = _manifest.open_relative_directory(store_fd, [os.fsencode(root_name)], expected_device)
    except Exception:
        _fail("transaction_manifest_mismatch")
    try:
        info = _fstat(root_fd)
        if (not stat.S_ISDIR(info.st_mode) or info.st_dev != expected_device
                or (expected_inode is not None and info.st_ino != expected_inode)):
            _fail("transaction_object_replaced")
        expected = stagedcopy._source_expected((main, children), records_by_root)
        state = {"names": 0, "bytes": 0}
        stagedcopy._scan_target_root(root_fd, expected, expected_device, state, None, False)
        return info
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_manifest_mismatch")
    finally:
        os.close(root_fd)


def _m26_scan_published_targets(layout, transaction, roots, selected_groups, source_object, phase, record):
    target_receipts = {}
    recovery_entries = {} if record is None else {entry["id"]: entry for entry in record["roots"]}
    stagedcopy = _load_stagedcopy_module()
    groups = stagedcopy._root_groups(roots)
    _entries, records_by_root = stagedcopy._validate_overlapping_roots(groups, source_object)
    for main, children in selected_groups:
        root = next(item for item in roots if item["id"] == main["id"])
        recovery = recovery_entries.get(root["id"])
        source_present = True
        if recovery is not None:
            source_present = _m25_source_root_matches(layout, root, recovery)
        source_alias = (root["source_store"] == root["target_store"] == "native"
                        and root["_source_components"] == root["_target_components"])
        target_name = os.fsdecode(root["_target_components"][0])
        target_info = None
        try:
            target_info = _stat(target_name, dir_fd=layout["namespace_fd"], follow_symlinks=False)
        except FileNotFoundError:
            pass
        except OSError:
            _fail("transaction_object_replaced")
        if source_alias and source_present:
            original_receipt = ((recovery["device"], recovery["inode"]) if recovery is not None
                                else _root_identity_receipt(layout, root, "source"))
            target_is_original = bool(target_info is not None
                                      and (target_info.st_dev, target_info.st_ino) == original_receipt)
        else:
            target_is_original = False
        published = target_info is not None and not target_is_original
        if target_info is not None and (not stat.S_ISDIR(target_info.st_mode)
                                        or stat.S_ISLNK(target_info.st_mode)
                                        or target_info.st_dev != layout["storage_device"]):
            _fail("transaction_object_replaced")
        if source_present and published and not source_alias:
            _fail("transaction_recovery_refused")
        if phase in ("PENDING", "STAGING", "TARGET_VERIFIED") and published:
            _fail("transaction_target_collision")
        if phase in ("NATIVE_PATHS_PUBLISHED", "REGISTRY_PUBLISHED") and not published:
            _fail("transaction_recovery_refused")
        if published:
            _m26_scan_target(layout, main, children, records_by_root, source_object,
                             layout["namespace_fd"], target_name, layout["storage_device"], target_info.st_ino)
            target_receipts[root["id"]] = (int(target_info.st_dev), int(target_info.st_ino))
    return target_receipts


def _m26_preflight_state(layout, transaction, map_bytes, plan, public_key_pem,
                         expected_authority_fingerprint, expected_environment):
    phase = transaction["phase"]
    if (transaction["version"] != VERSION or phase == "TRAFFIC_ACCEPTED"
            or phase not in ("PENDING",) + tuple(M25_PHASES)
            or transaction["evidence_refs"]["acceptance_record"] is not None):
        _fail("transaction_rollback_refused")
    _m26_acceptance_absent(layout)
    _read_compatibility_attestation(layout, transaction, map_bytes, plan, public_key_pem,
                                    expected_authority_fingerprint, expected_environment)
    _expected_control_names(layout["control_fd"], transaction)
    pending = _pending_state(layout["namespace_fd"], layout["storage_device"])
    if phase != "REGISTRY_PUBLISHED" and not pending:
        _fail("transaction_ambiguous_state")
    if phase == "REGISTRY_PUBLISHED" and pending not in (True, False):
        _fail("transaction_ambiguous_state")
    snapshot, source_bytes, source_object, roots = _m25_static_source_evidence(
        layout, transaction, map_bytes, plan)
    map_object = _parse_ownership_map(map_bytes)
    stagedcopy = _load_stagedcopy_module()
    _groups, selected_groups = _m25_copy_groups(stagedcopy, roots)
    record = _read_recovery_record(layout["control_fd"], transaction)
    refs = transaction["evidence_refs"]
    if phase in ("PENDING", "STAGING", "TARGET_VERIFIED"):
        if record is not None or refs["rollback_record"] is not None or refs["target_manifest"] is not None:
            _fail("transaction_invalid")
        _verify_evidence(layout, transaction, layout["storage_path"], map_bytes, plan)
        current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
        if current_registry != (None if transaction["original_registry"]["state"] == "absent" else snapshot):
            _fail("transaction_registry_mismatch")
        if phase == "PENDING" and M25_STAGING_PREFIX + transaction["transaction_id"] in _directory_names(layout["control_fd"]):
            _fail("transaction_unsafe_scratch")
        if phase != "PENDING":
            _m25_stage_state(layout, transaction, roots, selected_groups, source_object, phase)
    else:
        if refs["rollback_record"] is None or record is None:
            _fail("transaction_recovery_refused")
        if phase == "RECOVERY_RENAMING" and refs["target_manifest"] is not None:
            _fail("transaction_invalid")
        if phase in ("NATIVE_PATHS_PUBLISHED", "REGISTRY_PUBLISHED") and refs["target_manifest"] is None:
            _fail("transaction_invalid")
        _m25_recovery_state(layout, transaction, record, roots, selected_groups, phase)
        _m25_stage_state(layout, transaction, roots, selected_groups, source_object, phase)
    target_receipts = _m26_scan_published_targets(layout, transaction, roots, selected_groups,
                                                  source_object, phase, record)
    registry_target_bytes = None
    registry_target_present = False
    current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
    if phase in ("NATIVE_PATHS_PUBLISHED", "REGISTRY_PUBLISHED"):
        _m25_verify_final_trees(layout, map_bytes, source_bytes, plan, stagedcopy, roots, selected_groups)
        _m25_target_manifest_matches(layout, transaction, plan)
        expected_registry_object, registry_target_bytes = _m25_build_registry(
            layout, transaction, map_object, roots, enforce_runtime_cap=False)
        if current_registry == registry_target_bytes:
            registry_target_present = True
        elif current_registry != (None if transaction["original_registry"]["state"] == "absent" else snapshot):
            _fail("transaction_registry_mismatch")
        if phase == "REGISTRY_PUBLISHED" and not registry_target_present:
            _fail("transaction_registry_mismatch")
        _m25_namespace_state(layout, map_object, current_registry is not None, pending)
        if _m25_snapshot_digest(expected_registry_object) != expected_registry_object["m9"]["acceptance_snapshot"]["digest"]:
            _fail("transaction_registry_mismatch")
    elif current_registry != (None if transaction["original_registry"]["state"] == "absent" else snapshot):
        _fail("transaction_registry_mismatch")
    return {
        "snapshot": snapshot,
        "source_bytes": source_bytes,
        "source_object": source_object,
        "roots": roots,
        "map_object": map_object,
        "selected_groups": selected_groups,
        "record": record,
        "pending": pending,
        "target_receipts": target_receipts,
        "registry_target_present": registry_target_present,
        "registry_target_bytes": registry_target_bytes,
    }


def _m26_build_rollback_plan(layout, transaction, state):
    phase = transaction["phase"]
    record = state["record"]
    recovery_entries = {} if record is None else {item["id"]: item for item in record["roots"]}
    stage_name = M25_STAGING_PREFIX + transaction["transaction_id"]
    stage_info = None
    try:
        stage_info = _stat(stage_name, dir_fd=layout["control_fd"], follow_symlinks=False)
    except FileNotFoundError:
        pass
    except OSError:
        _fail("transaction_unsafe_scratch")
    if stage_info is not None and (not stat.S_ISDIR(stage_info.st_mode)
                                   or stat.S_ISLNK(stage_info.st_mode)
                                   or stage_info.st_dev != layout["storage_device"]):
        _fail("transaction_unsafe_scratch")
    stage = {
        "present": stage_info is not None,
        "device": int(stage_info.st_dev) if stage_info is not None else None,
        "inode": int(stage_info.st_ino) if stage_info is not None else None,
        "quarantine_name": "rollback-stage-" + transaction["transaction_id"] if stage_info is not None else None,
    }
    registry_target = {"present": False, "sha256": None, "device": None, "inode": None, "quarantine_name": None}
    if state["registry_target_present"]:
        try:
            registry_info = _stat(".identity.json", dir_fd=layout["namespace_fd"], follow_symlinks=False)
        except OSError:
            _fail("transaction_registry_mismatch")
        if not stat.S_ISREG(registry_info.st_mode) or stat.S_ISLNK(registry_info.st_mode):
            _fail("transaction_registry_mismatch")
        registry_target = {
            "present": True,
            "sha256": hashlib.sha256(state["registry_target_bytes"]).hexdigest(),
            "device": int(registry_info.st_dev),
            "inode": int(registry_info.st_ino),
            "quarantine_name": "rollback-registry-" + transaction["transaction_id"],
        }
    recovery_by_id = {item["id"]: item for item in recovery_entries.values()}
    root_entries = []
    for main, _children in state["selected_groups"]:
        root = next(item for item in state["roots"] if item["id"] == main["id"])
        recovery = recovery_by_id.get(root["id"])
        if recovery is not None:
            source_device, source_inode = recovery["device"], recovery["inode"]
        else:
            source_device, source_inode = _root_identity_receipt(layout, root, "source")
        target_receipt = state["target_receipts"].get(root["id"])
        root_entries.append({
            "id": root["id"],
            "source_store": root["source_store"],
            "source_path": list(root["source_path_hex"]),
            "target_path": list(root["target_path_hex"]),
            "recovery_name": recovery["recovery_name"] if recovery is not None else None,
            "source_device": int(source_device),
            "source_inode": int(source_inode),
            "target_present": target_receipt is not None,
            "target_device": target_receipt[0] if target_receipt is not None else None,
            "target_inode": target_receipt[1] if target_receipt is not None else None,
            "quarantine_name": "rollback-target-" + transaction["transaction_id"] + "-" + root["id"],
        })
    root_entries.sort(key=lambda item: item["id"])
    parent_entries = ([] if state["record"] is None else
                      [dict(item) for item in state["record"].get("parents", [])])
    return {
        "format": M26_ROLLBACK_PLAN_FORMAT,
        "version": 2,
        "transaction_id": transaction["transaction_id"],
        "storage_binding": transaction["storage_binding"],
        "map_sha256": transaction["map_sha256"],
        "generation": transaction["generation"],
        "phase_before": phase,
        "original_registry": dict(transaction["original_registry"]),
        "stage": stage,
        "registry_target": registry_target,
        "roots": root_entries,
        "parents": parent_entries,
    }


def _m26_validate_rollback_parents(layout, rollback_plan):
    parents = rollback_plan.get("parents", [])
    expected_paths = set()
    expected_children_by_path = {}
    for root in rollback_plan["roots"]:
        if root["source_store"] != "legacy":
            continue
        if len(root["source_path"]) != 2:
            _fail("transaction_rollback_refused")
        source_path = tuple(root["source_path"][:-1])
        expected_paths.add(source_path)
        expected_children_by_path.setdefault(source_path, set()).add(
            os.fsdecode(bytes.fromhex(root["source_path"][-1])))
    actual_paths = {tuple(parent["source_path"]) for parent in parents}
    if rollback_plan["version"] == 2 and actual_paths and actual_paths != expected_paths:
        _fail("transaction_rollback_refused")
    if rollback_plan["version"] == 1 and parents:
        _fail("transaction_rollback_refused")

    states = {}
    if rollback_plan["version"] == 1:
        # Version-1 plans did not bind legacy parent receipts. Preserve their
        # prior contract by requiring those parents to remain at their paths.
        for source_path in expected_paths:
            source_name = os.fsdecode(bytes.fromhex(source_path[0]))
            try:
                info = _stat(source_name, dir_fd=layout["storage_fd"], follow_symlinks=False)
            except OSError:
                _fail("transaction_rollback_refused")
            if (not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode)
                    or info.st_dev != layout["storage_device"]):
                _fail("transaction_rollback_refused")
            states[source_path] = True
        return states

    if not parents:
        # No parent was removed by this transaction. This covers the original
        # pre-M2.5 phases and readable version-1 M2.5 recovery records.
        for source_path in expected_paths:
            source_name = os.fsdecode(bytes.fromhex(source_path[0]))
            try:
                info = _stat(source_name, dir_fd=layout["storage_fd"], follow_symlinks=False)
            except OSError:
                _fail("transaction_rollback_refused")
            if (not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode)
                    or info.st_dev != layout["storage_device"]):
                _fail("transaction_rollback_refused")
            states[source_path] = True
        return states

    for parent in parents:
        source_path = tuple(parent["source_path"])
        source_name = os.fsdecode(bytes.fromhex(source_path[0]))
        try:
            source_info = _stat(source_name, dir_fd=layout["storage_fd"], follow_symlinks=False)
            source_present = True
        except FileNotFoundError:
            source_info = None
            source_present = False
        except OSError:
            _fail("transaction_rollback_refused")
        try:
            recovery_info = _stat(parent["recovery_name"], dir_fd=layout["control_fd"],
                                  follow_symlinks=False)
            recovery_present = True
        except FileNotFoundError:
            recovery_info = None
            recovery_present = False
        except OSError:
            _fail("transaction_rollback_refused")
        if source_present == recovery_present:
            _fail("transaction_rollback_refused")
        for info in (source_info, recovery_info):
            if info is not None and (not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode)
                                     or (info.st_dev, info.st_ino) != (parent["device"], parent["inode"])):
                _fail("transaction_rollback_refused")
        if source_present:
            parent_fd = _open_parent_for_components(layout["storage_fd"],
                                                    [bytes.fromhex(source_path[0])],
                                                    layout["storage_device"])
            try:
                if set(_directory_names(parent_fd)) - expected_children_by_path.get(source_path, set()):
                    _fail("transaction_rollback_refused")
            finally:
                os.close(parent_fd)
        else:
            parent_fd = _open_parent_for_components(layout["control_fd"],
                                                    [os.fsencode(parent["recovery_name"])],
                                                    layout["storage_device"])
            try:
                if _directory_names(parent_fd):
                    _fail("transaction_rollback_refused")
            finally:
                os.close(parent_fd)
        states[source_path] = source_present
    return states


def _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                       expected_authority_fingerprint, expected_environment, rollback_plan):
    phase = transaction["phase"]
    if (transaction["version"] != VERSION or phase not in M26_ROLLBACK_PHASES
            or transaction["evidence_refs"].get("acceptance_record") is not None
            or transaction["evidence_refs"].get("rollback_plan") is None
            or rollback_plan is None or rollback_plan["transaction_id"] != transaction["transaction_id"]):
        _fail("transaction_rollback_refused")
    _m26_acceptance_absent(layout)
    _expected_control_names(layout["control_fd"], transaction)
    _read_compatibility_attestation(layout, transaction, map_bytes, plan, public_key_pem,
                                    expected_authority_fingerprint, expected_environment)
    snapshot, source_bytes, source_object, roots = _m25_static_source_evidence(
        layout, transaction, map_bytes, plan)
    stagedcopy = _load_stagedcopy_module()
    _groups, selected_groups = _m25_copy_groups(stagedcopy, roots)
    recovery_record = _read_recovery_record(layout["control_fd"], transaction)
    expected_parents = ([] if recovery_record is None else
                        [dict(item) for item in recovery_record.get("parents", [])])
    if rollback_plan.get("parents", []) != expected_parents:
        _fail("transaction_rollback_refused")
    parent_states = _m26_validate_rollback_parents(layout, rollback_plan)
    source_roots = {item["id"]: item for item in roots}
    plan_roots = {item["id"]: item for item in rollback_plan["roots"]}
    if set(plan_roots) != {main["id"] for main, _children in selected_groups}:
        _fail("transaction_rollback_refused")
    for main, children in selected_groups:
        root = source_roots[main["id"]]
        saved = plan_roots[main["id"]]
        if (saved["source_store"] != root["source_store"] or saved["source_path"] != root["source_path_hex"]
                or saved["target_path"] != root["target_path_hex"]):
            _fail("transaction_rollback_refused")
        source_info = _m26_root_stat(layout, root["source_store"], root["_source_components"])
        source_alias = (root["source_store"] == root["target_store"] == "native"
                        and root["_source_components"] == root["_target_components"])
        source_is_original = bool(source_info is not None
                                  and (source_info.st_dev, source_info.st_ino)
                                  == (saved["source_device"], saved["source_inode"]))
        source_is_target = bool(saved["target_present"] and source_alias and source_info is not None
                                and (source_info.st_dev, source_info.st_ino)
                                == (saved["target_device"], saved["target_inode"]))
        if source_info is not None and not source_is_original and not source_is_target:
            _fail("transaction_object_replaced")
        recovery_info = None
        if saved["recovery_name"] is not None:
            try:
                recovery_info = _stat(saved["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
            except FileNotFoundError:
                pass
            except OSError:
                _fail("transaction_recovery_refused")
            if recovery_info is not None and (not stat.S_ISDIR(recovery_info.st_mode)
                                              or stat.S_ISLNK(recovery_info.st_mode)
                                              or (recovery_info.st_dev, recovery_info.st_ino)
                                              != (saved["source_device"], saved["source_inode"])):
                _fail("transaction_recovery_refused")
            if bool(recovery_info) == source_is_original:
                _fail("transaction_recovery_refused")
        elif not source_is_original:
            _fail("transaction_recovery_refused")

        target_info = _m26_root_stat(layout, "native", root["_target_components"])
        target_at_path = False
        if target_info is not None:
            if source_alias and source_is_original:
                target_at_path = False
            elif saved["target_present"] and (target_info.st_dev, target_info.st_ino) == (
                    saved["target_device"], saved["target_inode"]):
                target_at_path = True
            elif source_alias and source_is_original and (target_info.st_dev, target_info.st_ino) == (
                    saved["source_device"], saved["source_inode"]):
                target_at_path = False
            else:
                _fail("transaction_object_replaced")
        quarantine_info = None
        try:
            quarantine_info = _stat(saved["quarantine_name"], dir_fd=layout["control_fd"],
                                    follow_symlinks=False)
        except FileNotFoundError:
            pass
        except OSError:
            _fail("transaction_rollback_refused")
        if quarantine_info is not None and (not saved["target_present"]
                                            or not stat.S_ISDIR(quarantine_info.st_mode)
                                            or stat.S_ISLNK(quarantine_info.st_mode)
                                            or (quarantine_info.st_dev, quarantine_info.st_ino)
                                            != (saved["target_device"], saved["target_inode"])):
            _fail("transaction_rollback_refused")
        if saved["target_present"]:
            if bool(quarantine_info) == target_at_path:
                _fail("transaction_rollback_refused")
            target_store_fd = layout["namespace_fd"] if target_at_path else layout["control_fd"]
            target_name = os.fsdecode(root["_target_components"][0]) if target_at_path else saved["quarantine_name"]
            _m26_scan_target(layout, main, children,
                             _load_stagedcopy_module()._validate_overlapping_roots(
                                 _load_stagedcopy_module()._root_groups(roots), source_object)[1],
                             source_object, target_store_fd, target_name, layout["storage_device"],
                             saved["target_inode"])
        elif quarantine_info is not None or target_at_path:
            _fail("transaction_rollback_refused")

    stage = rollback_plan["stage"]
    stage_at_path = None
    stage_quarantined = None
    try:
        stage_at_path = _stat(M25_STAGING_PREFIX + transaction["transaction_id"],
                              dir_fd=layout["control_fd"], follow_symlinks=False)
    except FileNotFoundError:
        pass
    except OSError:
        _fail("transaction_unsafe_scratch")
    try:
        if stage["present"]:
            stage_quarantined = _stat(stage["quarantine_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
    except FileNotFoundError:
        pass
    except OSError:
        _fail("transaction_rollback_refused")
    if stage["present"]:
        for info in (stage_at_path, stage_quarantined):
            if info is not None and (not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode)
                                     or (info.st_dev, info.st_ino) != (stage["device"], stage["inode"])):
                _fail("transaction_rollback_refused")
        if bool(stage_at_path) == bool(stage_quarantined):
            _fail("transaction_rollback_refused")
    elif stage_at_path is not None or stage_quarantined is not None:
        _fail("transaction_rollback_refused")

    registry_target = rollback_plan["registry_target"]
    current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
    registry_info = None
    try:
        registry_info = _stat("rollback-registry-" + transaction["transaction_id"],
                              dir_fd=layout["control_fd"], follow_symlinks=False)
    except FileNotFoundError:
        pass
    except OSError:
        _fail("transaction_registry_mismatch")
    original_registry = None if transaction["original_registry"]["state"] == "absent" else snapshot
    if registry_target["present"]:
        target_current = current_registry is not None and hashlib.sha256(current_registry).hexdigest() == registry_target["sha256"]
        original_current = current_registry == original_registry
        if current_registry is not None and not target_current and not original_current:
            _fail("transaction_registry_mismatch")
        if target_current:
            try:
                current_info = _stat(".identity.json", dir_fd=layout["namespace_fd"], follow_symlinks=False)
            except OSError:
                _fail("transaction_registry_mismatch")
            if (not stat.S_ISREG(current_info.st_mode) or stat.S_ISLNK(current_info.st_mode)
                    or (current_info.st_dev, current_info.st_ino)
                    != (registry_target["device"], registry_target["inode"])):
                _fail("transaction_registry_mismatch")
        if registry_info is not None:
            if (not stat.S_ISREG(registry_info.st_mode) or stat.S_ISLNK(registry_info.st_mode)
                    or (registry_info.st_dev, registry_info.st_ino)
                    != (registry_target["device"], registry_target["inode"])):
                _fail("transaction_registry_mismatch")
            quarantined_bytes, _info = _read_file_at(layout["control_fd"], registry_target["quarantine_name"],
                                                     layout["storage_device"], MAX_REGISTRY_BYTES)
            if hashlib.sha256(quarantined_bytes).hexdigest() != registry_target["sha256"]:
                _fail("transaction_registry_mismatch")
        if target_current == bool(registry_info):
            _fail("transaction_registry_mismatch")
        if phase == "ROLLED_BACK" and (not original_current or target_current):
            _fail("transaction_registry_mismatch")
    else:
        if current_registry != original_registry or registry_info is not None:
            _fail("transaction_registry_mismatch")

    pending = _pending_state(layout["namespace_fd"], layout["storage_device"])
    if phase == "ROLLED_BACK" and pending:
        _fail("transaction_pending_refused")
    if phase == "ROLLBACK_RESTORING" and pending not in (True, False):
        _fail("transaction_pending_refused")
    if phase == "ROLLED_BACK":
        _validate_source_manifest(map_bytes, source_bytes, plan, layout["storage_path"], layout["namespace_path"])
        expected_namespace = {".identity.lock"}
        if original_registry is not None:
            expected_namespace.add(".identity.json")
        expected_namespace.update(
            _map_identity(owner["identity"]) for owner in _parse_ownership_map(map_bytes)["accounts"]
            if owner["layout"] == "v2")
        if set(_directory_names(layout["namespace_fd"])) != expected_namespace:
            _fail("transaction_unsafe_scratch")
        for saved in rollback_plan["roots"]:
            if saved["recovery_name"] is not None:
                try:
                    _stat(saved["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
                    _fail("transaction_recovery_refused")
                except FileNotFoundError:
                    pass
        if any(not present for present in parent_states.values()):
            _fail("transaction_recovery_refused")
        for parent in rollback_plan.get("parents", []):
            try:
                _stat(parent["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
                _fail("transaction_recovery_refused")
            except FileNotFoundError:
                pass
        return {"snapshot": snapshot, "source_bytes": source_bytes, "source_object": source_object,
                "roots": roots, "selected_groups": selected_groups,
                "pending": False, "plan": rollback_plan, "parent_states": parent_states}
    return {"snapshot": snapshot, "source_bytes": source_bytes, "source_object": source_object,
            "roots": roots, "selected_groups": selected_groups,
            "pending": pending, "plan": rollback_plan, "parent_states": parent_states}


def _m26_encode_rollback_plan(plan):
    try:
        data = json.dumps(plan, ensure_ascii=True, separators=(",", ":"), allow_nan=False).encode("ascii") + b"\n"
    except Exception:
        _fail("transaction_rollback_refused")
    if not data or len(data) > MAX_MANIFEST_BYTES:
        _fail("transaction_rollback_refused")
    return data


def _m26_preflight_rollback_destinations(layout, plan):
    names = [item["quarantine_name"] for item in plan["roots"] if item["target_present"]]
    if plan["stage"]["present"]:
        names.append(plan["stage"]["quarantine_name"])
    if plan["registry_target"]["present"]:
        names.append(plan["registry_target"]["quarantine_name"])
    if len(set(names)) != len(names):
        _fail("transaction_rollback_refused")
    for name in names:
        try:
            _stat(name, dir_fd=layout["control_fd"], follow_symlinks=False)
            _fail("transaction_rollback_refused")
        except FileNotFoundError:
            pass
        except TransactionError:
            raise
        except OSError:
            _fail("transaction_rollback_refused")


def _m26_restore_registry_target(layout, transaction, snapshot, rollback_plan):
    target = rollback_plan["registry_target"]
    original = None if transaction["original_registry"]["state"] == "absent" else snapshot
    if target["present"]:
        try:
            quarantine = _stat(target["quarantine_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
        except FileNotFoundError:
            quarantine = None
        except OSError:
            _fail("transaction_registry_mismatch")
        current = _read_registry(layout["namespace_fd"], layout["storage_device"])
        target_current = current is not None and hashlib.sha256(current).hexdigest() == target["sha256"]
        if quarantine is None:
            if not target_current:
                _fail("transaction_registry_mismatch")
            current_info = _stat(".identity.json", dir_fd=layout["namespace_fd"], follow_symlinks=False)
            if (current_info.st_dev, current_info.st_ino) != (target["device"], target["inode"]):
                _fail("transaction_registry_mismatch")
            _m26_acceptance_absent(layout)
            try:
                _rename_noreplace(".identity.json", target["quarantine_name"],
                                  src_dir_fd=layout["namespace_fd"], dst_dir_fd=layout["control_fd"])
                _fsync(layout["namespace_fd"])
                _fsync(layout["control_fd"])
            except OSError:
                _fail("transaction_durability_refused")
            moved, _info = _read_file_at(layout["control_fd"], target["quarantine_name"],
                                         layout["storage_device"], MAX_REGISTRY_BYTES)
            if (hashlib.sha256(moved).hexdigest() != target["sha256"]
                    or _info.st_ino != target["inode"] or _info.st_dev != target["device"]):
                _fail("transaction_object_replaced")
        else:
            moved, info = _read_file_at(layout["control_fd"], target["quarantine_name"],
                                        layout["storage_device"], MAX_REGISTRY_BYTES)
            if (not stat.S_ISREG(quarantine.st_mode) or stat.S_ISLNK(quarantine.st_mode)
                    or (quarantine.st_dev, quarantine.st_ino) != (target["device"], target["inode"])
                    or hashlib.sha256(moved).hexdigest() != target["sha256"]
                    or (info.st_dev, info.st_ino) != (target["device"], target["inode"])):
                _fail("transaction_registry_mismatch")
        current = _read_registry(layout["namespace_fd"], layout["storage_device"])
        if current == original:
            return
        if current is not None:
            _fail("transaction_registry_mismatch")
        if original is not None:
            _m26_acceptance_absent(layout)
            _publish_artifact(layout["namespace_fd"], ".identity.json", original, no_replace=True)
    elif _read_registry(layout["namespace_fd"], layout["storage_device"]) != original:
        _fail("transaction_registry_mismatch")


def _m26_restore_targets(layout, transaction, map_bytes, plan, state, rollback_plan):
    roots_by_id = {item["id"]: item for item in state["roots"]}
    groups_by_id = {main["id"]: (main, children) for main, children in state["selected_groups"]}
    source_object = state["source_object"]
    stagedcopy = _load_stagedcopy_module()
    all_groups = stagedcopy._root_groups(state["roots"])
    _entries, records_by_root = stagedcopy._validate_overlapping_roots(all_groups, source_object)
    for saved in rollback_plan["roots"]:
        if not saved["target_present"]:
            continue
        _m26_restore_state(layout, transaction, map_bytes, plan, state["public_key_pem"],
                           state["authority_fingerprint"], state["expected_environment"], rollback_plan)
        root = roots_by_id[saved["id"]]
        main, children = groups_by_id[saved["id"]]
        target_name = os.fsdecode(root["_target_components"][0])
        try:
            quarantine = _stat(saved["quarantine_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
        except FileNotFoundError:
            quarantine = None
        except OSError:
            _fail("transaction_rollback_refused")
        if quarantine is None:
            try:
                target = _stat(target_name, dir_fd=layout["namespace_fd"], follow_symlinks=False)
            except OSError:
                _fail("transaction_rollback_refused")
            if (not stat.S_ISDIR(target.st_mode) or stat.S_ISLNK(target.st_mode)
                    or (target.st_dev, target.st_ino) != (saved["target_device"], saved["target_inode"])):
                _fail("transaction_object_replaced")
            _m26_scan_target(layout, main, children, records_by_root, source_object,
                             layout["namespace_fd"], target_name, layout["storage_device"], saved["target_inode"])
            _m26_acceptance_absent(layout)
            try:
                _rename_noreplace(target_name, saved["quarantine_name"],
                                  src_dir_fd=layout["namespace_fd"], dst_dir_fd=layout["control_fd"])
                _fsync(layout["namespace_fd"])
                _fsync(layout["control_fd"])
            except OSError:
                _fail("transaction_durability_refused")
        else:
            if (not stat.S_ISDIR(quarantine.st_mode) or stat.S_ISLNK(quarantine.st_mode)
                    or (quarantine.st_dev, quarantine.st_ino) != (saved["target_device"], saved["target_inode"])):
                _fail("transaction_rollback_refused")
            _m26_scan_target(layout, main, children, records_by_root, source_object,
                             layout["control_fd"], saved["quarantine_name"],
                             layout["storage_device"], saved["target_inode"])


def _m26_restore_recovery_parents(layout, transaction, map_bytes, plan, state, rollback_plan):
    for parent in rollback_plan.get("parents", []):
        _m26_restore_state(layout, transaction, map_bytes, plan, state["public_key_pem"],
                           state["authority_fingerprint"], state["expected_environment"], rollback_plan)
        source_path = tuple(parent["source_path"])
        if _m26_validate_rollback_parents(layout, rollback_plan).get(source_path):
            continue
        source_name = os.fsdecode(bytes.fromhex(parent["source_path"][0]))
        _m26_acceptance_absent(layout)
        try:
            _rename_noreplace(parent["recovery_name"], source_name,
                              src_dir_fd=layout["control_fd"], dst_dir_fd=layout["storage_fd"])
            _fsync(layout["control_fd"])
            _fsync(layout["storage_fd"])
        except OSError:
            _fail("transaction_durability_refused")
        restored = _stat(source_name, dir_fd=layout["storage_fd"], follow_symlinks=False)
        if (not stat.S_ISDIR(restored.st_mode) or stat.S_ISLNK(restored.st_mode)
                or (restored.st_dev, restored.st_ino) != (parent["device"], parent["inode"])):
            _fail("transaction_object_replaced")
        try:
            _stat(parent["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
            _fail("transaction_recovery_refused")
        except FileNotFoundError:
            pass


def _m26_restore_recovery_roots(layout, transaction, map_bytes, plan, state, rollback_plan):
    roots_by_id = {item["id"]: item for item in state["roots"]}
    for saved in rollback_plan["roots"]:
        if saved["recovery_name"] is None:
            continue
        _m26_restore_state(layout, transaction, map_bytes, plan, state["public_key_pem"],
                           state["authority_fingerprint"], state["expected_environment"], rollback_plan)
        root = roots_by_id[saved["id"]]
        store_fd = layout["storage_fd"] if saved["source_store"] == "legacy" else layout["namespace_fd"]
        parent_fd = _open_parent_for_components(store_fd, root["_source_components"][:-1], layout["storage_device"])
        source_name = os.fsdecode(root["_source_components"][-1])
        try:
            try:
                recovery = _stat(saved["recovery_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
            except FileNotFoundError:
                recovery = None
            except OSError:
                _fail("transaction_recovery_refused")
            if recovery is not None:
                if (not stat.S_ISDIR(recovery.st_mode) or stat.S_ISLNK(recovery.st_mode)
                        or (recovery.st_dev, recovery.st_ino) != (saved["source_device"], saved["source_inode"])):
                    _fail("transaction_recovery_refused")
                try:
                    _stat(source_name, dir_fd=parent_fd, follow_symlinks=False)
                    _fail("transaction_target_collision")
                except FileNotFoundError:
                    pass
                _m26_acceptance_absent(layout)
                try:
                    _rename_noreplace(saved["recovery_name"], source_name,
                                      src_dir_fd=layout["control_fd"], dst_dir_fd=parent_fd)
                    _fsync(layout["control_fd"])
                    _fsync(parent_fd)
                except OSError:
                    _fail("transaction_durability_refused")
                restored = _stat(source_name, dir_fd=parent_fd, follow_symlinks=False)
                if (restored.st_dev, restored.st_ino) != (saved["source_device"], saved["source_inode"]):
                    _fail("transaction_object_replaced")
            else:
                try:
                    source = _stat(source_name, dir_fd=parent_fd, follow_symlinks=False)
                except OSError:
                    _fail("transaction_recovery_refused")
                if (not stat.S_ISDIR(source.st_mode) or stat.S_ISLNK(source.st_mode)
                        or (source.st_dev, source.st_ino) != (saved["source_device"], saved["source_inode"])):
                    _fail("transaction_recovery_refused")
        finally:
            os.close(parent_fd)


def _m26_restore_stage(layout, transaction, map_bytes, plan, state, rollback_plan):
    stage = rollback_plan["stage"]
    if not stage["present"]:
        return
    _m26_restore_state(layout, transaction, map_bytes, plan, state["public_key_pem"],
                       state["authority_fingerprint"], state["expected_environment"], rollback_plan)
    stage_name = M25_STAGING_PREFIX + transaction["transaction_id"]
    try:
        quarantine = _stat(stage["quarantine_name"], dir_fd=layout["control_fd"], follow_symlinks=False)
    except FileNotFoundError:
        quarantine = None
    except OSError:
        _fail("transaction_rollback_refused")
    if quarantine is None:
        try:
            current = _stat(stage_name, dir_fd=layout["control_fd"], follow_symlinks=False)
        except OSError:
            _fail("transaction_rollback_refused")
        if (not stat.S_ISDIR(current.st_mode) or stat.S_ISLNK(current.st_mode)
                or (current.st_dev, current.st_ino) != (stage["device"], stage["inode"])):
            _fail("transaction_object_replaced")
        _m26_acceptance_absent(layout)
        try:
            _rename_noreplace(stage_name, stage["quarantine_name"],
                              src_dir_fd=layout["control_fd"], dst_dir_fd=layout["control_fd"])
            _fsync(layout["control_fd"])
        except OSError:
            _fail("transaction_durability_refused")


def _m26_namespace_original(layout, transaction, map_bytes, plan, source_bytes):
    current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
    expected_registry = None if transaction["original_registry"]["state"] == "absent" else _read_snapshot(
        layout["control_fd"], transaction["evidence_refs"]["registry_snapshot"],
        transaction["original_registry"], layout["storage_device"])
    if current_registry != expected_registry:
        _fail("transaction_registry_mismatch")
    _validate_source_manifest(map_bytes, source_bytes, plan, layout["storage_path"], layout["namespace_path"])
    expected = {".identity.lock"}
    if expected_registry is not None:
        expected.add(".identity.json")
    expected.update(
        _map_identity(owner["identity"]) for owner in _parse_ownership_map(map_bytes)["accounts"]
        if owner["layout"] == "v2")
    if _pending_state(layout["namespace_fd"], layout["storage_device"]):
        expected.add(".pending")
    if set(_directory_names(layout["namespace_fd"])) != expected:
        _fail("transaction_unsafe_scratch")


def rollback_synthetic(storage_path, transaction_id, map_bytes, plan, public_key_pem,
                       expected_authority_fingerprint, current_release, app_salt,
                       private_data_name, encrypt_cipher, config_bytes,
                       expected_storage_instance=None, expected_generation=None, release_root=None):
    """Restore only a proof-bound, pre-acceptance synthetic transaction.

    All paths, receipts, authority, release code, and app-context checks finish
    before publishing a rollback plan, journal phase, or storage mutation.
    """
    _read_map_bytes(map_bytes)
    implementation = installed_implementation_hashes(release_root)
    context_hmac = compatibility_context_hmac(app_salt, private_data_name, encrypt_cipher, config_bytes)
    expected_environment = {
        "release": current_release,
        "implementation": implementation,
        "app_context_hmac_sha256": context_hmac,
    }
    layout = _storage_layout(storage_path, create_control=False)
    try:
        with _offline_locks(layout, exclusive=True):
            transaction, old_bytes = _read_transaction(
                layout["control_fd"], layout["storage_device"], transaction_id)
            _assert_expected(transaction, storage_path, map_bytes, transaction_id,
                             expected_storage_instance, expected_generation)
            if transaction["phase"] == "ROLLED_BACK":
                rollback_plan = _read_rollback_plan(layout["control_fd"], layout["storage_device"], transaction)
                state = _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                                           expected_authority_fingerprint, expected_environment, rollback_plan)
                return {"status": "ok", "code": "transaction_rollback_already_complete"}
            if transaction["phase"] == "ROLLBACK_RESTORING":
                rollback_plan = _read_rollback_plan(layout["control_fd"], layout["storage_device"], transaction)
                state = _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                                           expected_authority_fingerprint, expected_environment, rollback_plan)
            else:
                state = _m26_preflight_state(layout, transaction, map_bytes, plan, public_key_pem,
                                             expected_authority_fingerprint, expected_environment)
                rollback_plan = _read_rollback_plan(
                    layout["control_fd"], layout["storage_device"], transaction, optional=True)
                computed_plan = _m26_build_rollback_plan(layout, transaction, state)
                if rollback_plan is None:
                    rollback_plan = computed_plan
                    _m26_preflight_rollback_destinations(layout, rollback_plan)
                    plan_bytes = _m26_encode_rollback_plan(rollback_plan)
                    _publish_artifact(layout["control_fd"], "rollback-plan-" + transaction_id + ".json",
                                      plan_bytes, no_replace=True)
                else:
                    plan_bytes = _m26_encode_rollback_plan(rollback_plan)
                    if rollback_plan != computed_plan:
                        _fail("transaction_rollback_refused")
                    _m26_preflight_rollback_destinations(layout, rollback_plan)
                plan_reference = hashlib.sha256(plan_bytes).hexdigest()[:32]
                next_refs = dict(transaction["evidence_refs"])
                next_refs["rollback_plan"] = plan_reference
                transaction, old_bytes = _replace_phase(
                    layout, transaction, old_bytes,
                    {"evidence_refs": next_refs, "phase": "ROLLBACK_RESTORING"})
                state = _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                                           expected_authority_fingerprint, expected_environment, rollback_plan)
            state.update({"public_key_pem": public_key_pem,
                          "authority_fingerprint": expected_authority_fingerprint,
                          "expected_environment": expected_environment})
            if not state["pending"]:
                _m26_acceptance_absent(layout)
                _m25_restore_pending(layout)
                state = _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                                           expected_authority_fingerprint, expected_environment, rollback_plan)
                state.update({"public_key_pem": public_key_pem,
                              "authority_fingerprint": expected_authority_fingerprint,
                              "expected_environment": expected_environment})
            _m26_restore_targets(layout, transaction, map_bytes, plan, state, rollback_plan)
            _m26_restore_registry_target(layout, transaction, state["snapshot"], rollback_plan)
            state = _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                                       expected_authority_fingerprint, expected_environment, rollback_plan)
            state.update({"public_key_pem": public_key_pem,
                          "authority_fingerprint": expected_authority_fingerprint,
                          "expected_environment": expected_environment})
            _m26_restore_recovery_parents(layout, transaction, map_bytes, plan, state, rollback_plan)
            state = _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                                       expected_authority_fingerprint, expected_environment, rollback_plan)
            state.update({"public_key_pem": public_key_pem,
                          "authority_fingerprint": expected_authority_fingerprint,
                          "expected_environment": expected_environment})
            _m26_restore_recovery_roots(layout, transaction, map_bytes, plan, state, rollback_plan)
            state = _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                                       expected_authority_fingerprint, expected_environment, rollback_plan)
            state.update({"public_key_pem": public_key_pem,
                          "authority_fingerprint": expected_authority_fingerprint,
                          "expected_environment": expected_environment})
            _m26_restore_stage(layout, transaction, map_bytes, plan, state, rollback_plan)
            _m26_acceptance_absent(layout)
            _m26_namespace_original(layout, transaction, map_bytes, plan, state["source_bytes"])
            try:
                _fsync(layout["storage_fd"])
                _fsync(layout["namespace_fd"])
                _fsync(layout["control_fd"])
            except OSError:
                _fail("transaction_durability_refused")
            _m25_remove_pending_after_publication(layout)
            _m26_namespace_original(layout, transaction, map_bytes, plan, state["source_bytes"])
            transaction, _new_bytes = _replace_phase(layout, transaction, old_bytes, {"phase": "ROLLED_BACK"})
            _expected_control_names(layout["control_fd"], transaction)
            _m26_restore_state(layout, transaction, map_bytes, plan, public_key_pem,
                               expected_authority_fingerprint, expected_environment, rollback_plan)
            return {"status": "ok", "code": "transaction_rollback_complete_synthetic"}
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_rollback_refused")
    finally:
        _close_layout(layout)


def _inspect_m25_future(layout, transaction, map_bytes, plan, pending, record):
    phase = transaction["phase"]
    refs = transaction["evidence_refs"]
    if (refs["acceptance_record"] is not None
            or refs["registry_snapshot"] is None or refs["source_manifest"] is None):
        _fail("transaction_invalid")
    if transaction["version"] == VERSION and refs["compatibility_proof"] is None:
        _fail("transaction_compatibility_missing")
    if phase != "REGISTRY_PUBLISHED" and not pending:
        _fail("transaction_ambiguous_state")
    if phase == "REGISTRY_PUBLISHED" and pending not in (True, False):
        _fail("transaction_ambiguous_state")
    if phase in ("STAGING", "TARGET_VERIFIED"):
        if refs["rollback_record"] is not None or refs["target_manifest"] is not None:
            _fail("transaction_invalid")
    elif phase == "RECOVERY_RENAMING":
        if refs["rollback_record"] is None or refs["target_manifest"] is not None or record is None:
            _fail("transaction_invalid")
    elif phase in ("NATIVE_PATHS_PUBLISHED", "REGISTRY_PUBLISHED"):
        if refs["rollback_record"] is None or refs["target_manifest"] is None or record is None:
            _fail("transaction_invalid")

    snapshot, source_bytes, source_object, roots = _m25_static_source_evidence(
        layout, transaction, map_bytes, plan)
    map_object = _parse_ownership_map(map_bytes)
    stagedcopy = _load_stagedcopy_module()
    _groups, selected_groups = _m25_copy_groups(stagedcopy, roots)
    _m25_stage_state(layout, transaction, roots, selected_groups, source_object, phase)

    if phase in ("STAGING", "TARGET_VERIFIED"):
        _verify_evidence(layout, transaction, layout["storage_path"], map_bytes, plan)
        if phase == "TARGET_VERIFIED":
            if selected_groups and M25_STAGING_PREFIX + transaction["transaction_id"] not in _directory_names(layout["control_fd"]):
                _fail("transaction_missing_control")
        return {"status": "ok", "code": "transaction_future_phase_read_only"}

    if refs["rollback_record"] is None or record is None:
        _fail("transaction_recovery_refused")
    _m25_recovery_state(layout, transaction, record, roots, selected_groups, phase)

    if phase == "RECOVERY_RENAMING":
        _m25_original_registry_still_present(layout, transaction, snapshot)
    if phase == "RECOVERY_RENAMING":
        return {"status": "ok", "code": "transaction_future_phase_read_only"}

    _m25_verify_final_trees(layout, map_bytes, source_bytes, plan, stagedcopy, roots, selected_groups)
    _m25_target_manifest_matches(layout, transaction, plan)
    expected_registry, expected_bytes = _m25_build_registry(layout, transaction, map_object, roots)
    current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
    if phase == "NATIVE_PATHS_PUBLISHED":
        if (current_registry != expected_bytes
                and current_registry != (None if transaction["original_registry"]["state"] == "absent" else snapshot)):
            _fail("transaction_registry_mismatch")
        _m25_namespace_state(layout, map_object, current_registry is not None, True)
        return {"status": "ok", "code": "transaction_future_phase_read_only"}

    if current_registry != expected_bytes or _m25_snapshot_digest(expected_registry) != expected_registry["m9"]["acceptance_snapshot"]["digest"]:
        _fail("transaction_registry_mismatch")
    _m25_namespace_state(layout, map_object, True, pending)
    return {"status": "ok", "code": "transaction_future_phase_read_only"}


def _read_map_bytes(map_bytes):
    _parse_ownership_map(map_bytes)
    return hashlib.sha256(map_bytes).hexdigest()


def _parse_ownership_map(map_bytes):
    if not isinstance(map_bytes, bytes) or not map_bytes or len(map_bytes) > MAX_MAP_BYTES or map_bytes.startswith(b"\xef\xbb\xbf"):
        _fail("transaction_map_refused")
    _check_json_depth(map_bytes, 16)
    try:
        value = json.loads(map_bytes.decode("utf-8"), object_pairs_hook=_unique_object,
                           parse_constant=lambda _value: _fail("transaction_map_refused"))
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_map_refused")
    _validate_ownership_map(value)
    return value


def _map_text_bytes(value):
    try:
        return value.encode("utf-8")
    except (AttributeError, UnicodeError):
        _fail("transaction_map_refused")


def _map_identity(main, child=""):
    for value in (main, child):
        encoded = _map_text_bytes(value)
        if value and (len(encoded) > 1024 or b"@" not in encoded or encoded.startswith(b"@")
                      or encoded.endswith(b"@") or any(byte < 0x20 or byte == 0x7f for byte in encoded)):
            _fail("transaction_map_refused")
    main_bytes = _map_text_bytes(main)
    child_bytes = _map_text_bytes(child)
    if not main_bytes:
        _fail("transaction_map_refused")
    return hashlib.sha256(
        b"petuja.email/account-storage/v2\0" + struct.pack(">I", len(main_bytes)) + main_bytes
        + struct.pack(">I", len(child_bytes)) + child_bytes
    ).hexdigest()


def _validate_map_source(layout, source, main, child):
    source_bytes = _map_text_bytes(source)
    if layout == "v2":
        if source != _map_identity(main, child) or not _hex(source, 64):
            _fail("transaction_map_refused")
        return
    expected_parts = 1 if child else 2
    parts = source.split("/")
    if len(source_bytes) > 1024 or len(parts) != expected_parts:
        _fail("transaction_map_refused")
    for part in parts:
        encoded = _map_text_bytes(part)
        if (not encoded or part in (".", "..") or len(encoded) > 255 or "\\" in part
                or any(ord(char) < 0x20 or ord(char) == 0x7f for char in part)):
            _fail("transaction_map_refused")
    if child:
        if parts[0].startswith(".") or source in MAP_RESERVED_CHILD_NAMES:
            _fail("transaction_map_refused")
    elif (parts[0].startswith(".") or parts[1].startswith(".")
          or parts[1] in ("sign_me", ".accounts-v2", ".pending", ".identity.json", ".identity.lock")):
        _fail("transaction_map_refused")


def _validate_ownership_map(value):
    if (not isinstance(value, dict) or set(value) != {"format", "version", "authoritative_ownership", "accounts"}
            or value["format"] != "petuja.email/account-storage-map" or type(value["version"]) is not int
            or value["version"] != 1 or value["authoritative_ownership"] is not True
            or not isinstance(value["accounts"], list) or len(value["accounts"]) > MAX_MAP_ENTRIES):
        _fail("transaction_map_refused")
    seen_main_ids = set()
    seen_legacy_paths = set()
    entry_count = 0
    for owner in value["accounts"]:
        if (not isinstance(owner, dict) or set(owner) != {"identity", "layout", "source", "children"}
                or not isinstance(owner["identity"], str) or owner["layout"] not in ("legacy", "v2")
                or not isinstance(owner["source"], str) or not isinstance(owner["children"], list)):
            _fail("transaction_map_refused")
        owner_id = _map_identity(owner["identity"])
        if owner_id in seen_main_ids:
            _fail("transaction_map_refused")
        seen_main_ids.add(owner_id)
        _validate_map_source(owner["layout"], owner["source"], owner["identity"], "")
        child_ids = set()
        child_names = set()
        if owner["layout"] == "legacy":
            if owner["source"] in seen_legacy_paths:
                _fail("transaction_map_refused")
            seen_legacy_paths.add(owner["source"])
        for child in owner["children"]:
            if (not isinstance(child, dict) or set(child) != {"identity", "layout", "source"}
                    or not isinstance(child["identity"], str) or not child["identity"]
                    or child["layout"] not in ("legacy", "v2") or not isinstance(child["source"], str)):
                _fail("transaction_map_refused")
            child_id = _map_identity(owner["identity"], child["identity"])
            if child_id in child_ids:
                _fail("transaction_map_refused")
            child_ids.add(child_id)
            _validate_map_source(child["layout"], child["source"], owner["identity"], child["identity"])
            if child["layout"] == "legacy":
                if child["source"] in child_names:
                    _fail("transaction_map_refused")
                child_names.add(child["source"])
                if owner["layout"] == "legacy":
                    legacy_child_path = owner["source"] + "/" + child["source"]
                    if legacy_child_path in seen_legacy_paths:
                        _fail("transaction_map_refused")
                    seen_legacy_paths.add(legacy_child_path)
            entry_count += 1
            if entry_count > MAX_MAP_ENTRIES:
                _fail("transaction_map_refused")
        entry_count += 1
        if entry_count > MAX_MAP_ENTRIES:
            _fail("transaction_map_refused")


def _map_plan_roots(value):
    pending = []
    for owner in value["accounts"]:
        owner_id = _map_identity(owner["identity"])
        if owner["layout"] == "legacy":
            owner_source = [_map_text_bytes(part) for part in owner["source"].split("/")]
            source_store = "legacy"
        else:
            owner_source = [owner_id.encode("ascii")]
            source_store = "native"
        owner_key = "owner:" + owner_id
        pending.append({"key": owner_key, "parent_key": None, "kind": "main", "source_store": source_store,
                        "source_path": owner_source, "target_store": "native", "target_path": [owner_id.encode("ascii")]})
        for child in owner["children"]:
            child_id = _map_identity(owner["identity"], child["identity"])
            child_source = list(owner_source)
            if child["layout"] == "legacy":
                child_source.append(_map_text_bytes(child["source"]))
            else:
                child_source.extend((b".accounts-v2", child_id.encode("ascii")))
            pending.append({"key": "child:" + owner_id + ":" + child_id, "parent_key": owner_key,
                            "kind": "child", "source_store": source_store, "source_path": child_source,
                            "target_store": "native",
                            "target_path": [owner_id.encode("ascii"), b".accounts-v2", child_id.encode("ascii")]})

    def sort_key(root):
        source = root["source_store"].encode("ascii") + b"\0"
        source += b"".join(struct.pack(">I", len(part)) + part for part in root["source_path"])
        target = b"\0" + root["target_store"].encode("ascii") + b"\0"
        target += b"".join(struct.pack(">I", len(part)) + part for part in root["target_path"])
        return source + target

    pending.sort(key=sort_key)
    root_ids = {root["key"]: "r%08d" % (index + 1) for index, root in enumerate(pending)}
    roots = []
    for root in pending:
        roots.append({
            "id": root_ids[root["key"]],
            "kind": root["kind"],
            "parent": None if root["parent_key"] is None else root_ids[root["parent_key"]],
            "source_store": root["source_store"],
            "source_path": [part.hex() for part in root["source_path"]],
            "target_store": root["target_store"],
            "target_path": [part.hex() for part in root["target_path"]],
        })
    return roots


def _validate_map_plan(map_bytes, plan):
    try:
        if plan["roots"] != _map_plan_roots(_parse_ownership_map(map_bytes)):
            _fail("transaction_manifest_mismatch")
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_manifest_mismatch")


def _make_transaction(storage_path, map_bytes, registry_bytes):
    map_digest = _read_map_bytes(map_bytes)
    if registry_bytes is not None and (not isinstance(registry_bytes, bytes) or len(registry_bytes) > MAX_REGISTRY_BYTES):
        _fail("transaction_registry_refused")
    transaction_id, storage_instance, generation = _unique_tokens(3)
    transaction = {
        "format": FORMAT,
        "version": VERSION,
        "transaction_id": transaction_id,
        "storage_binding": _binding(storage_path),
        "storage_instance": storage_instance,
        "generation": generation,
        "map_sha256": map_digest,
        "original_registry": _registry_binding(registry_bytes),
        "evidence_refs": {key: None for key in REFERENCE_KEYS},
        "phase": "PREFLIGHTED",
    }
    _validate_transaction(transaction)
    return transaction


def create_preflighted(storage_path, map_bytes):
    """Create a synthetic PREFLIGHTED journal; no account data is changed.

    This import-only test seam has no live application/CLI caller. A future
    coordinator must supply externally verifiable service admission first.
    """
    _read_map_bytes(map_bytes)
    layout = _storage_layout(storage_path, create_control=True)
    try:
        with _offline_locks(layout, exclusive=True):
            _validate_control_names(layout["control_fd"], allow_empty=True)
            if _pending_state(layout["namespace_fd"], layout["storage_device"]):
                _fail("transaction_pending_refused")
            registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
            transaction = _make_transaction(storage_path, map_bytes, registry)
            name = _journal_name(transaction["transaction_id"])
            _publish_artifact(layout["control_fd"], name, _transaction_bytes(transaction))
            _validate_control_names(layout["control_fd"], transaction["transaction_id"], transaction["evidence_refs"])
            return {"transaction_id": transaction["transaction_id"], "storage_instance": transaction["storage_instance"],
                    "generation": transaction["generation"]}
    except TransactionError:
        raise
    finally:
        _close_layout(layout)


def _replace_phase(layout, transaction, old_bytes, updates):
    changed = dict(transaction)
    changed["evidence_refs"] = dict(transaction["evidence_refs"])
    changed.update(updates)
    new_bytes = _transaction_bytes(changed)
    _publish_artifact(layout["control_fd"], _journal_name(transaction["transaction_id"]), new_bytes,
                      replace_existing=True, expected_old=old_bytes)
    reread, actual_bytes = _read_transaction(layout["control_fd"], layout["storage_device"], transaction["transaction_id"])
    if actual_bytes != new_bytes or reread != changed:
        _fail("transaction_object_replaced")
    return reread, actual_bytes


def advance_to_quiesced_synthetic(storage_path, transaction_id, map_bytes, source_manifest_bytes, plan,
                                  expected_storage_instance=None, expected_generation=None):
    """Advance only a synthetic rehearsal transaction through QUIESCED.

    Local lock acquisition is not service quiescence. This function is private
    to isolated tests until an external admission integration exists.
    """
    _read_map_bytes(map_bytes)
    layout = _storage_layout(storage_path, create_control=False)
    try:
        with _offline_locks(layout, exclusive=True):
            transaction, old_bytes = _read_transaction(layout["control_fd"], layout["storage_device"], transaction_id)
            _assert_expected(transaction, storage_path, map_bytes, transaction_id,
                             expected_storage_instance, expected_generation)
            _expected_control_names(layout["control_fd"], transaction)
            if (transaction["version"] != VERSION or transaction["phase"] != "PREFLIGHTED"
                    or not transition_allowed(transaction["phase"], "QUIESCED")):
                _fail("transaction_transition_refused")
            if _pending_state(layout["namespace_fd"], layout["storage_device"]):
                _fail("transaction_pending_refused")
            current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
            if _registry_binding(current_registry) != transaction["original_registry"]:
                _fail("transaction_registry_mismatch")
            _validate_source_manifest(map_bytes, source_manifest_bytes, plan, storage_path,
                                      layout["namespace_path"])
            registry_reference, source_reference = _unique_tokens(
                2, (transaction["transaction_id"], transaction["storage_instance"], transaction["generation"]))
            snapshot_bytes = ABSENT_SNAPSHOT if current_registry is None else current_registry
            _publish_artifact(layout["control_fd"], "snapshot-" + registry_reference + ".bin", snapshot_bytes)
            _publish_artifact(layout["control_fd"], "source-" + source_reference + ".json", source_manifest_bytes)
            refs = dict(transaction["evidence_refs"])
            refs["registry_snapshot"] = registry_reference
            refs["source_manifest"] = source_reference
            transaction, old_bytes = _replace_phase(layout, transaction, old_bytes,
                                                    {"evidence_refs": refs, "phase": "QUIESCED"})
            _expected_control_names(layout["control_fd"], transaction)
            _verify_evidence(layout, transaction, storage_path, map_bytes, plan)
            return {"status": "ok", "code": "transaction_quiesced_synthetic"}
    except TransactionError:
        raise
    finally:
        _close_layout(layout)


def advance_to_pending_synthetic(storage_path, transaction_id, map_bytes, plan,
                                 expected_storage_instance=None, expected_generation=None,
                                 compatibility_public_key_pem=None, expected_authority_fingerprint=None):
    """Durably create the synthetic .pending barrier and commit PENDING.

    The marker is never removed here, including after any post-create error.
    """
    _read_map_bytes(map_bytes)
    layout = _storage_layout(storage_path, create_control=False)
    try:
        with _offline_locks(layout, exclusive=True):
            transaction, old_bytes = _read_transaction(layout["control_fd"], layout["storage_device"], transaction_id)
            _assert_expected(transaction, storage_path, map_bytes, transaction_id,
                             expected_storage_instance, expected_generation)
            _expected_control_names(layout["control_fd"], transaction)
            if (transaction["version"] != VERSION or transaction["phase"] != "QUIESCED"
                    or not transition_allowed(transaction["phase"], "PENDING")):
                _fail("transaction_transition_refused")
            if _pending_state(layout["namespace_fd"], layout["storage_device"]):
                _fail("transaction_pending_refused")
            _verify_evidence(layout, transaction, storage_path, map_bytes, plan)
            _read_compatibility_attestation(layout, transaction, map_bytes, plan,
                                            compatibility_public_key_pem, expected_authority_fingerprint)
            _create_pending(layout["namespace_fd"], layout["storage_device"])
            transaction, _new_bytes = _replace_phase(layout, transaction, old_bytes, {"phase": "PENDING"})
            _expected_control_names(layout["control_fd"], transaction)
            if not _pending_state(layout["namespace_fd"], layout["storage_device"]):
                _fail("transaction_pending_refused")
            _verify_evidence(layout, transaction, storage_path, map_bytes, plan)
            return {"status": "ok", "code": "transaction_pending_synthetic"}
    except TransactionError:
        # Do not roll back .pending or rewrite the journal after an ambiguous
        # post-create failure. Admission must remain closed for operator review.
        raise
    finally:
        _close_layout(layout)


def finalize_migration_synthetic(storage_path, transaction_id, map_bytes, plan,
                                 expected_storage_instance=None, expected_generation=None,
                                 compatibility_public_key_pem=None, expected_authority_fingerprint=None):
    """Run M2.5 only against an isolated synthetic rehearsal tree.

    This import-only test seam requires the existing synthetic PENDING state.
    M2.4 does not attest service quiescence, so this operation has no CLI,
    runtime, deployment, or application caller and must never be used on live
    account storage.
    """
    _read_map_bytes(map_bytes)
    layout = _storage_layout(storage_path, create_control=False)
    stage_fd = None
    try:
        with _offline_locks(layout, exclusive=True):
            transaction, old_bytes = _read_transaction(
                layout["control_fd"], layout["storage_device"], transaction_id)
            _assert_expected(transaction, storage_path, map_bytes, transaction_id,
                             expected_storage_instance, expected_generation)
            if transaction["version"] != VERSION or transaction["phase"] != "PENDING":
                _fail("transaction_transition_refused")
            refs = transaction["evidence_refs"]
            if any(refs[key] is not None for key in ("target_manifest", "rollback_record", "acceptance_record")):
                _fail("transaction_invalid")
            if not _pending_state(layout["namespace_fd"], layout["storage_device"]):
                _fail("transaction_pending_refused")
            _expected_control_names(layout["control_fd"], transaction)
            _snapshot_bytes, source_manifest_bytes = _verify_evidence(
                layout, transaction, storage_path, map_bytes, plan)
            current_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
            map_object = _parse_ownership_map(map_bytes)
            _m25_assert_supported_runtime_bindings(map_object)
            _store_paths, roots = _manifest.validate_plan(plan)
            _validate_map_plan(map_bytes, plan)
            _validate_m25_source_registry(layout, map_object, current_registry, roots)
            stagedcopy = _load_stagedcopy_module()
            _groups, selected_groups = _m25_copy_groups(stagedcopy, roots)

            transaction, old_bytes = _replace_phase(layout, transaction, old_bytes, {"phase": "STAGING"})
            stage_name = M25_STAGING_PREFIX + transaction_id
            stage_fd, _stage_info = _safe_directory_at(
                layout["control_fd"], stage_name, layout["storage_device"], create=True)
            if _directory_names(stage_fd):
                _fail("transaction_unsafe_scratch")
            staging_plan = dict(plan)
            staging_plan["operation"] = "create"
            staging_plan["side"] = "source"
            try:
                copied = stagedcopy.copy_and_verify(
                    source_manifest_bytes, staging_plan, _m25_stage_path(layout, transaction_id))
            except Exception:
                _fail("transaction_manifest_mismatch")
            if not isinstance(copied, dict) or copied.get("code") != "staged_copy_verified":
                _fail("transaction_manifest_mismatch")
            expected_stage_names = sorted(
                os.fsdecode(main["_target_components"][0]) for main, _children in selected_groups)
            if _directory_names(stage_fd) != expected_stage_names:
                _fail("transaction_unsafe_scratch")
            transaction, old_bytes = _replace_phase(
                layout, transaction, old_bytes, {"phase": "TARGET_VERIFIED"})
            _expected_control_names(layout["control_fd"], transaction)

            forbidden_tokens = [transaction_id, transaction["storage_instance"], transaction["generation"]]
            forbidden_tokens.extend(item for item in refs.values() if item is not None)
            recovery_record, recovery_bytes = _m25_recovery_record(
                layout, transaction, roots, selected_groups, forbidden_tokens)
            recovery_reference = _unique_tokens(
                1, forbidden_tokens + [entry["recovery_name"][len(M25_RECOVERY_PREFIX):]
                                       for entry in recovery_record["roots"]])[0]
            _publish_artifact(layout["control_fd"], "rollback-" + recovery_reference + ".json",
                              recovery_bytes, no_replace=True)
            next_refs = dict(transaction["evidence_refs"])
            next_refs["rollback_record"] = recovery_reference
            transaction, old_bytes = _replace_phase(
                layout, transaction, old_bytes,
                {"evidence_refs": next_refs, "phase": "RECOVERY_RENAMING"})
            _m25_check_recovery_record_matches(recovery_record, roots, selected_groups)
            _expected_control_names(layout["control_fd"], transaction)

            _m25_move_roots(layout, recovery_record, roots, stagedcopy, selected_groups, stage_fd)
            _m25_move_legacy_parents(layout, recovery_record)
            if _directory_names(stage_fd):
                _fail("transaction_unsafe_scratch")
            _m25_verify_final_trees(layout, map_bytes, source_manifest_bytes, plan,
                                    stagedcopy, roots, selected_groups)
            _m25_namespace_state(layout, map_object, current_registry is not None, True)

            target_reference = _unique_tokens(1, forbidden_tokens + [recovery_reference])[0]
            target_artifact = "target-" + target_reference + ".json"
            target_path = os.path.join(_m25_control_path(layout), target_artifact)
            target_manifest_bytes = _m25_target_manifest(layout, plan, target_path)
            _publish_artifact(layout["control_fd"], target_artifact,
                              target_manifest_bytes, no_replace=True)
            next_refs = dict(transaction["evidence_refs"])
            next_refs["target_manifest"] = target_reference
            transaction, old_bytes = _replace_phase(
                layout, transaction, old_bytes,
                {"evidence_refs": next_refs, "phase": "NATIVE_PATHS_PUBLISHED"})
            _expected_control_names(layout["control_fd"], transaction)

            registry_object, registry_bytes = _m25_build_registry(layout, transaction, map_object, roots)
            if current_registry is None:
                _publish_artifact(layout["namespace_fd"], ".identity.json", registry_bytes,
                                  no_replace=True)
            else:
                _publish_artifact(layout["namespace_fd"], ".identity.json", registry_bytes,
                                  replace_existing=True, expected_old=current_registry)
            reread_registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
            if (reread_registry != registry_bytes
                    or _m25_snapshot_digest(registry_object)
                    != registry_object["m9"]["acceptance_snapshot"]["digest"]):
                _fail("transaction_registry_mismatch")
            _m25_namespace_state(layout, map_object, True, True)
            transaction, old_bytes = _replace_phase(
                layout, transaction, old_bytes, {"phase": "REGISTRY_PUBLISHED"})
            _expected_control_names(layout["control_fd"], transaction)

            if _directory_names(stage_fd):
                _fail("transaction_unsafe_scratch")
            try:
                _rmdir(stage_name, dir_fd=layout["control_fd"])
            except OSError:
                _fail("transaction_durability_refused")
            try:
                _fsync(layout["control_fd"])
            except OSError:
                _fail("transaction_durability_refused")
            _m25_remove_pending_after_publication(layout)
            _m25_namespace_state(layout, map_object, True, False)
            return {"status": "ok", "code": "transaction_registry_published_synthetic"}
    except TransactionError:
        raise
    except Exception:
        _fail("transaction_refused")
    finally:
        if stage_fd is not None:
            try:
                os.close(stage_fd)
            except OSError:
                _fail("transaction_descriptor_refused")
        _close_layout(layout)


def inspect_resume(storage_path, transaction_id, map_bytes, plan,
                   expected_storage_instance=None, expected_generation=None,
                   compatibility_public_key_pem=None, expected_authority_fingerprint=None,
                   expected_compatibility_environment=None):
    """Strictly read-only, idempotent synthetic resume-state inspection."""
    _read_map_bytes(map_bytes)
    layout = _storage_layout(storage_path, create_control=False)
    try:
        with _offline_locks(layout, exclusive=False):
            transaction, _data = _read_transaction(layout["control_fd"], layout["storage_device"], transaction_id)
            _assert_expected(transaction, storage_path, map_bytes, transaction_id,
                             expected_storage_instance, expected_generation)
            recovery_record = _expected_control_names(layout["control_fd"], transaction)
            pending = _pending_state(layout["namespace_fd"], layout["storage_device"])
            phase = transaction["phase"]
            if phase in M25_PHASES:
                if transaction["version"] == VERSION:
                    _read_compatibility_attestation(
                        layout, transaction, map_bytes, plan, compatibility_public_key_pem,
                        expected_authority_fingerprint, expected_compatibility_environment)
                return _inspect_m25_future(layout, transaction, map_bytes, plan, pending, recovery_record)
            if phase in MUST_NOT_HAVE_PENDING and pending:
                _fail("transaction_ambiguous_state")
            if phase in MUST_HAVE_PENDING and not pending:
                _fail("transaction_ambiguous_state")
            if phase == "CONTROL_RETIRED" and pending not in (True, False):
                _fail("transaction_ambiguous_state")
            if phase == "PREFLIGHTED":
                if transaction["evidence_refs"] != {key: None for key in REFERENCE_KEYS}:
                    _fail("transaction_invalid")
                registry = _read_registry(layout["namespace_fd"], layout["storage_device"])
                if _registry_binding(registry) != transaction["original_registry"]:
                    _fail("transaction_registry_mismatch")
            else:
                _verify_evidence(layout, transaction, storage_path, map_bytes, plan)
            if phase not in ("PREFLIGHTED", "QUIESCED"):
                _read_compatibility_attestation(layout, transaction, map_bytes, plan,
                                                compatibility_public_key_pem, expected_authority_fingerprint)
            if phase in ("CONTROL_RETIRED", "PRETRAFFIC_READY", "TRAFFIC_ACCEPTED"):
                return {"status": "ok", "code": "transaction_future_phase_read_only"}
            return {"status": "ok", "code": "transaction_resume_state_valid"}
    except TransactionError:
        raise
    finally:
        _close_layout(layout)
