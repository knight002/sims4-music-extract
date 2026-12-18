# Sims Radio — web player

Single-file PHP player for the extracted Sims 4 music library. Upload `index.php`
to a web-accessible directory that contains your MP3s (in subfolders is fine —
it scans recursively), open the URL, and it shuffles through everything, forever.

## Features
- **Shuffle radio**: random order on load, reshuffles when the queue runs out,
  no repeats within a pass. Autoplay is attempted on page load; a "Tune in"
  overlay appears only if the browser blocks autoplay.
- **Canvas 3D plumbob renderer** (no image assets, no libraries):
  - faceted crystal gem (bipyramid with beveled cut facets, per-face diffuse +
    specular lighting, crystal-like translucent backfaces)
  - background particle field: 18 gems, random sizes (16–46 px), directions,
    spin speeds/directions and tilts; elastic bouncing off all screen edges
    with occasional organic drift jitter
  - hero plumbob spins slowly while idle, ~3× faster with a pulsing glow ring
    while music plays; smaller gems in the title and the start overlay
  - respects `prefers-reduced-motion` (static render, no animation loop)
- Playback controls: play/pause, next/prev (prev restarts the track after 3 s),
  seek bar, volume (persisted in localStorage), reshuffle button, "up next"
  preview, auto-skip on file errors, keyboard shortcuts (space / N / backspace).
- Track naming: `*_fullmix` → "Piece N · FULL MIX", `*_layerK` → "Piece N ·
  LAYER K", plain `*_NNNNN` → "Track N"; anything else falls back to the file name.

## Requirements
- PHP 5.4 or newer (written to stay compatible across 5.4 → 8.5; uses only
  `RecursiveDirectoryIterator`, `json_encode`, `preg_match` — nothing modern).
- A web server that serves `.mp3` files with byte-range support (needed for
  seeking). Any normal nginx/Apache setup qualifies.
- No database, no dependencies, no build step. One file.

## Deployment
```
scp index.php user@host:public_html/simsradio/
```
The playlist is rebuilt from the directory contents on every page load, so
adding/removing MP3s needs no redeploy.

## Tuning
Constants at the top of the `<script>` block: `N = 18` (particle count),
particle size range `16 + Math.random() * 30`, alpha range, gem palette
(`DEEP` / `MID` / `HIGH` / `SPEC` RGB triplets), light direction `L`, and the
bevel amount (`0.18`) and facet shading (`SHADE`) inside `GEM`.