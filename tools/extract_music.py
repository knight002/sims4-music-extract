#!/usr/bin/env python3
"""Extract music resources (type 0x01EEF63A) from Sims 4 DBPF packages.

Usage:
    extract_music.py <package.package> [package2 ...] [--out OUTDIR]

Defaults:
    OUTDIR = $SIMS4_DIR/extracted_music  (see tools/config.py / config.json)

Output layout: OUTDIR/<PackageBase>_type_01EEF63A/<PackageBase>_01EEF63A_<i>.bin
"""
import struct, sys, os, collections, zlib
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import config
from dbpf_extract import read_index, decompress

def extract_all(path, types, outdir):
    os.makedirs(outdir, exist_ok=True)
    entries,_=read_index(path)
    byt=collections.defaultdict(list)
    for e in entries: byt[e[0]].append(e)
    base=os.path.splitext(os.path.basename(path))[0]
    for t in types:
        lst=byt.get(t,[])
        if not lst: 
            print(f"  type 0x{t:08X}: none")
            continue
        sub=os.path.join(outdir, f"{base}_type_{t:08X}")
        os.makedirs(sub, exist_ok=True)
        sizes=[]
        for i,(tt,g,inst,pos,esz,dsz,comp) in enumerate(lst):
            with open(path,'rb') as f:
                f.seek(pos); raw=f.read(esz)
            data=decompress(raw,comp,dsz)
            fn=os.path.join(sub, f"{base}_{t:08X}_{i:05d}.bin")
            with open(fn,'wb') as o: o.write(data)
            sizes.append(len(data))
        print(f"  type 0x{t:08X}: {len(lst)} resources -> {sub}  "
              f"(min={min(sizes)}, max={max(sizes)}, total={sum(sizes)/1e6:.1f}MB)")

if __name__=='__main__':
    # extract music type from the given packages
    MUSIC=0x01EEF63A
    args=[a for a in sys.argv[1:] if not a.startswith('--')]
    out=None
    if '--out' in sys.argv:
        out=sys.argv[sys.argv.index('--out')+1]
        args=[a for a in args if a!=out]
    if out is None:
        out=os.path.join(config.sims4_dir(), 'extracted_music')
    if not args:
        print(__doc__)
        sys.exit(1)
    for p in args:
        print(p)
        extract_all(p,[MUSIC],out)