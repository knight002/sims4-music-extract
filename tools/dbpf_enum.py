#!/usr/bin/env python3
"""Enumerate resources inside a Sims 4 DBPF v2.1 .package file.
Index parsing mirrors thequux/s4py's _DbpfReader."""
import struct, sys, os, collections

def parse(path):
    size = os.path.getsize(path)
    with open(path, 'rb') as f:
        head = f.read(96)
        assert head[:4] == b'DBPF', "not DBPF"
        major, minor = struct.unpack_from('<II', head, 4)
        # header fields per s4py
        index_count   = struct.unpack_from('<I', head, 0x24)[0]
        index_pos_low = struct.unpack_from('<I', head, 0x28)[0]
        index_size    = struct.unpack_from('<I', head, 0x2C)[0]
        index_pos_hi  = struct.unpack_from('<I', head, 0x40)[0]
        index_pos = index_pos_hi if index_pos_hi != 0 else index_pos_low
        print(f"file={os.path.basename(path)} size={size} ver={major}.{minor}")
        print(f"index_count={index_count} index_pos={index_pos} index_size={index_size} "
              f"(pos+size={index_pos+index_size}, eof={size})")
        f.seek(index_pos)
        idx = f.read(index_size)

    off = 0
    flags = struct.unpack_from('<I', idx, off)[0]; off += 4
    const_type = flags & 1
    const_group = flags & 2
    const_instex = flags & 4
    print(f"index flags=0x{flags:x} const_type={const_type} const_group={const_group} const_instex={const_instex}")
    c_type = c_group = c_instex = 0
    if const_type:  c_type = struct.unpack_from('<I', idx, off)[0]; off += 4
    if const_group: c_group = struct.unpack_from('<I', idx, off)[0]; off += 4
    if const_instex: c_instex = struct.unpack_from('<I', idx, off)[0]; off += 4

    type_stats = collections.defaultdict(lambda: [0,0,0])  # count, compressed_sum, decompressed_sum
    n = 0
    while off + 4 <= len(idx) and n < index_count:
        t = c_type
        if not const_type:  t = struct.unpack_from('<I', idx, off)[0]; off += 4
        g = c_group
        if not const_group: g = struct.unpack_from('<I', idx, off)[0]; off += 4
        ie = c_instex
        if not const_instex: ie = struct.unpack_from('<I', idx, off)[0]; off += 4
        inst = struct.unpack_from('<I', idx, off)[0]; off += 4
        pos  = struct.unpack_from('<I', idx, off)[0]; off += 4
        esize = struct.unpack_from('<I', idx, off)[0]; off += 4
        dsize = struct.unpack_from('<I', idx, off)[0]; off += 4
        comp = 0
        if esize & 0x80000000:
            comp = struct.unpack_from('<H', idx, off)[0]; off += 2
            off += 2  # commit flag uint16
        esize &= 0x7FFFFFFF
        st = type_stats[t]
        st[0] += 1
        st[1] += esize
        st[2] += dsize
        n += 1
    print(f"parsed {n} entries; distinct types={len(type_stats)}")
    return type_stats

NAMES = {
    0xC202C770: 'Music Data',
    0xD2DC5BAD: 'Ambience',
    0xFD04E3BE: 'Audio Configuration',
    0x01EEF63A: 'Audio Effects',
    0x01A527DB: 'Audio Vocals',
    0x376840D7: 'AVI',
    0x4115F9D5: 'Sound Mix Properties',
    0xA576C2E7: 'Sound Modifier Mapping',
    0x1B25A024: 'Sound Properties',
    0x73CB32C2: 'Voice Effect',
    0xC582D2FB: 'Voice Plugin',
    0x1A8506C5: 'Modal Music Mapping',
}

def report(path):
    ts = parse(path)
    rows = sorted(ts.items(), key=lambda kv: -kv[1][1])
    print(f"\nTop resource types by compressed size for {os.path.basename(path)}:")
    print(f"{'type':>10} {'count':>8} {'compMB':>9} {'decompMB':>9}  name")
    for t,(c,cs,ds) in rows[:25]:
        nm = NAMES.get(t, '')
        print(f"0x{t:08X} {c:>8} {cs/1e6:>9.1f} {ds/1e6:>9.1f}  {nm}")
    print("\nAudio-related types present:")
    for t,(c,cs,ds) in rows:
        if t in NAMES:
            print(f"  0x{t:08X} {NAMES[t]:24} count={c} comp={cs/1e6:.1f}MB decomp={ds/1e6:.1f}MB")

if __name__ == '__main__':
    for p in sys.argv[1:]:
        report(p)
        print("="*70)
