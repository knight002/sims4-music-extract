#!/usr/bin/env python3
"""Deduplicate the 8 decoded layer files per multi-layer soundtrack resource.

Some resources store multiple encodings of the same layer content (verified:
correlation >= 0.995 with small amplitude differences, non-identical source
frames). Summing all 8 layers for the fullmix then double-counts those
contents. This script:

  1. computes full-rate correlation between all layer pairs (30s segment)
  2. groups layers with corr >= THRESHOLD (union-find)
  3. moves non-representative (higher-index) duplicates to decoded/dup_layers/
  4. regenerates <tag>_fullmix.wav from the unique layers only
     (float sum, peak-normalized to -0.45 dBFS) + MP3
  5. rewrites decoded/MANIFEST.csv

Usage: dedup_layers.py <wav_dir> <tag1> [tag2 ...]
"""
import wave, array, math, os, sys, csv, shutil

THRESHOLD = 0.995
SEG_T0, SEG_LEN = 20, 30
RATE = 44100


def load_mono(path, t0=SEG_T0, length=SEG_LEN):
    w = wave.open(path)
    w.setpos(int(t0 * RATE))
    d = array.array('h', w.readframes(int(length * RATE)))
    w.close()
    return [(d[2*i] + d[2*i+1]) / 2 for i in range(len(d)//2)]


def corr(x, y):
    n = min(len(x), len(y)); x, y = x[:n], y[:n]
    mx = sum(x)/n; my = sum(y)/n
    sxy = sum((a-mx)*(b-my) for a, b in zip(x, y))
    sxx = sum((a-mx)**2 for a in x); syy = sum((b-my)**2 for b in y)
    return sxy / math.sqrt(sxx*syy) if sxx*syy else 0


def load_full(path):
    w = wave.open(path)
    d = array.array('h', w.readframes(w.getnframes()))
    params = w.getparams()
    w.close()
    return d, params


def main(wav_dir, tags):
    dup_dir = os.path.join(os.path.dirname(wav_dir.rstrip('/')), 'dup_layers')
    os.makedirs(dup_dir, exist_ok=True)

    for tag in tags:
        print(f"=== {tag} ===")
        mono = [load_mono(f"{wav_dir}/{tag}_layer{i}.wav") for i in range(8)]

        # union-find groups
        parent = list(range(8))
        def find(a):
            while parent[a] != a:
                parent[a] = parent[parent[a]]
                a = parent[a]
            return a
        def union(a, b):
            ra, rb = find(a), find(b)
            if ra != rb:
                parent[rb] = ra

        print("  full-rate correlations >= %.3f:" % THRESHOLD)
        for i in range(8):
            for j in range(i+1, 8):
                c = corr(mono[i], mono[j])
                if c >= THRESHOLD:
                    union(i, j)
                    print(f"    l{i} ~ l{j}: {c:.4f}")

        groups = {}
        for i in range(8):
            groups.setdefault(find(i), []).append(i)
        reps = [min(g) for g in groups.values()]
        dups = [i for g in groups.values() for i in g if i != min(g)]
        print(f"  unique layers: {reps}  duplicates: {dups}")

        # move duplicate files aside
        for i in dups:
            for ext in ('wav', 'mp3'):
                src = f"{wav_dir}/{tag}_layer{i}.{ext}"
                if os.path.exists(src):
                    shutil.move(src, os.path.join(dup_dir, os.path.basename(src)))
        print(f"  moved {len(dups)} duplicate layer(s) to {dup_dir}/")

        # regenerate fullmix from unique layers
        layers = []
        params = None
        for i in reps:
            d, params = load_full(f"{wav_dir}/{tag}_layer{i}.wav")
            layers.append(d)
        n = min(len(x) for x in layers)
        facc = [0.0] * n
        for d in layers:
            for i in range(n):
                facc[i] += d[i]
        pk = max(abs(v) for v in facc) or 1.0
        scale = (32767 * 0.95) / pk
        mix = array.array('h', bytes(n*2))
        for i in range(n):
            v = int(facc[i] * scale)
            mix[i] = max(-32768, min(32767, v))
        out = wave.open(f"{wav_dir}/{tag}_fullmix.wav", 'wb')
        out.setnchannels(2); out.setsampwidth(2); out.setframerate(params.framerate)
        out.writeframes(mix.tobytes())
        out.close()
        print(f"  regenerated fullmix from {len(reps)} unique layers (peak_scale={scale:.3f})")

    # rewrite manifest
    rows = []
    for fn in sorted(os.listdir(wav_dir)):
        if not fn.endswith('.wav'):
            continue
        w = wave.open(f"{wav_dir}/{fn}")
        dur = w.getnframes() / w.getframerate()
        ch = w.getnchannels()
        w.close()
        base = fn[:-4]
        if base.endswith('_fullmix'):
            kind = 'soundtrack full mix (unique layers summed, normalized)'
            src = base[:-8]
        elif '_layer' in base:
            kind = f'soundtrack layer stem {base.split("_layer")[1]}'
            src = base.split('_layer')[0]
        else:
            kind = 'radio/music track (single stream)'
            src = base
        m, s = divmod(int(dur), 60)
        rows.append((fn, kind, f"{m}:{s:02d}", f"{ch}ch/44100Hz", src))
    man = os.path.join(os.path.dirname(wav_dir.rstrip('/')), 'MANIFEST.csv')
    with open(man, 'w', newline='') as f:
        w = csv.writer(f)
        w.writerow(('file', 'type', 'duration', 'format', 'source_resource'))
        w.writerows(rows)
    print(f"manifest: {len(rows)} entries -> {man}")


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2:])