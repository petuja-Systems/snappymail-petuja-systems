#!/usr/bin/env python3
"""Write the release TAR with canonical modes, timestamps and gzip metadata."""

import gzip
import os
from pathlib import Path, PurePosixPath
import stat
import tarfile
import zipfile


source = Path(os.environ["PETUJA_RELEASE_TAR"])
zip_source = Path(os.environ["PETUJA_RELEASE_ZIP"])
docker = os.environ["PETUJA_RELEASE_DOCKER"]
epoch = int(os.environ["PETUJA_RELEASE_EPOCH"])
if (source.suffix != ".tar" or source.is_symlink() or not source.is_file()
        or zip_source.suffix != ".zip" or zip_source.is_symlink() or not zip_source.is_file()
        or docker not in {"0", "1"} or not 315532800 <= epoch <= 4354819198):
    raise SystemExit("Invalid release archives, variant or source timestamp")
destination = Path(str(source) + ".gz")


def safe_name(raw):
    name = raw.rstrip("/")
    path = PurePosixPath(name)
    if (not name or path.is_absolute() or ".." in path.parts or "\\" in name
            or str(path) != name):
        raise ValueError("Unsupported release archive member")
    return name


def require_parents(entries):
    for name in entries:
        parent = PurePosixPath(name).parent
        while str(parent) != ".":
            if entries.get(str(parent)) != "directory":
                raise ValueError("Missing explicit release archive parent: " + str(parent))
            parent = parent.parent


# ZIP metadata is already canonicalized by the release builder, including the
# intentionally executable files. Use it as the single file-mode authority.
zip_entries = {}
file_modes = {}
with zipfile.ZipFile(zip_source) as archive:
    for item in archive.infolist():
        name = safe_name(item.filename)
        mode = (item.external_attr >> 16) & 0xffff
        if name in zip_entries or item.create_system != 3:
            raise ValueError("Duplicate or non-Unix release ZIP member: " + name)
        if item.is_dir():
            if not stat.S_ISDIR(mode) or stat.S_IMODE(mode) != 0o755:
                raise ValueError("Unsafe release ZIP directory mode: " + name)
            zip_entries[name] = "directory"
        else:
            permissions = stat.S_IMODE(mode)
            if not stat.S_ISREG(mode) or permissions not in {0o644, 0o755}:
                raise ValueError("Unsafe release ZIP file mode: " + name)
            zip_entries[name] = "file"
            tar_name = name[len("snappymail/"):] if docker == "1" and name.startswith("snappymail/") else name
            if tar_name in file_modes:
                raise ValueError("Ambiguous release archive file: " + tar_name)
            file_modes[tar_name] = permissions
require_parents(zip_entries)

with tarfile.open(source, "r:") as existing:
    members = existing.getmembers()
    tar_entries = {}
    for member in members:
        name = safe_name(member.name)
        if name in tar_entries or not (member.isfile() or member.isdir()):
            raise ValueError("Unsupported or duplicate release TAR member: " + name)
        tar_entries[name] = "directory" if member.isdir() else "file"
    require_parents(tar_entries)
    tar_files = {name for name, kind in tar_entries.items() if kind == "file"}
    if tar_files != set(file_modes):
        raise ValueError("Release ZIP and TAR file lists differ")

    with destination.open("xb") as raw:
        with gzip.GzipFile(filename="", mode="wb", fileobj=raw, mtime=0) as compressed:
            with tarfile.open(fileobj=compressed, mode="w", format=tarfile.PAX_FORMAT) as output:
                for member in members:
                    name = safe_name(member.name)
                    member.mode = 0o755 if member.isdir() else file_modes[name]
                    member.mtime = epoch
                    member.pax_headers.pop("mtime", None)
                    if member.isfile():
                        with existing.extractfile(member) as content:
                            output.addfile(member, content)
                    else:
                        output.addfile(member)
