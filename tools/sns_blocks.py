#!/usr/bin/env python3
"""
The Sims 4 .sns audio — block-chain walker / header stripper.

Format (fully verified against ClientFullBuild1 music resources, Dec 2026):
  The file is a chain of blocks:
    [uint32 BE: block size INCLUDING the 8-byte header]
    [uint32 BE: sample-related field; 1152 = MPEG1 frame samples in ~all blocks]
    [EALayer3 V1b frames ...]
  The chain runs from offset 0 until a block size goes invalid; the remaining
  tail (~1.2 KB in tested file) is a footer (likely loop/index metadata).

  EALayer3 V1b frame (see vgmstream src/coding/mpeg_custom_utils_ealayer3.c):
    8b  pcm_flag: 0x00 = EA frame, 0xEE = PCM block
    then common header (always present in V1b):
      2b version_index (0=MPEG2.5,1=res,2=MPEG2,3=MPEG1)
      2b sample_rate_index, 2b channel_mode, 2b mode_extension
      1b granule_index
      [if MPEG1 && granule==1: 4b scfsi per channel]
      per channel: 12b main_data_size, 32b others_1, 15b(MPEG1)/19b(MPEG2) others_2
    data: sum(main_data_size) bits + padding to 8b boundary
    [if pcm_flag==0xEE: 16b offset_samples, 16b pcm_samples, 32b unknown,
                        then pcm_samples * channels * 2 bytes of inline 16-bit PCM]

Usage:
  sns_blocks.py info <file.sns>          # walk + verify block chain
  sns_blocks.py strip <in> <out>         # write raw EAL3 V1b stream (headers removed)
  sns_blocks.py stripdir <indir> <outdir>
"""
import struct, sys, os

def walk_blocks(data):
    """Yield (offset, size, samples_field) for each block; stop at invalid size."""
    n = len(data)
    off = 0
    while off + 8 <= n:
        size, samples = struct.unpack('>II', data[off:off+8])
        if size < 9 or off + size > n + 8:
            return  # invalid -> end of chain (footer follows)
        yield off, size, samples
        off += size

def strip_headers(data):
    """Remove 8-byte block headers; return (raw_eal3_bytes, n_blocks, tail_bytes)."""
    n = len(data)
    out = bytearray()
    off = 0
    count = 0
    while off + 8 <= n:
        size, _samples = struct.unpack('>II', data[off:off+8])
        if size < 9 or off + size > n + 8:
            break
        out += data[off+8 : off+size]
        off += size
        count += 1
    return bytes(out), count, data[off:]

def verify(data):
    """Check each block's data starts with a valid V1b pcm_flag (0x00/0xEE)."""
    ok = bad = 0
    samples_hist = {}
    for off, size, samples in walk_blocks(data):
        samples_hist[samples] = samples_hist.get(samples, 0) + 1
        if off + 8 < len(data) and data[off+8] in (0x00, 0xEE):
            ok += 1
        else:
            bad += 1
    return ok, bad, samples_hist

def main():
    if len(sys.argv) < 3:
        print(__doc__)
        return
    cmd = sys.argv[1]
    if cmd == 'info':
        data = open(sys.argv[2], 'rb').read()
        ok, bad, hist = verify(data)
        total = sum(1 for _ in walk_blocks(data))
        covered = 0
        for off, size, _ in walk_blocks(data):
            covered = off + size
        print(f"{sys.argv[2]}: {len(data)} bytes")
        print(f"  blocks: {total} (valid flag: {ok}, bad: {bad})")
        print(f"  chain covers: {covered} bytes ({100.0*covered/len(data):.2f}%), footer: {len(data)-covered} bytes")
        print(f"  samples-field histogram: {sorted(hist.items(), key=lambda x:-x[1])[:6]}")
    elif cmd == 'strip':
        data = open(sys.argv[2], 'rb').read()
        out, count, tail = strip_headers(data)
        open(sys.argv[3], 'wb').write(out)
        print(f"{sys.argv[2]} -> {sys.argv[3]}: {count} blocks, {len(out)} bytes raw EAL3 (+{len(tail)}B footer dropped)")
    elif cmd == 'stripdir':
        indir, outdir = sys.argv[2], sys.argv[3]
        os.makedirs(outdir, exist_ok=True)
        for fn in sorted(os.listdir(indir)):
            if not fn.lower().endswith(('.bin', '.sns')):
                continue
            data = open(os.path.join(indir, fn), 'rb').read()
            out, count, tail = strip_headers(data)
            open(os.path.join(outdir, fn), 'wb').write(out)
            print(f"  {fn}: {count} blocks -> {len(out)} bytes")
    else:
        print(__doc__)

if __name__ == '__main__':
    main()