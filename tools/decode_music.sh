#!/usr/bin/env bash
# Decode Sims 4 music resources (type 0x01EEF63A .sns/.bin) to WAV + MP3.
#
# Handles both single-stream files and 8-stereo-layer soundtrack files
# (multi-layer files are demuxed into per-layer stems + a normalized full mix).
#
# Usage:
#   decode_music.sh <input_dir_or_file> <wav_outdir> [mp3_outdir] [vgmstream_cli]
#
# Defaults:
#   mp3_outdir      = <wav_outdir>/../mp3
#   vgmstream_cli   = <repo>/tools/vgmstream-cli-sims4 (or $VGMSTREAM_CLI)
#
# Requires: patched vgmstream (see tools/vgmstream-sims4-sns.patch), ffmpeg, python3.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [ $# -lt 2 ]; then
    sed -n '2,13p' "$0"
    exit 1
fi

IN="$1"
WAV_OUT="$2"
MP3_OUT="${3:-$(cd "$WAV_OUT/.." && pwd)/mp3}"
CLI="${4:-${VGMSTREAM_CLI:-$HERE/vgmstream-cli-sims4}}"

if [ ! -x "$CLI" ]; then
    echo "error: vgmstream CLI not found/executable: $CLI" >&2
    echo "       build it (see README.md) or pass the path as 4th argument" >&2
    exit 1
fi

TMP_DEMUX="$(mktemp -d)"
trap 'rm -rf "$TMP_DEMUX"' EXIT

mkdir -p "$WAV_OUT" "$MP3_OUT"

# collect input files
FILES=()
if [ -d "$IN" ]; then
    while IFS= read -r f; do FILES+=("$f"); done < <(find "$IN" -maxdepth 1 -type f \( -name '*.bin' -o -name '*.sns' \) | sort)
else
    FILES+=("$IN")
fi
echo "input files: ${#FILES[@]}"

for f in "${FILES[@]}"; do
    base="$(basename "$f")"
    name="${base%.*}"

    # multi-layer files are re-wrapped as per-layer .sns (no-op for single-layer)
    python3 "$HERE/sns_demux.py" "$f" "$TMP_DEMUX" >/dev/null

    if [ -f "$TMP_DEMUX/${name}_layer0.sns" ]; then
        echo "== $name: 8-layer soundtrack, decoding stems + full mix =="
        inputs=()
        for L in 0 1 2 3 4 5 6 7; do
            "$CLI" -o "$WAV_OUT/${name}_layer${L}.wav" "$TMP_DEMUX/${name}_layer${L}.sns" >/dev/null
            inputs+=("$WAV_OUT/${name}_layer${L}.wav")
        done
        # full mix: sum of 8 layers in float (s16 amix would clip), two-pass:
        # measure raw peak, then scale to -0.45 dBFS. NOTE: use astats, not
        # volumedetect — volumedetect's max_volume clamps at 0 dBFS in some
        # ffmpeg builds and misses the +N dB peaks of an unnormalized sum.
        fg=""
        for ((i=0; i<8; i++)); do fg+="[$i:a]aformat=sample_fmts=fltp[a$i];"; done
        fg+="[a0][a1][a2][a3][a4][a5][a6][a7]amix=inputs=8:normalize=0"
        declare -a amix_in=()
        for x in "${inputs[@]}"; do amix_in+=(-i "$x"); done
        stats=$(ffmpeg -hide_banner "${amix_in[@]}" \
                   -filter_complex "$fg,astats=metadata=0" -f null - 2>&1)
        peak_db=$(printf '%s\n' "$stats" | awk '
            /Peak level dB/ { if (!seen || $NF+0 > max) { max = $NF+0; seen=1 } }
            END { if (seen) printf "%.2f", max }')
        if [ -z "$peak_db" ]; then
            echo "error: peak measurement failed for $name" >&2
            exit 1
        fi
        gain_db=$(python3 -c "print(f'{-0.45 - float('$peak_db'):.2f}')")
        ffmpeg -hide_banner -loglevel error -y "${amix_in[@]}" \
               -filter_complex "$fg,volume=${gain_db}dB" \
               -codec:a pcm_s16le "$WAV_OUT/${name}_fullmix.wav"
        # MP3s for stems + full mix
        ffmpeg -hide_banner -loglevel error -y -i "$WAV_OUT/${name}_fullmix.wav" \
               -codec:a libmp3lame -b:a 320k "$MP3_OUT/${name}_fullmix.mp3"
        for L in 0 1 2 3 4 5 6 7; do
            ffmpeg -hide_banner -loglevel error -y -i "$WAV_OUT/${name}_layer${L}.wav" \
                   -codec:a libmp3lame -b:a 320k "$MP3_OUT/${name}_layer${L}.mp3"
        done
    else
        echo "== $name: single stream =="
        "$CLI" -o "$WAV_OUT/${name}.wav" "$f" >/dev/null
        ffmpeg -hide_banner -loglevel error -y -i "$WAV_OUT/${name}.wav" \
               -codec:a libmp3lame -b:a 320k "$MP3_OUT/${name}.mp3"
    fi
done

echo "done: WAV -> $WAV_OUT, MP3 -> $MP3_OUT"