#!/usr/bin/env python3
"""Extract sample resources of given types from a Sims4 DBPF package and identify format."""
import struct, sys, os, collections, zlib

def read_index(path):
    size = os.path.getsize(path)
    with open(path,'rb') as f:
        head = f.read(96)
        assert head[:4]==b'DBPF'
        index_count = struct.unpack_from('<I',head,0x24)[0]
        low = struct.unpack_from('<I',head,0x28)[0]
        isz = struct.unpack_from('<I',head,0x2C)[0]
        hi = struct.unpack_from('<I',head,0x40)[0]
        ipos = hi if hi!=0 else low
        f.seek(ipos); idx=f.read(isz)
    off=0
    flags=struct.unpack_from('<I',idx,off)[0]; off+=4
    ct,cg,ci = flags&1, flags&2, flags&4
    c_type=c_group=c_instex=0
    if ct: c_type=struct.unpack_from('<I',idx,off)[0]; off+=4
    if cg: c_group=struct.unpack_from('<I',idx,off)[0]; off+=4
    if ci: c_instex=struct.unpack_from('<I',idx,off)[0]; off+=4
    entries=[]
    while off+4<=len(idx) and len(entries)<index_count:
        t=c_type
        if not ct: t=struct.unpack_from('<I',idx,off)[0]; off+=4
        g=c_group
        if not cg: g=struct.unpack_from('<I',idx,off)[0]; off+=4
        ie=c_instex
        if not ci: ie=struct.unpack_from('<I',idx,off)[0]; off+=4
        inst=struct.unpack_from('<I',idx,off)[0]; off+=4
        pos=struct.unpack_from('<I',idx,off)[0]; off+=4
        esz=struct.unpack_from('<I',idx,off)[0]; off+=4
        dsz=struct.unpack_from('<I',idx,off)[0]; off+=4
        comp=0
        if esz & 0x80000000:
            comp=struct.unpack_from('<H',idx,off)[0]; off+=2; off+=2
        esz&=0x7FFFFFFF
        entries.append((t,g,ie<<32|inst,pos,esz,dsz,comp))
    return entries, collections.Counter(e[6] for e in entries)

def decompress(data, comp, dsize):
    if comp==0: return data
    if comp==0x5A42:
        try: return zlib.decompress(data, 15, dsize if dsize else zlib.DEFLATED|31)
        except Exception:
            try: return zlib.decompress(data)
            except Exception: return data
    if comp in (0xFFFF,0xFFFE):
        try: return decode_refpack(data)
        except Exception: return data
    return data

def decode_refpack(ibuf):
    iptr=0; flags=ibuf[0]
    if len(ibuf)<2 or ibuf[1]!=0xFB: raise ValueError("bad refpack")
    iptr=2; osize=0
    for _ in range(4 if flags&0x80 else 3):
        osize=(osize<<8)|ibuf[iptr]; iptr+=1
    obuf=bytearray(osize)
    while iptr<len(ibuf):
        cc0=ibuf[iptr]; iptr+=1
        npl=ncp=co=0
        if cc0<=0x7F:
            cc1=ibuf[iptr]; iptr+=1
            npl=cc0&3; ncp=((cc0&0x1C)>>2)+3; co=((cc0&0x60)<<3)+cc1
        elif cc0<=0xBF:
            cc1=ibuf[iptr]; iptr+=1; cc2=ibuf[iptr]; iptr+=1
            npl=(cc1&0xC0)>>6; ncp=(cc0&0x3F)+4; co=((cc1&0x3F)<<8)+cc2
        elif cc0<=0xDF:
            cc1=ibuf[iptr]; iptr+=1; cc2=ibuf[iptr]; iptr+=1; cc3=ibuf[iptr]; iptr+=1
            npl=cc0&3; ncp=((cc0&0xC)<<6)+cc3+5; co=((cc0&0x10)<<12)+(cc1<<8)+cc2
        elif cc0<=0xFB:
            npl=((cc0&0x1F)<<2)+4; ncp=0
        else:
            npl=cc0&3; ncp=0
        obuf[optr:optr+npl]=ibuf[iptr:iptr+npl]; iptr+=npl; optr+=npl
        for _ in range(ncp):
            obuf[optr]=obuf[optr-1-co]; optr+=1
    return bytes(obuf)

MAGICS={
 b'OggS':'OGG/Vorbis', b'ID3':'MP3(ID3)', b'\xff\xfb':'MP3', b'\xff\xf3':'MP3',
 b'RIFF':'RIFF/WAV', b'fLaC':'FLAC', b'\x1aE\xdf\xa3':'MKV/WebM',
}
def identify(b):
    for m,n in MAGICS.items():
        if b[:len(m)]==m: return n
    if b[:4]==b'RIFF' and b[8:12]==b'WAVE': return 'WAV'
    return f'unknown(head={b[:8].hex()})'

def main(path, want_types, maxper=3, outdir=None):
    if outdir is None:
        import config
        outdir = os.path.join(config.tmp_dir(), 'extracted')
    os.makedirs(outdir, exist_ok=True)
    entries, compcount = read_index(path)
    print(f"{os.path.basename(path)}: {len(entries)} entries; compression types: "
          + ", ".join(f"0x{c:04X}={n}" for c,n in compcount.most_common()))
    bytype=collections.defaultdict(list)
    for e in entries: bytype[e[0]].append(e)
    for t in want_types:
        lst=bytype.get(t,[])
        print(f"\n--- type 0x{t:08X}: {len(lst)} entries ---")
        for i,(tt,g,inst,pos,esz,dsz,comp) in enumerate(lst[:maxper]):
            with open(path,'rb') as f:
                f.seek(pos); raw=f.read(esz)
            data=decompress(raw,comp,dsz)
            ext=''
            idn=identify(data)
            fn=f"{outdir}/{os.path.basename(path)}.{t:08X}.{i}.{idn.split('(')[0].strip().replace('/','_')}"
            with open(fn,'wb') as o: o.write(data)
            print(f"  [{i}] comp=0x{comp:04X} raw={esz} dec={len(data)} id={idn} -> {fn}")

if __name__=='__main__':
    path=sys.argv[1]
    types=[int(x,16) for x in sys.argv[2:]]
    main(path, types)
