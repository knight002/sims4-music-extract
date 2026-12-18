#!/usr/bin/env python3
"""Demux The Sims 4 multi-layer .sns music files into single-layer .sns files.

Some soundtrack resources (type 0x01EEF63A) pack 8 stereo layers per block:
each data block holds 16 EALayer3 V1b frames = 8x(gran0) + 8x(gran1), i.e.
layer L's granule pair is (frame[L], frame[L+8]). Single-layer files hold
1 pair per block (2 frames).

For multi-layer files this tool writes one re-wrapped .sns per layer:
    [0x00 flag|size][samples][frame gran0][frame gran1] ... [0x80 end block]
which the patched vgmstream `sims4_sns` meta decodes directly.

Usage:
    sns_demux.py file.bin [outdir]     # demux one file (no-op if single-layer)
    sns_demux.py --dir indir outdir    # demux all .bin/.sns in indir
"""
import os
import sys

FLAG_DATA = 0x00
FLAG_END = 0x80


class BitReader:
    def __init__(self, data, pos_bits):
        self.d = data
        self.p = pos_bits

    def get(self, k):
        v = 0
        for _ in range(k):
            v = (v << 1) | ((self.d[self.p >> 3] >> (7 - (self.p & 7))) & 1)
            self.p += 1
        return v

    def skip(self, k):
        self.p += k


def parse_frame(data, pos):
    """Parse one V1b frame at bit position pos. Returns dict or None on failure.
    dict: start (byte), end (byte), gran, flag, pcm_samples"""
    n_bits = len(data) * 8
    if pos + 16 > n_bits:
        return None
    br = BitReader(data, pos)
    fstart = pos >> 3
    flag = br.get(8)
    if flag not in (0x00, 0xEE):
        return None
    vi = br.get(2)
    si = br.get(2)
    cm = br.get(2)
    br.get(2)  # mode extension
    ver = {0: 3, 1: -1, 2: 2, 3: 1}[vi]
    if ver == -1 or si == 3:
        return None
    ch = 1 if cm == 3 else 2
    gran = br.get(1)
    if ver == 1 and gran == 1:
        for _ in range(ch):
            br.skip(4)
    datab = 0
    for _ in range(ch):
        if br.p + 59 > n_bits:
            return None
        mds = br.get(12)
        br.skip(32)
        br.skip(15 if ver == 1 else 19)
        datab += mds
    if datab > 100000:
        return None
    # main data starts right after the per-channel headers; pad so the frame
    # ends on a byte boundary (frames start byte-aligned, so the absolute bit
    # position modulo 8 gives the correct alignment, same as vgmstream's
    # base_size_b formula)
    data_start = br.p
    pad = (8 - ((data_start + datab) % 8)) % 8
    br.skip(datab + pad)
    pcm_samples = 0
    if flag == 0xEE:
        if br.p + 64 > n_bits:
            return None
        br.skip(16)
        pcm_samples = br.get(16)
        br.skip(32)
        br.p += pcm_samples * ch * 2 * 8
        if br.p > n_bits:
            return None
    return {"start": fstart, "end": br.p >> 3, "gran": gran, "flag": flag,
            "pcm": pcm_samples}


def walk_blocks(data):
    """Return (blocks, end_block, error). blocks = list of
    (block_offset, size, samples, frames)."""
    n = len(data)
    pos = 0
    blocks = []
    end_block = None
    while pos < n:
        if pos + 8 > n:
            return blocks, end_block, f"truncated block header at {pos}"
        header = int.from_bytes(data[pos:pos + 4], "big")
        flag = (header >> 24) & 0xFF
        size = header & 0x00FFFFFF
        if flag == FLAG_END:
            end_block = data[pos:pos + size]
            break
        if flag != FLAG_DATA or size < 9 or pos + size > n:
            return blocks, end_block, f"bad block at {pos}: flag={flag:#x} size={size}"
        samples = int.from_bytes(data[pos + 4:pos + 8], "big")
        frames = []
        fpos = pos + 8
        fend = pos + size
        ok = True
        while fpos < fend:
            f = parse_frame(data, fpos * 8)
            if f is None or f["end"] > fend:
                ok = False
                break
            frames.append(f)
            fpos = f["end"]
        if not ok or fpos != fend:
            return blocks, end_block, f"frame parse failed in block at {pos}"
        blocks.append((pos, size, samples, frames))
        pos = fend
    return blocks, end_block, None


def demux_file(path, outdir):
    data = open(path, "rb").read()
    base = os.path.splitext(os.path.basename(path))[0]

    blocks, end_block, err = walk_blocks(data)
    if err:
        print(f"{base}: ERROR: {err}")
        return False
    if not blocks:
        print(f"{base}: no data blocks, skipping")
        return False

    first = blocks[0]
    nframes = len(first[3])
    grans = [f["gran"] for f in first[3]]

    if nframes == 2 and grans == [0, 1]:
        print(f"{base}: single-layer ({nframes} frames/block), nothing to demux")
        return True

    layers = 8
    expected = [0] * layers + [1] * layers
    if nframes != 2 * layers or grans != expected:
        print(f"{base}: UNKNOWN layout ({nframes} frames, gran {grans[:6]}...), skipping")
        return False

    # sanity: every block must have the same 16-frame pattern
    for i, (boff, size, samples, frames) in enumerate(blocks):
        g = [f["gran"] for f in frames]
        if len(frames) != 2 * layers or g != expected:
            print(f"{base}: block {i} breaks pattern, aborting")
            return False

    if end_block is None:
        print(f"{base}: no end block, aborting")
        return False

    os.makedirs(outdir, exist_ok=True)
    for L in range(layers):
        out = bytearray()
        for (boff, size, samples, frames) in blocks:
            f0 = frames[L]       # gran0
            f1 = frames[L + 8]   # gran1
            payload = data[f0["start"]:f0["end"]] + data[f1["start"]:f1["end"]]
            newsize = 8 + len(payload)
            out += bytes([FLAG_DATA]) + newsize.to_bytes(3, "big")
            out += samples.to_bytes(4, "big")
            out += payload
        out += end_block
        opath = os.path.join(outdir, f"{base}_layer{L}.sns")
        with open(opath, "wb") as fh:
            fh.write(out)
        print(f"{base}: layer {L} -> {opath} ({len(out)} bytes, {len(blocks)} blocks)")
    return True


def main():
    if len(sys.argv) >= 4 and sys.argv[1] == "--dir":
        indir, outdir = sys.argv[2], sys.argv[3]
        for name in sorted(os.listdir(indir)):
            if name.endswith((".bin", ".sns")):
                demux_file(os.path.join(indir, name), outdir)
    elif len(sys.argv) >= 2:
        path = sys.argv[1]
        if len(sys.argv) > 2:
            outdir = sys.argv[2]
        else:
            import config
            outdir = os.path.join(config.tmp_dir(), 'demux')
        demux_file(path, outdir)
    else:
        print(__doc__)
        sys.exit(1)


if __name__ == "__main__":
    main()