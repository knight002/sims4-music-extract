#!/usr/bin/env python3
"""Analyze the Sims 4 Music Data XML (tracklist) + survey audio resource formats.

Usage:
    music_analyze.py <xml-file> [package.package ...]

  <xml-file>       extracted Music Data resource (type 0xC202C770, XML <MusicData>)
  [package ...]    optional .package files to survey (header/entropy sampling)

Writes sims4_music_tracks.csv next to the XML file.
"""
import re, sys, collections, math, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

def entropy(b):
    if not b: return 0
    c=collections.Counter(b); n=len(b)
    return -sum(v/n*math.log2(v/n) for v in c.values())

def analyze_xml(path):
    data=open(path,'rb').read()
    txt=data.decode('utf-8-sig',errors='replace')
    stations=re.findall(r'<Station Genre="([^"]*)"[^>]*>',txt)
    tracks=re.findall(r'<Entry Track="([^"]*)"\s+Title="([^"]*)"\s+Artist="([^"]*)"/>',txt)
    print(f"Music Data XML: {len(data)} bytes")
    print(f"  Stations (genre blocks): {len(stations)}")
    genrec=collections.Counter(stations)
    print(f"  Genres: {dict(genrec)}")
    print(f"  Total <Entry> tracks: {len(tracks)}")
    # unique track keys
    keys=[t[0] for t in tracks]
    print(f"  Unique track keys: {len(set(keys))}")
    # show prefix families
    pref=collections.Counter(k.rsplit('_',1)[0] if '_' in k else k for k in keys)
    print("  Sample track keys:")
    for k,ti,ar in tracks[:8]:
        print(f"    {k}  ->  \"{ti}\" by {ar}")
    print("  ...")
    for k,ti,ar in tracks[-4:]:
        print(f"    {k}  ->  \"{ti}\" by {ar}")
    # write a clean CSV for the user
    out=os.path.join(os.path.dirname(os.path.abspath(path)), 'sims4_music_tracks.csv')
    with open(out,'w',encoding='utf-8') as f:
        f.write('track_key,title,artist\n')
        for k,ti,ar in tracks:
            f.write(f'{k},{ti},{ar}\n')
    print(f"  wrote CSV -> {out}")

def survey(path, n=40):
    # sample first bytes of many Audio Vocals to find header pattern + entropy
    from dbpf_extract import read_index
    entries,_=read_index(path)
    byt=collections.defaultdict(list)
    for e in entries: byt[e[0]].append(e)
    for t in (0x01A527DB,0x01EEF63A):
        lst=byt.get(t,[])
        if not lst: continue
        heads=collections.Counter()
        sizes=[]
        for (tt,g,inst,pos,esz,dsz,comp) in lst[:n]:
            with open(path,'rb') as f:
                f.seek(pos); b=f.read(16)
            heads[b[:6]]+=1
            sizes.append(esz)
        print(f"\ntype 0x{t:08X}: {len(lst)} entries, sampled {min(n,len(lst))}")
        print(f"  size min/avg/max = {min(sizes)}/{sum(sizes)//len(sizes)}/{max(sizes)} bytes")
        print(f"  first-6-byte header variants: {[h.hex() for h,_ in heads.most_common(5)]}")
        # entropy of first sample body
        (tt,g,inst,pos,esz,dsz,comp)=lst[0]
        with open(path,'rb') as f:
            f.seek(pos); body=f.read(min(esz,1<<20))
        print(f"  sample[0] entropy={entropy(body):.2f} bits/byte (8= random/compressed)")

if __name__=='__main__':
    if len(sys.argv) < 2:
        print(__doc__)
        sys.exit(1)
    analyze_xml(sys.argv[1])
    for pkg in sys.argv[2:]:
        print("="*60)
        survey(pkg)