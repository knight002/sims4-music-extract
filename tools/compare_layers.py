#!/usr/bin/env python3
"""Compare the 8 decoded layer files of a Sims 4 multi-layer soundtrack piece.

Answers:
  1. Are layers individual audio (not copies of each other / the full mix)?
     -> pairwise correlations, residual fits, correlation vs fullmix
  2. Is each layer coherent music (correct granule pairing) or a chimera of
     two songs spliced every block (1152 samples)?
     -> phase scan: mean derivative energy per phase mod 1152. A chimera has
        content jumps at every block boundary -> sharp peak at one phase.
  3. Do layers have different spectral balance (different instruments)?
     -> low/mid/high energy proxies.

Control: a known-good single-stream track (same encoder/decoder path).
"""
import wave, array, math, sys

SEG_START_S = 30
SEG_LEN_S = 45
RATE = 44100
PERIOD = 1152  # decoded samples per granule pair (block)


def load_mono(path, t0=SEG_START_S, length=SEG_LEN_S):
    w = wave.open(path)
    assert w.getframerate() == RATE and w.getnchannels() == 2
    n0 = int(t0 * RATE)
    nframes = int(length * RATE)
    w.setpos(n0)
    d = array.array('h', w.readframes(nframes))
    w.close()
    return [(d[2*i] + d[2*i+1]) / 2 for i in range(len(d)//2)]


def dif(x):
    return [abs(x[i+1] - x[i]) for i in range(len(x)-1)]


def rms(x):
    return math.sqrt(sum(v*v for v in x) / len(x)) if x else 0


def corr(x, y):
    n = min(len(x), len(y)); x, y = x[:n], y[:n]
    mx = sum(x)/n; my = sum(y)/n
    sxy = sum((a-mx)*(b-my) for a, b in zip(x, y))
    sxx = sum((a-mx)**2 for a in x); syy = sum((b-my)**2 for b in y)
    return sxy / math.sqrt(sxx*syy) if sxx*syy else 0


def phase_scan(dx):
    """Mean |derivative| per phase mod PERIOD. Returns (max_ratio, best_phase).
    max_ratio = best phase energy / overall energy. Chimera => sharp peak."""
    sums = [0.0] * PERIOD
    cnts = [0] * PERIOD
    total = 0.0
    for i, v in enumerate(dx):
        p = i % PERIOD
        sums[p] += v
        cnts[p] += 1
        total += v
    all_mean = total / len(dx)
    best_phase, best = 0, 0
    for p in range(PERIOD):
        if cnts[p]:
            m = sums[p] / cnts[p]
            if m > best:
                best, best_phase = m, p
    return best / all_mean, best_phase


def band_profile(x, dx):
    """Low (moving avg w=48), high (derivative) energy shares."""
    w = 48
    lo = 0.0
    run = 0.0
    for i, v in enumerate(x):
        run += v
        if i >= w:
            run -= x[i-w]
        lo += (run / min(i+1, w)) ** 2
    hi = sum(v*v for v in dx)
    tot = sum(v*v for v in x)
    return lo/tot, hi/tot


def residual_fit(x, y):
    """Fit y = a*x; return residual RMS / y RMS (0 = copy, 1 = unrelated)."""
    n = min(len(x), len(y)); x, y = x[:n], y[:n]
    sxx = sum(a*a for a in x); sxy = sum(a*b for a, b in zip(x, y))
    a = sxy / sxx if sxx else 0
    r = sum((y[i] - a*x[i])**2 for i in range(n)) / n
    return math.sqrt(r / (sum(b*b for b in y)/n))


def main(base_dir, tag):
    layers = [load_mono(f"{base_dir}/{tag}_layer{i}.wav") for i in range(8)]
    full = load_mono(f"{base_dir}/{tag}_fullmix.wav")
    control = load_mono(f"{base_dir}/ClientFullBuild1_01EEF63A_00001.wav")

    D = [dif(x) for x in layers]
    Df = dif(full)
    Dc = dif(control)

    print(f"=== {tag}: {SEG_LEN_S}s segment @ {SEG_START_S}s ===\n")

    print("1) CHIMERA TEST (derivative-energy phase scan, period 1152)")
    print("   coherent music => ratio ~1.0-1.5 | chimera => sharp peak >>3")
    r, p = phase_scan(Dc)
    print(f"   control (good single track): ratio={r:.2f} at phase {p}")
    for i in range(8):
        r, p = phase_scan(D[i])
        print(f"   layer{i}: ratio={r:.2f} at phase {p}")
    r, p = phase_scan(Df)
    print(f"   fullmix:           ratio={r:.2f} at phase {p}")

    print("\n2) INDEPENDENCE (waveform corr on decimated mono)")
    dec = [x[::3] for x in layers]
    decf = full[::3]
    print("        " + " ".join(f"l{j}    " for j in range(8)))
    for i in range(8):
        row = " ".join(f"{corr(dec[i], dec[j]):+.2f}" for j in range(8))
        print(f"   l{i}: {row}   corr_vs_fullmix={corr(dec[i], decf):+.2f}")

    print("\n3) RESIDUAL FITS (y = a*x + r; r/y RMS = unique content)")
    for (i, j) in [(0, 1), (1, 2), (3, 4), (4, 5), (5, 6), (6, 7)]:
        rr = residual_fit(dec[i], dec[j])
        print(f"   l{j} vs l{i}: residual share={rr:.2f}")

    print("\n4) SPECTRAL BALANCE (low% / high% energy)")
    for i in range(8):
        lo, hi = band_profile(layers[i], D[i])
        pk = max(abs(v) for v in layers[i])
        print(f"   layer{i}: RMS={rms(layers[i]):6.0f} peak={pk:6.0f}  low={100*lo:4.1f}%  high={100*hi:4.1f}%")
    lo, hi = band_profile(full, Df)
    print(f"   fullmix: RMS={rms(full):6.0f} peak={max(abs(v) for v in full):6.0f}  low={100*lo:4.1f}%  high={100*hi:4.1f}%")
    lo, hi = band_profile(control, Dc)
    print(f"   control: RMS={rms(control):6.0f} peak={max(abs(v) for v in control):6.0f}  low={100*lo:4.1f}%  high={100*hi:4.1f}%")


if __name__ == "__main__":
    main(sys.argv[1], sys.argv[2])