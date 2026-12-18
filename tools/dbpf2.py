#!/usr/bin/env python3
"""Parse a DBPF 2.x (Sims 4) package: header, index, enumerate resource types."""
import struct, sys, collections

path = sys.argv[1]
import os
size = os.path.getsize(path)
with open(path, 'rb') as f:
    f.seek(0)
    head = f.read(0x400)

magic = head[:4]
print("magic:", magic)
ver_major = struct.unpack_from('<I', head, 0x04)[0]
ver_minor = struct.unpack_from('<I', head, 0x08)[0]
print("version:", ver_major, ver_minor)

# dump header dwords
for off in range(0, 0x60, 4):
    v = struct.unpack_from('<I', head, off)[0]
    if v:
        print(f"  hdr 0x{off:02x}: {v} (0x{v:x})")

# The value at 0x2C looked like 2061572; test if that's an index offset
cand = struct.unpack_from('<I', head, 0x2C)[0]
print("candidate index offset at 0x2C:", cand, hex(cand))

with open(path, 'rb') as f:
    f.seek(cand)
    chunk = f.read(0x200)
print("bytes at candidate:")
for i in range(0, 0x40, 16):
    print("  ", chunk[i:i+16].hex(' '))
