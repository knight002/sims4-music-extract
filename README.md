# sims4-music-extract

Tools and reverse-engineering notes for extracting playable music from
**The Sims 4** game data packages (PC, DBPF v2.1 archives) on Linux.

The music resources (type `0x01EEF63A`, `.sns` extension) are **EA SNR/SNS v0 blocked
streams carrying EALayer3 (V1b) audio** — a format neither ffmpeg nor stock vgmstream
can open directly. This repo contains:

- a **vgmstream patch** adding a `sims4_sns` meta format that decodes them natively,
- **Python tools** for DBPF extraction, tracklist analysis, block-chain inspection, and
  demuxing the 8-layer soundtrack files,
- a **decode pipeline script** (WAV + 320 kbps MP3),
- `agents.md` — the full reverse-engineering log (format layouts, verification data,
  open questions).

## Format summary

```
.sns resource = chain of blocks, ending with a 0x80 "end block" exactly at EOF:

  [u32be: flag(8b) | size(24b)]   size includes this header; flag 0x00=data, 0x80=end
  [u32be: samples]                1152 (MPEG1 frame) in most blocks; first block = 47
  [EALayer3 V1b frames ...]

Single-stream files: 1 granule pair per block (2 frames).
Soundtrack files:    8 stereo layers per block, granule-first —
                     8x(gran0) + 8x(gran1); layer L's pair = (frame[L], frame[L+8]).
                     These are Build Mode/CAS dynamic pieces ("first layers have 1-2
                     instruments, building up"); the full track = mix of all layers.
```

## Setup

1. **Configure paths** — copy `config.json.example` to `config.json` (gitignored) and
   set `SIMS4_DIR` to the directory containing your `ClientFullBuild*.package` files:

   ```json
   {
     "SIMS4_DIR": "/path/to/sims/packages",
     "SIMS4_TMP_DIR": "/tmp/sims4-extract"
   }
   ```

   Environment variables `SIMS4_DIR` / `SIMS4_TMP_DIR` override the file.

2. **Build patched vgmstream** (needs `libmpg123` dev headers; on Debian/Ubuntu
   `apt-get install libmpg123-dev`, or `apt-get download libmpg123-dev` + extract if
   you lack root — then point the Makefile hunk at the extracted headers):

   ```sh
   git clone https://github.com/vgmstream/vgmstream.git
   cd vgmstream
   git apply /path/to/this/repo/tools/vgmstream-sims4-sns.patch   # or apply by hand
   make VGM_MPEG=1 vgmstream-cli
   ```

   Note: build from the **top-level** directory (the `VGM_MPEG` flag is processed
   there). `src/meta/sims4_sns.c` is also saved standalone in `tools/sims4_sns.c.bak`.
   A prebuilt Linux x86-64 binary is included at `tools/vgmstream-cli-sims4`
   (dynamic-linked against system `libmpg123.so.0`).

## Usage

```sh
# 1. extract music resources from packages (default out: $SIMS4_DIR/extracted_music)
python3 tools/extract_music.py "$SIMS4_DIR/ClientFullBuild1.package"

# 2. analyze the radio tracklist XML (type 0xC202C770) + survey resource formats
python3 tools/music_analyze.py musicdata.xml resource.pkg

# 3. inspect a .sns block chain
python3 tools/sns_blocks.py info file.bin

# 4. decode everything to WAV + MP3 (handles 8-layer files automatically:
#    per-layer stems + normalized full mix)
tools/decode_music.sh "$SIMS4_DIR/extracted_music/ClientFullBuild1_type_01EEF63A" out/wav out/mp3
```

`tools/sns_demux.py` can also demux multi-layer files manually — it re-wraps each
layer as a standalone `.sns` (blocks of 2 frames) that the patched vgmstream decodes
as-is.

After decoding, `tools/compare_layers.py <wav_dir> <tag>` verifies layer independence
(correlation matrices, coherence/chimera test, spectral balance), and
`tools/dedup_layers.py <wav_dir> <tag>...` removes duplicate layer versions
(correlation ≥ 0.995) and rebuilds the fullmix from unique layers only.

## Output layout

| File | Meaning |
|---|---|
| `<name>.wav/.mp3` | single-stream radio/music track |
| `<name>_layerN.wav/.mp3` | unique layer of a multi-layer soundtrack piece (see below) |
| `<name>_fullmix.wav/.mp3` | unique layers summed, peak-normalized |

**Multi-layer soundtrack pieces** (the large 25–32 MB resources) store the same track as
several parallel *nuanced versions* (build-up/intensity variants, not isolated instrument
stems): loudness and arrangement density rise from layer 0 upward, adjacent versions share
50–94% of their content, and the highest-numbered layer is the most complete ("final")
version — that's the one to listen to for the full track. Some resources even store the
same version multiple times (verified by correlation ≥0.998); duplicates were removed
(`decoded/dup_layers/` locally) so each piece keeps only its unique layers, and the fullmix
sums unique layers only (summing duplicates would double-count them). The sum of variants
is a superposition, not how the game plays the piece — prefer the final layer.

## Notes

- The end block (0x80) payload is high-entropy (likely encrypted loop/index metadata);
  it is skipped during decode.
- Voice/SFX resources (type `0x01A527DB`, `.snr`) use a different header and are
  **not** handled here.
- The radio tracklist (44 tracks) uses track keys, not resource IDs; mapping decoded
  files to titles requires listening or additional packages (DLC / `ClientFullBuild0`).
- See `agents.md` for the complete technical write-up.