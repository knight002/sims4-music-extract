#!/usr/bin/env python3
"""Probe a DBPF 2.x (The Sims 4 .package) file: find index layout, enumerate resource types."""
import struct, sys, collections

path = sys.argv[1]
with open(path, 'rb') as f:
    head = f.read(0x2000)

print("magic:", head[:4])
# header words
for off in range(0, 0x60, 8):
    w = struct.unpack_from('<Q', head, off)[0]
    print(f"0x{off:02x}: {w:#018x} ({w})")

# Hypothesis: entry count at 0x28
count = struct.unpack_from('<Q', head, 0x28)[0]
print("count at 0x28:", count)

# Try to locate the index: scan for a run of entries that look sane.
# Try several entry sizes and start offsets, score by clustering of 'type' field.
def score(entries):
    if not entries: return 0
    types = collections.Counter(e[0] for e in entries)
    # good if few distinct types with big clusters
    top = types.most_common(1)[0][1] if types else 0
    return len(types), top

for start in (0x60, 0x64, 0x68, 0x70, 0x78, 0x80, 0x100):
    for esz in (16, 20, 24, 32, 40):
        try:
            n = min(count, 2000)
            ents = []
            for i in range(n):
                o = start + i*esz
                if o + esz > len(head): break
                t = struct.unpack_from('<I', head, o)[0]
                ents.append(t)
            distinct, top = score(ents)
            if distinct and top > 10:
                print(f"start=0x{start:x} esz={esz}: distinct={distinct} topcluster={top} sample={[hex(x) for x in ents[:5]]}")
        except Exception as e:
            pass
