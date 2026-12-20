# The Sims 4 — Music Extraction (project notes)

## Goal
Extract playable music/audio from The Sims 4 game data packages on the external drive.

## Path conventions (machine-specific paths are kept out of git)
- `$SIMS4_DIR` — directory with the Sims 4 `.package` files + `extracted_music/` output.
- `$TMP_DIR` — scratch/build area (vgmstream source tree, stripped streams, demuxed layers).
- Real paths live in the gitignored `config.json` at the repo root (see `config.json.example`);
  tools read them via `tools/config.py` (env vars `SIMS4_DIR` / `SIMS4_TMP_DIR` also work).

## Source files
| Path | Size | Resources |
|---|---|---|
| `$SIMS4_DIR/ClientFullBuild1.package` | 1,071,436,971 B (~1.07 GB) | 64,424 |
| `$SIMS4_DIR/ClientFullBuild2.package` | 805,480,945 B (~805 MB) | 28,481 |
| `$SIMS4_DIR/Resource.cfg` | lists all package files | — |
| `$SIMS4_DIR/Resource_LE.cfg` | (unrelated Perl leftover) | — |

## What these files are
The Sims 4 base-game client data archives in **DBPF (Database Packed File) v2.1** format.
A DBPF is a key–value store: header → resource payloads → index. Entries are keyed by a
**TGI** triplet (Type / Group / Instance). Every resource in these two files is stored
**uncompressed** (compression flag 0x0000), so extraction is a straight byte-range read.

### DBPF header layout (v2.1, little-endian)
- `0x00` magic `"DBPF"`; `0x04` major=2; `0x08` minor=1
- `0x24` index entry count; `0x2C` index size; `0x40` index position
- The index sits at the **end** of the file. Index entry: type, group, instance_hi,
  instance_lo, file_offset, size, decompressed_size, compression(2B)+commit(2B).

### Working parsers (this project)
- `tools/dbpf_enum.py` — enumerate resource types/sizes.
- `tools/dbpf_extract.py` — extract resources of given type(s).
- `tools/music_analyze.py` — parse the Music Data tracklist XML.

## Resource types found (audio-relevant)
| Type ID | Label | Build1 | Build2 | Notes |
|---|---|---|---|---|
| `0x01A527DB` | Audio Vocals / voice ("snr") | 27,993 · 721.8 MB | 28,471 · 738.1 MB | ~1.4 GB total; Sim speech/voice |
| `0x01EEF63A` | Audio Effects / music ("sns") | 9 · 113.4 MB | 10 · 66.6 MB | ~180 MB; community says music lives here |
| `0xC202C770` | Music Data | 1 · 5 KB | 0 | Radio tracklist XML |
| `0xFD04E3BE` | Audio Configuration | 36,245 · 3.8 MB | 0 | small config blobs |
| `0x376840D7` | ~~AVI~~ → SCHl/GSTR EA audio (see session 5) | 90 · 230.3 MB | 0 | ~~VP6 video~~ actually audio containers |
| `0xD2DC5BAD` | Ambience | 14 | 0 | XML |
| `0x73CB32C2` | Voice Effect | 14 | 0 | |
| `0xC582D2FB` | Voice Plugin | 33 | 0 | |
| `0x4115F9D5` | Sound Mix Properties | 18 | 0 | |

## The music tracklist (extracted)
Resource `0xC202C770` is an XML `<MusicData>` document:
- 7 genre stations: Electronica, Pop, Romance, Alternative, Blues, Classical, Sim Retro.
- 44 tracks with Title + Artist (e.g. Overwerk — "Pressure", Steve Jablonsky — "The Sims 3 Theme").
- Saved to:
  - `$SIMS4_DIR/extracted_music/sims4_music_tracks.csv`
  - `$SIMS4_DIR/extracted_music/MusicData_tracklist.xml`
- Raw `0x01EEF63A` resources extracted to `$SIMS4_DIR/extracted_music/ClientFullBuild{1,2}_type_01EEF63A/`.

## The audio encoding: EA-Layer3
The audio (`0x01A527DB` + `0x01EEF63A`) is encoded in **EA-Layer3**, EA's proprietary codec
(used in The Sims 3/4, Medieval, many EA games).
- **ffmpeg cannot decode it** (no decoder; rejects the files as "Invalid data").
- **vgmstream has an EALayer3 decoder** — `src/coding/mpeg_custom_utils_ealayer3.c`
  (reverse-engineered by Zench). BUT vgmstream only accepts EALayer3 inside EA container
  formats (EAAC header / EA SCHL). The Sims 4 stores it as **raw headerless streams**, so
  vgmstream-cli rejects them ("failed opening").
- Reference decoder: Zench's `ealayer3.exe` — `bitbucket.org/Zenchreal/ealayer3` (Windows binary).

## Open question
`0x01EEF63A` has only 19 files but the radio tracklist has 44 tracks. Need to confirm where the
actual radio-music audio lives (packed into the 19 files, inside `0x01A527DB`, or in other
ClientFullBuild packages the user doesn't have). Resolve during decode.

## Environment / tools
- ffmpeg 8.0.1 (no EALayer3 decoder).
- vgmstream source cloned at `$TMP_DIR/vgmstream-src` (has the EALayer3 decoder).
- Prebuilt vgmstream-cli r2168 at `$TMP_DIR/vgs/vgmstream-cli`.
- Build deps present: libvorbis, libmpg123, libspeex, libao. gcc/make/autoconf available; **cmake NOT installed**.
- GitHub reachable (SSH key authenticates as `knight002`); bitbucket reachable.

## Plan (route 1: build + patch vgmstream)
1. Build vgmstream from source.
2. Understand the EALayer3 frame format; determine sample rate / channel config.
3. Add a meta parser so vgmstream recognizes The Sims 4 raw EALayer3 streams.
4. Decode to WAV, convert with ffmpeg to MP3/FLAC.
5. Map decoded audio back to the tracklist.

## Status
- [x] Identified files + DBPF format; parsed both indexes.
- [x] Extracted radio tracklist (44 tracks) → CSV/XML.
- [x] Extracted raw `0x01EEF63A` audio.
- [x] Build vgmstream from source (`$TMP_DIR/vgmstream-src`, `cli/vgmstream-cli` built with `make`).
- [x] **Reverse-engineered the Sims 4 `.sns` container format** (see below) — block chain decoded 100%.
- [x] Patched vgmstream (`meta/sims4_sns.c`) + rebuilt with mpg123 — **19/19 files decode**.
- [x] Cracked the 4 multi-layer (8-stereo-layer soundtrack) files via `tools/sns_demux.py`.
- [x] Decoded everything → 51 WAV + 51 MP3 (15 tracks + 32 layer stems + 4 fullmixes).
- [ ] Map decoded audio to the 44-track tracklist (needs listening / more packages).

---

# Session 2 findings (Dec 17 2026): the `.sns` format is fully reverse-engineered

## Community/source research
- Web confirms: music = type `0x01EEF63A` files with **`.sns`** extension; voice/SFX = `0x01A527DB` **`.snr`**.
- Community tool is Ben Moench's *"EA Layer 3 Stream Extractor/Decoder 0.7.0"* (`ealayer3.exe`, Windows).
  - A user report for `.snr` files: needed `-i 12` (12-byte offset) and reported **"EAL3 ver. 5 correct"** —
    so `.snr` has its own header and possibly an EAL3 variant vgmstream doesn't name that way.
  - Newer repo `vroomvroomxcx/ealayer3decoder` (Oct 2025) targets Sims 3/4 (batch scripts + guide; GitHub fetch failed, unexplored).
- vgmstream itself hints at this format: `mpeg_custom_utils_ealayer3.c:303` —
  *"read V1'a' (in SCHl) and **V1'b' (in SNS)** EALayer3 frame"* — i.e. vgmstream already knows EAL3 **V1b** frames from "SNS" files, and `ea_eaac.c:340` has a **custom streamfile that removes EA block headers** so the EAL3 parser only sees raw data. Our format matches that concept (see below).

## Why stock vgmstream-cli failed
It parsed the file from offset 0. Bytes 0–1 of a `.sns` file are `00 00`, so the first 8 bits
(version/sample-rate/channel/mode indices, all zero) trip the **"empty frame" check** in
`ealayer3_parse_frame_common` (line ~433) → decode aborts. The zero bytes are **not audio** —
they are the first block header (below).

## The Sims 4 `.sns` container format (VERIFIED)
A `.sns` resource is a **chain of blocks**:

```
offset 0:
  [uint32 BE: block size INCLUDING this 8-byte header]
  [uint32 BE: samples field]
  [EALayer3 V1b frames ...]
  [uint32 BE: next block size] ... repeats ...
  [footer: not part of the chain]
```

Verification (`tools/sns_blocks.py info`, run Dec 17 2026):
- `ClientFullBuild1_01EEF63A_00001.bin` (3,467,840 B): **7702 blocks, 100% valid**, chain covers
  3,466,640 B (99.97%), **1200-byte footer**. Samples-field histogram: `1152`×7700, `47`×1, `2304`×1.
- `..._00000.bin` (31,859,456 B): **7624 blocks, 100% valid**, 99.96% coverage, **12,374-byte footer**.
  Histogram: `1152`×7623, `47`×1.
- Every block's data (at header+8) starts with a valid V1b `pcm_flag` byte (`0x00` or `0xEE`).
- The samples field is `1152` (= MPEG1 Layer-3 samples per frame) for essentially all blocks;
  the **first block always has 47** (its only PCM sub-frame holds exactly 47 samples — see below).
  Two blocks had 2304/2576. Exact semantics TBD; likely per-block decoded-sample count or
  PCM-block size. Not needed for decoding (vgmstream derives timing from frames).

### EALayer3 V1b frame layout (from vgmstream source, confirmed empirically)
```
 8b  pcm_flag: 0x00 = EA frame | 0xEE = PCM/silence block
 --- common header (always present in V1b) ---
 2b  version_index   (0=MPEG2.5, 1=reserved, 2=MPEG2, 3=MPEG1)
 2b  sample_rate_index (MPEG1: 0=44100, 1=48000, 2=32000)
 2b  channel_mode    (0/1/2=stereo, 3=mono)
 2b  mode_extension
 1b  granule_index
 [if MPEG1 && granule==1: 4b scfsi per channel]
 per channel: 12b main_data_size | 32b others_1 | 15b (MPEG1) / 19b (MPEG2) others_2
 --- data ---
 sum(main_data_size) bits + padding so (header+data) ends on a byte boundary
 [if pcm_flag==0xEE: 16b offset_samples | 16b pcm_samples | 32b unknown
                     | pcm_samples × channels × 2 bytes INLINE 16-bit PCM]
```
- Bit order is **MSB-first** per byte. Frame sizes are variable (MP3-like).
- vgmstream: `samples_per_frame = mpeg1 ? 1152 : 576`; first frame adds decoder delay
  `529 + 576` samples to discard (`mpeg_custom_parse_frame_ealayer3`, line ~146).
- Example (file `_00001`, block 0 @ offset 8): frame 0 = 454 B, MPEG1/44100 Hz/stereo,
  `mds=[2295, 1195]`; frame 1 = `0xEE` PCM frame, 47 inline samples (= the block's samples field!).
- The "empty frame" rejection only affects the block-header bytes; **no EAL3 code change is
  needed if block headers are removed first**.

### Footer
Last ~1.2 KB–12 KB of each file is outside the block chain (structured zeros + `ff ff` markers,
e.g. at file `_00001` offset 913 there is a `00 00 00 2f 00 00 00 00 00 00 ff ff ...` pattern —
note most `00 00 00 2f` occurrences in the file are coincidental, only 8 total). Likely loop/index
metadata. TODO: examine — may hold loop points for radio tracks.

## `.snr` (voice/SFX) — different format, deferred
Starts `05 00 7d 00 ...`; community decoder needed a 12-byte offset and reported "EAL3 ver 5".
Not the block-chain format. User goal is music; revisit later if wanted.

## Decode plan (updated)
Two viable routes; both end at vgmstream's working EAL3 V1b decoder (mpg123 backend):
1. **Preprocessor + tiny patch (fastest):** `tools/sns_blocks.py stripdir` removes block headers →
   raw EAL3 V1b streams → need a way to make vgmstream-cli accept raw V1b (check for an existing
   headerless-EAL3 hook, or add a ~20-line meta/probe for raw V1b).
2. **Full vgmstream meta format (cleanest):** new meta handler that detects the Sims 4 block chain
   and reuses the existing "custom streamfile removing block headers" mechanism from `ea_eaac.c`
   (already built for V2P/SNS-SPS), selecting `MPEG_EAL31b`.
- Then: decode → WAV → `ffmpeg` → MP3 (user's requested output).

## Files / tools added this session
- `tools/sns_blocks.py` — verified block-chain walker, verifier, and header stripper
  (`info` / `strip` / `stripdir` subcommands).
- `$TMP_DIR/eal3_probe.py` — experimental EAL3 V1b frame parser used to crack the format.
- `$TMP_DIR/vgmstream-src/` — vgmstream source (built `cli/vgmstream-cli`); relevant file:
  `src/coding/mpeg_custom_utils_ealayer3.c` (V1b parser at line 304, empty-frame check at 433,
  block-strip concept at 174–180), `src/meta/ea_eaac.c` (EA block handling, line 547:
  `block_size = read_u32be(...) & 0x00FFFFFF` — note EA masks the top byte as flags; our blocks
  have top byte 0, so layouts are compatible).

## Open questions
- 19 music files vs 44 tracklist tracks: files are large multi-block chains; radio tracks may be
  packed/stitched from segments, or live in packages we don't have. Resolve after first decode
  (listen + compare against `MusicData_tracklist.xml`).
- Samples-field semantics (47 / 1152 / 2304 / 2576) and footer contents (loop points?).
- Whether 16-layer "soundtrack" files (per community guides) are among the 19 files — decoded
  output channel count will tell.

---

# Session 3 findings (Dec 17–18 2026): vgmstream patch works; multi-layer files cracked

## vgmstream patch (COMPLETE, builds + decodes)
- New meta `src/meta/sims4_sns.c` (`init_vgmstream_sims4_sns`, `meta_SIMS4_SNS`): validates the
  block chain (flag byte 0x00/0x80 in the TOP byte, size = low 24 bits — same as EA's
  `ea_eaac_streamfile.h`), reads channels/SR from the first frame's V1b common header,
  `num_samples` = Σ samples-fields, then deblocks via
  `setup_eaac_audio_streamfile(sf, 0, 0x05, 1, 0, 0, 0, data_end)` +
  `init_mpeg_custom(..., MPEG_EAL31b, ...)`; `data_end` = offset of the 0x80 end block so its
  metadata is never read as audio.
- Registered in `vgmstream_init.c` low-priority section; enum after `meta_SYGN`;
  description added to `meta_info_list` in `formats.c` (otherwise CLI prints the
  "THEY SHOULD HAVE SENT A POET" fallback placeholder).
- Makefile: Linux `VGM_MPEG=1` block patched to use locally extracted libmpg123-dev headers
  (`$TMP_DIR/mpg123-dev/`, headers 1.33.3 + `lib/libmpg123.so` → system runtime).
  Build: `make VGM_MPEG=1 vgmstream-cli` from top level (653 files, links libmpg123).
  NOTE: `make -C src clean` silently fails (RMF undefined in sub-make) — delete `*.o` manually.
- Patch saved: `tools/vgmstream-sims4-sns.patch` + `tools/sims4_sns.c.bak` (source tree is in
  /tmp and can vanish).

## Correction to session 2: the "footer" is the 0x80 END BLOCK
`sns_blocks.py` read the whole first u32 as size, so the 0x80-flagged end block looked like an
invalid size → "footer outside the chain". With flag(8b)+size(24b) parsing (as in the C meta and
`sns_demux.py`), the end block sits **exactly at EOF** in every file (e.g. 12,374 B in
`1_00000`; its samples field = 0xAF3 = 2803). Payload is high-entropy (likely encrypted/obfuscated
loop metadata) — no readable strings.

## The 4 silent files = 8-layer stereo soundtrack files (SOLVED)
First batch decode: 15/19 files decoded as real music; 4 files (`1_00000`, `1_00004`, `1_00006`,
`2_00007` — the 25–32 MB ones) decoded as **digital silence** (−91 dB) at ~1276 kbps.
- Cause: these blocks hold **16 EAL3 frames = 8 granule pairs**: `8×(flag 0x00, gran0)` followed
  by `8×(gran1)` — **8 stereo layers stored granule-first**. vgmstream's EAL3 decoder is hard
  limited to 2 granules/2 channels (`EALAYER3_MAX_GRANULES 2`), pairs frames 0+1 (both gran0) →
  "frames don't match" → silence. Verified: all 4 files parse to EOF, every 16-frame group has
  gran pattern `[0]×8+[1]×8`, run lengths all exactly 8. Block 0 = `8×(0x00,g0) + 8×(0xEE,g1,
  pcm=47)`; later blocks `8×(0x00,g0) + 8×(0x00,g1)`.
- Community confirmation (simscommunity.info, 2016): *"Each The Sims 4 Soundtrack file has 16
  layers (8 if you make them Stereo). First Layers contain only 1-2 instruments and they build up
  as you progress through Layers"* — these are **Build Mode/CAS/Map View dynamic soundtrack
  stems**, not radio songs. Their "final version" = mix of the last layers.
- Layer content analysis (1_00000): RMS rises monotonically l0→l7 (1327→4882); waveform
  correlations highest between adjacent pairs (l4/l5 = 0.86, l6/l7 = 0.84, l0/l1 = 0.71 L /
  0.84 R, l2/l3 = 0.43) and ≈0 between distant layers; envelope correlations moderate
  everywhere (same piece/tempo). Layer-sum vs ΣRMS² ratio = 1.57 → partially coherent stems
  (not cumulative mixes, not independent songs). Raw int16 sum clips → fullmix needs normalization.
- Solution: **`tools/sns_demux.py`** — re-wraps each layer as a standalone `.sns`
  (blocks of 2 frames: `frame[L]`+`frame[L+8]`, original samples fields, original end block),
  which the patched vgmstream decodes as-is. No vgmstream change needed for layers.
  Parser gotcha (cost hours): frame padding must align from the **absolute bit position after the
  per-channel header** (vgmstream `base_size_b` semantics); capturing it before the header loop
  misaligns every frame.

## Outputs (this session)
- `decoded/wav/` + `decoded/mp3/`:
  - 15 single-layer tracks: `ClientFullBuild{1,2}_01EEF63A_000xx.{wav,mp3}` (320 kbps).
  - 32 layer stems: `..._000xx_layer0..7.{wav,mp3}` for the 4 multi-layer files.
  - 4 full mixes: `..._000xx_fullmix.{wav,mp3}` = normalized sum of 8 layers (peak −0.45 dBFS).
  - The 4 previous silent decodes were superseded (deleted).
- Quality pass: all tracks mean_volume −11.8…−22.6 dB, no clipping, real stereo dynamics.

## Remaining open questions
- Tracklist mapping: 15 radio songs + 4 soundtrack pieces ≠ 44 tracklist entries. Tracklist uses
  keys (`stereo_electro_...`), not resource IDs; mapping needs another package resource or
  listening. Community note: `ClientFullBuild0.package` (SP/GP folders) holds ~450+ more
  0x01EEF63A files — user may not have it; DLC EP/GP packages also carry music.
- End-block payload: encrypted loop/index metadata (unresolved, not needed for playback).
- `.snr` voice format (27k+28k files, ~1.4 GB): different header (`05 00 7d 00`), deferred.
- Optional polish: upstream the `sims4_sns` meta to vgmstream (patch saved in tools/).

---

# Session 4 findings (Dec 18 2026): layer semantics verified; duplicates found; fullmix fixed

## User question
Individual layer files "seem mixed into the full" — are the layers really individual, or did the
demux produce copies of the full mix?

## Verification (tools in /tmp/opencode: compare_layers.py, dedup_layers.py)
1. **Granule pairing is correct** — chimera test: mean |derivative| per phase mod 1152 samples.
   A wrong (g0 of song A + g1 of song B) pairing would spike at every block boundary (ratio >>3,
   sharp phase). Measured: control 1.06, all 32 layers 1.09–1.15 → every layer is coherent music.
   vgmstream also reports no granule/PCM warnings on any layer file.
2. **Layers are individual, not full-mix copies**: pairwise full-rate correlations mostly
   0.0–0.9 (never 1.0 except true duplicates below), RMS spread 3.6× across layers, differing
   low/high band profiles.
3. **Layer semantics = nuanced versions of the SAME track** (build-up/intensity variants, not
   isolated instrument stems): RMS rises monotonically l0→l7; adjacent versions share 50–94%
   waveform content; the last/loudest version correlates 0.78–0.92 with the sum. Consistent with
   the community "first layers have 1-2 instruments, building up" + "final version = last layers".
   Practical "final version" of a piece = highest-index (loudest) unique layer.
4. **DUPLICATES**: `1_00004` = 3 unique contents {l0≡l1, l2≡l3≡l4, l5≡l6≡l7}; `2_00007` =
   {l0≡l2, l1≡l3≡l4, l5≡l6≡l7} (corr ≥0.998, 0.3–5% amplitude differences, source frames
   NOT byte-identical → multiple encodings of the same content). `1_00000`/`1_00006`: 8 unique
   (highest pair 0.94, kept).
5. **Fullmix flaw fixed**: summing all 8 layers double/triple-counted duplicate contents.
   Fullmixes regenerated from unique layers only (float sum, peak −0.45 dBFS). Duplicates moved
   to `decoded/dup_layers/` (wav+mp3), MANIFEST.csv rewritten with "most complete version" marks.

## Session 4 outputs
- `decoded/dup_layers/` — 10 duplicate layer files (wav+mp3) moved aside.
- Regenerated `*_fullmix.wav/.mp3` ×4 from unique layers.
- `agents.md`, `README.md` updated; repo pushed (see git log).

---

# Session 5: package content survey (Dec 18 2026)

## What's inside the two .package files (full type census + magic sampling)
Both packages are **effectively 100% audio** — no textures/models/video:

| Type | Content | Build1 | Build2 |
|---|---|---|---|
| `0x01A527DB` | Sim voice/SFX (`.snr`, EAL3 variant; avg 26 KB) | 27,993 · 721.8 MB | 28,471 · 738.1 MB |
| `0x376840D7` | **SCHl/GSTR EA audio containers** (0.3–7.7 MB each) — *not* video as session 1 guessed; magic `53 43 48 6c` + `GSTR`; stock vgmstream fails ("failed opening" — its `ea_schl_abk.c` only knows SCHl inside EA ABK banks; standalone needs a new meta like sims4_sns) | 90 · 230.3 MB | 0 |
| `0x01EEF63A` | music (`.sns`) — extracted ✓ | 9 · 113.4 MB | 10 · 66.6 MB |
| `0xFD04E3BE` | tiny audio config/state blobs (66 B–4.5 KB; readable strings e.g. "AmbienceCameraZoomGCN") | 36,245 · 3.8 MB | 0 |
| XML configs | radio tracklist (`0xC202C770`), **ModalMusicMappings** (`0x1A8506C5`: sound names like `mu_load_loop` → game modes — useful for future track mapping), UIEventModeMappings, ambience event lists, voice prefix/suffix mappings (`vo_actor…`), ObjectModifiers, PropX | ~50 KB total | 0 |

## Missing packages (Resource.cfg lists the full game set)
User's drive has only 2 of ~25: `ClientFullBuild0`, `3..8`, `ClientDeltaBuild0..8`,
`ClipHeader`, `Strings_*`, `thumbnails*`, `UI*`, `magalog*`, `ConsoleTray`.
Community: `ClientFullBuild0` holds ~450+ more `0x01EEF63A` music files → most radio music
(and the 19-vs-44 tracklist gap) lives in packages not present.

---

# Session 6: full game install reachable over LAN (Dec 18 2026)

The complete Sims 4 install lives on a Windows machine on the LAN
(`smb://<windows-pc-ip>/the sims 4/`), already mounted in this user's session via gvfs-smb:

- Shell path: `/run/user/<uid>/gvfs/smb-share:server=<windows-pc-ip>,share=the%20sims%204/`
- Read speed ~5 MB/s over WiFi — fine for DBPF index reads + targeted resource extraction,
  too slow for copying the whole 15 GB install (unnecessary anyway).
- Contents: `Data/Client/` has ALL `ClientFullBuild0..8` + `ClientDeltaBuild0..8` +
  `ClipHeader`, `Strings_ENG_US`, `UI`, `thumbnails*`, `magalog*`; `Delta/EP01..21`,
  `Delta/GP01..13`, `Delta/FP01` per-expansion deltas; 639 `.package` files total.
- Windows guest access is disabled (STATUS_ACCOUNT_DISABLED); the gvfs mount was
  established interactively by the user in the file manager.
- `dbpf_extract.read_index` is plain seek+read (no mmap) → works directly on the gvfs path.

## Music survey over LAN (scan of remote packages, type 0x01EEF63A)
| Package | Resources | Music files | Size |
|---|---|---|---|
| ClientFullBuild0 | 105,457 | **0** (community "450+ music" claim is outdated for this version) | — |
| ClientFullBuild3 | 29,032 | 16 | 326.2 MB |
| ClientFullBuild4 | 28,387 | 23 | 194.2 MB |
| ClientFullBuild5 | 29,127 | 15 | 53.5 MB |
| ClientFullBuild6/7/8 | ~14.6k each | 0 | — |

→ +54 music files (~574 MB) available remotely; combined with the 19 local = 73 resources.

### Delta + remaining-package scan (complete)
- Base deltas `Data/Client/ClientDeltaBuild1..5`: **131 more music files** (18/20/28/39/26,
  ~570 MB); DeltaBuild0/6/7/8: none.
- Expansion deltas: EP01 (1 file, 4.2 MB), EP18 (1 file, 3.4 MB), GP02 (2 files, 8.0 MB);
  all other EP02–21/GP01,03–13/FP01 deltas: none. `EP21/ClientDeltaBuild1.package` is a
  96-byte empty DBPF placeholder (parse "failure" is expected).
- No music in UI/magalog/Strings/ClipHeader/thumbnails*/Simulation* packages.
- Remote `ClientFullBuild1/2` are identical to the local copies (same resource + music counts)
  → nothing new to extract there.
- **Local `ClientFullBuild1/2.package` on the external drive are being deleted by the user**
  (redundant with the SMB copies; frees ~1.9 GB on a 99%-full drive). Keep
  `extracted_music/ClientFullBuild1/2_type_01EEF63A/` (the 19 extracted music `.bin` files) —
  they remain the decode source without needing the packages. After deletion, any re-extraction
  from FullBuild1/2 requires the gvfs SMB mount (Windows machine on + share mounted).
- **Total remote music: 189 files, ~1.16 GB raw ≈ 18 h of decoded audio** (EAL3 ~141 kbps).

## Session 6 run: `remote_run.sh` (in /tmp/opencode, resumable)
1. Stages symlinks with unique names (`EP01_/EP18_/GP02_ClientDeltaBuild0.package` — the
   three share a basename, which would collide in extracted_music subdirs/file names).
2. `extract_music.py` over SMB → raw `.bin` in `/tmp/opencode/remote_music` (root volume;
   external drive too full for 1.16 GB of raw).
3. Per file: `decode_music.sh <bin> <scratch_wav> decoded/mp3` → WAVs are transient
   (deleted after each file), only 320k MP3s persist (WAV for 189 tracks ≈ 9 GB — doesn't
   fit). Raw `.bin` deleted per package after decode (re-extractable over SMB).
   Disk guard aborts below 800 MB free on /.
4. `MANIFEST.csv` extended with the new MP3s (durations estimated from 320k CBR size).
- Not done for this batch (space): per-file dedup of duplicate layer versions and
  "most complete" marking — fullmixes of duplicate-containing pieces would double-count;
  re-run compare/dedup later if any piece sounds off.
- gvfs mount path: `/run/user/<uid>/gvfs/smb-share:server=<windows-pc-ip>,share=the%20sims%204`

### Run notes (resume-safe)
- All 189 resources extracted in run 1 (phase 2 complete). Run 1 was killed by the
  harness at its explicit 600 s timeout (background jobs are stopped by an explicit
  `timeout` parameter — omit it or chunk the work). 103 files decoded before the kill;
  `/tmp/opencode/remote_resume.sh` (idempotent skip-guard) finished the rest + manifest.
- Two special resources:
  - `ClientDeltaBuild4_01EEF63A_00036`: stored size 0 — empty placeholder, nothing to decode.
  - `ClientDeltaBuild3_01EEF63A_00016`: 3 MB, uncompressed (comp=0), header
    `00 00 02 77 00 00 00 2f ...` — vgmstream "failed opening" (sibling files with the
    same shape decode fine; possibly truncated/corrupt in-package or an unknown variant).
    Raw .bin was deleted with its package dir; re-extract from SMB if worth investigating.

### Session 6 final results
- **187/189 remote music resources decoded** (2 special cases above). Library now:
  - `decoded/mp3/`: **372 MP3s, ~21 h of music, ~2.7 GB** = 184 single tracks +
    166 layer stems (22 multi-layer pieces; 18 new × 8 + local 8+3+8+3 unique) +
    22 fullmixes.
  - `decoded/wav/`: original 41 WAVs (new batch kept MP3-only — 189 tracks of WAV ≈ 9 GB).
  - `decoded/dup_layers/`: 20 files (10 duplicate stems wav+mp3 from session-4 dedup;
    the dedup script's mp3 move initially looked in the wav dir — fixed after the fact).
  - `MANIFEST.csv`: 413 rows (41 wav + 372 mp3). Note: fullmixes of the 18 new
    multi-layer pieces sum all 8 layers without duplicate-checking (see open item).
- 18 new multi-layer pieces (8 stems + fullmix each): FullBuild3 ×9, FullBuild4 ×4,
  DeltaBuild3 ×3, DeltaBuild4 ×1, DeltaBuild5 ×1. Local dedup findings suggest some may
  contain duplicate versions — run compare/dedup if any fullmix sounds doubled/muddy.
- User deleted local `ClientFullBuild1/2.package` from the external drive (redundant
  with SMB copies; drive free space 1.8 GB → 7.3 GB). Extracted music `.bin`s kept.
- Root volume after run: ~4.8 GB free (97% full) — the 2.7 GB MP3 library lives there.

### Session 6 wrap-up (user cleanup decisions)
- **Buggy resource verdict**: `ClientDeltaBuild3_01EEF63A_00016` re-extracted fresh from
  SMB — read is byte-complete, but the block chain covers only 49.95% of the resource
  (2893 valid blocks, then ~1.5 MB of zeros; a healthy sibling covers 99.96% + 1.5 KB
  footer). The resource is **truncated inside the game package**; extraction is faithful
  and vgmstream correctly rejects it (no end block). Left as-is per user; forcing a
  decode would yield only ~76 s of a ~150 s piece.
- **All WAVs deleted** (`decoded/wav/` 41 files + `decoded/dup_layers/` incl. the 10
  duplicate stem MP3s — duplicate content is identical to kept layers, nothing lost).
- **MP3 library relocated**: all 372 MP3s + `MANIFEST.csv` (filtered to mp3-only rows)
  moved to `$SIMS4_DIR` (the external drive's sims folder; 2.7 GB, drive now 4.8 GB free).
  Repo `decoded/` removed. `extracted_music/` (raw `.bin` sources for the original 19
  tracks) deleted afterwards as redundant — MP3s are decoded and the source packages
  live on the LAN machine (re-extractable via SMB when it's on). The tracklist files
  (`MusicData_tracklist.xml`, `sims4_music_tracks.csv`, ~12 KB) were kept in `$SIMS4_DIR`.
- Library reorganized in `$SIMS4_DIR`: the 166 layer-stem + 22 fullmix MP3s live in
  `layered/`; the 184 single-track MP3s stay at the top level. `MANIFEST.csv` paths
  updated accordingly (`layered/<file>` rows).

---

# Session 7: web radio player (Dec 18 2026)

User wanted a shareable radio for friends: visit a URL on their web host and it
plays the library shuffled. The layered MP3 set (188 files) was uploaded by the
user to `public_html/simsradio/layered` on their hosting account; the 184 singles
stay local by user's choice.

## What was built — `tools/radio/index.php` (single file, PHP 5.4→8.5 compatible)
- Recursive MP3 scan of the script directory → embedded JSON playlist (rebuilt
  per page load; adding MP3s needs no redeploy).
- Shuffle-forever radio: Fisher-Yates on load, reshuffle at queue end, autoplay
  attempt on page load with a "Tune in" overlay fallback for autoplay-blocked
  browsers; controls (play/next/prev/seek/volume persisted/reshuffle/up-next),
  auto-skip on errors, keyboard shortcuts.
- **Canvas 3D plumbob renderer** (no assets): bipyramid gem with beveled cut
  facets (centroid pushed out 0.18 along normal, 3 sub-triangles per face),
  per-face diffuse+specular from a fixed light, painter-sorted faces with
  translucent backfaces (alpha 0.34), palette deep-teal→emerald→lime matched to
  the Sims 4-era plumbob reference. Background: 18 gems, sizes 16–46 px, random
  directions/speeds/spin/tilt, elastic edge bouncing + rare drift jitter; hero
  gem spins 0.7→2.3 rad/s when playing with pulsing glow ring; title + overlay
  gems; `prefers-reduced-motion` → static frame.
- Bugs found while building: depth sort used a 2-element centroid's `[2]` (NaN →
  broken painter order) — fixed to face-vertex mean z; face-orientation test
  mixed rotated normal with unrotated centroid — fixed to rotated centroid.
  Renderer validated offline by porting the math to Python/PIL and eyeballing
  renders at several spin angles (`/tmp/opencode/gem_check.png`).
- Deployed via scp over SSH (password auth; helper script in /tmp drives ssh/scp
  through a pty since sshpass/expect are absent). PHP lint clean on the server;
  page + embedded JS verified via curl + esprima parse.
- Security: hosting password used only in-session via env var; never written to
  any file, repo, or log. Repo docs keep host/user/domain generic.

### Session 7b: anti-bulk-download hardening (same day)
User didn't want the set trivially downloadable. Key insight: renaming files
alone is useless because the player *embedded the full playlist* in the page.
Implemented three layers:
1. `radio_tool.php setup` moved all 188 MP3s from `public_html/simsradio/layered`
   to `~/radio_audio/<16-hex-token>.mp3` (outside web root) + `library.json`
   token→original map. Old direct URLs now 404; `library.json` unreachable.
2. `index.php` rewritten: no embedded playlist; `?a=next|peek|reshuffle` hand out
   ONE track per request from a server-side per-session shuffle (PHP sessions);
   `?a=stream&t=<token>` serves bytes with proper 200/206 + Content-Range
   (first attempt returned 200 for ranges — PHP needs an explicit
   `HTTP/1.1 206 Partial Content` header; fixed).
3. Per-IP hourly flat-file rate limits: 240 playlist + 400 stream requests.
Verified: page source contains zero `.mp3` strings; next/peek/reshuffle JSON ok;
range requests return 206 with exact byte counts; bad tokens 404.
Gotchas hit: `dirname(__DIR__)` from public_html/<sub>/ is public_html, not home
— needed `dirname(dirname(__DIR__))`; overlay click must resume the already
fetched track, not fetch a new one.
`radio_tool.php add <file>` extends the library without redeploying.

### Session 7c: original filenames + md5 tokens (same day)
User pushed back on the rename-to-token approach: future uploads would produce a
mix of hashed and unhashed files on disk, and they wanted the hash→filename
resolution to live purely inside PHP with nothing exposed. Final design (simpler
than 7b, user's call — md5 without salt):
1. Files keep their **original names** in `~/radio_audio/` (still outside the
   web root — names embed non-guessable DBPF hex keys anyway). Adding a track =
   one file copy; zero bookkeeping.
2. Public token = `md5(filename)` (32 hex). `index.php` re-scans the directory
   per request and builds the token→name map **in memory only** — no
   library.json, no salt file, no mapping anywhere on disk or on the wire.
3. One-shot migration renamed the 188 token-named files back to originals via
   the old library.json, then deleted the map. `radio_tool.php` simplified to
   move-only commands: setup / add / list / remove (remove parks files in
   `~/radio_removed/`).
Trade-off noted to user: unsalted md5 is enumerable by anyone who can guess an
exact filename; acceptable here (hex keys + no public playlist), salt upgrade is
a one-liner in `scan_lib()` if ever wanted.
Verified: PHP lint clean; `?a=next` returns 32-hex tokens; local md5 of every
filename matches the server's `list` output and the API token; stream 200 +
206 exact ranges; old 16-hex tokens and bad tokens → 400; library.json → 404;
add→stream→remove loop proven with a test file (auto-detected, 189→188).

# Session 8: shuffle toggle + seamless layer switching (Dec 20 2026)

Two user-requested player features, both landing on a redesign of the ordering:

1. **Shuffle became a toggle** (off = one-by-one in list order wrapping forever,
   on = random deck; fresh shuffle on press and on deck exhaustion; preference
   persisted in localStorage). User's constraint: the random list must live in
   *browser memory* — "if you save a random list on file it will be accessed by
   2 users". (PHP sessions were actually per-visitor via cookie, but the fix
   taken was cleaner anyway:) **the server is now fully stateless** — session
   code deleted entirely. API shrank to `?a=count` (library size) and
   `?a=track&i=K` (metadata for the K-th file in sorted order, one at a time);
   the browser builds `seq = [0..N-1]` and shuffles/keeps the deck in JS memory.
2. **Layer up/down stepper** (▼ LAYER n ▲ + `[`/`]` keys). RE context that makes
   this valid: the multi-layer files are granule-aligned *stems of the same
   song* (layer 0 sparsest → 7 fullest, fullmix = normalized sum — sessions 3/4).
   Server groups siblings by piece key (`filename` minus `_layerN`/`_fullmix`)
   and returns `siblings:[{layer,token}]` with each track's metadata; duplicates
   removed in session 4 may leave numbering gaps — stepper steps over them.
   Seamless switch mechanics: adjacent layers are pre-fetched as **Blob URLs**
   when a piece starts (`preloadNeighbors`, ±1); on click, the target Blob (or
   a fresh fetch if not ready) loads on the *spare* `<audio>` element, synced to
   the old element's exact `currentTime`, and elements swap on the new element's
   `playing` event — no gap, no re-download. Guards: generation counter for
   rapid clicks, `pendEl`/`curEl` identity checks in every shared event handler,
   muted/volume inherited on switch, paused-switch commits on `loadedmetadata`,
   blobs revoked + refetched per track (`clearBlobs`).
   Verified headlessly: PHP lint; count/track JSON (siblings for piece 00005 =
   layers 1–7, all tokens == local md5 of filenames); sibling stream 200;
   bad index 400; page JS parses (esprima); zero .mp3 in page source; no
   session/`a=next` references left in the file.
   **Bug found by user (same day): layer buttons dead.** Server `siblings`
   excludes the current layer, but `layerStep` indexed the current layer's
   position *within siblings* → always -1 → the `at < 0` guard silently bailed
   on every press (and ▼ always rendered disabled). Fix: client builds a
   combined ordered list `cur.layers` = self + siblings (sorted by layer);
   all stepping/button-state/neighbour-preload logic indexes that. Also:
   blob-preload fetch failure now falls back to switching via the direct
   stream URL instead of silently dropping the queued switch. Verified by
   porting the stepping logic to Python and walking real API data: 0↔7 with
   correct end disabling, neighbours ±1, and the two gap pieces ([0,2,5],
   [0,1,5] — duplicates removed in session 4) step across gaps correctly.
    **Follow-up tweaks (same day, user):** layer fetching made strictly
    on-demand — the ±1 neighbour Blob preloading was removed (it cost ~14 MB
    per layered piece even when untouched); now press → fetch target (old
    layer keeps playing) → swap at the same position when ready; visited
    layers stay Blob-cached until the track changes. Shuffle mode no longer
    persisted — the page always opens with shuffle ON (a stored 'seq' pref
    had made it open off); toggle still works per session.
- Root volume back to ~9 GB free. **The LAN Windows machine is no longer needed** —
  everything extracted is local; SMB would only be required for future work on
  `.snr` voices / SCHl audio or re-extraction from packages not yet mirrored.