# Sims Radio — web player

Single-file PHP player for the extracted Sims 4 music library, designed so the
collection can't be trivially bulk-downloaded. Upload `index.php` to a
web-accessible directory, keep the audio **outside** the web root, and open the
URL: it shuffles through everything, forever.

## Anti-bulk-download architecture
1. **Audio lives outside the web root** — `~/radio_audio/<original name>.mp3`.
   Files keep their **original filenames** (adding tracks is just a file copy,
   no bookkeeping, no hashed/plain mix). No static URL to the MP3s exists.
2. **The public side only ever sees `md5(filename)` tokens.** The hash →
   filename resolution happens inside PHP, in memory, per request. There is no
   token map file, no secret salt — nothing on disk or on the wire converts a
   token back to a name.
3. **The playlist is never in the page source, and the server keeps no
   per-visitor state.** The browser fetches the library size once
   (`?a=count`) and holds the play order — sequential or shuffled — **in
   JavaScript memory only**. Track metadata is requested one index at a time
   (`?a=track&i=N`), so two visitors can never share a list and there are no
   session files at all.
4. **Streamed through PHP with Range support** (`index.php?a=stream&t=<32-hex>`):
   200/206 with correct `Content-Range`, so seeking works. Tokens are validated
   against the md5 format and resolved against a fresh directory scan.
5. **Per-IP hourly rate limits** (flat-file buckets in `~/radio_rl/`):
   240 metadata requests and 400 streams per hour by default.

Honest caveats:
- Anyone who *can stream* can record the stream — that's true of every web
  radio. What's blocked: page-source scraping, URL guessing, directory
  listing, and casual scripted grabs. For real gating, put the page behind a
  login/basic-auth at the web server level.
- The md5 is **unsalted**, so anyone who can guess an exact filename could
  compute its token. In practice the names embed non-guessable DBPF hex keys
  (e.g. `ClientDeltaBuild3_01EEF63A_...`), and the playlist leak is closed —
  but if you ever want salted tokens, it's a one-line change in `scan_lib()`.

## Player features
- **Shuffle toggle** (🔀 button, glows when on; preference persisted):
  - **ON** — a fresh shuffled deck is built when shuffle is pressed (and when a
    deck runs out): every track plays exactly once per pass, no repeats within
    a pass, then a new random deck. Next = next card on the random list.
  - **OFF** — one by one in list order (alphabetical), wrapping forever, so
    every track still gets played.
  - The order lives **only in the browser's memory** — no server state, no
    shared files, nothing for two visitors to collide on.
- **Seamless layer switching** (▼ LAYER n ▲ stepper under the title, or `[` /
  `]` keys): multi-layer pieces are time-aligned stems of the same song
  (layer 0 = sparsest … layer 7 = fullest; verified granule-aligned during the
  RE project). The stepper loads the neighbouring layer **as a Blob URL before
  you need it** (adjacent layers are pre-fetched the moment a piece starts),
  then starts it on a second hidden `<audio>` element at *exactly* the current
  playback position and swaps elements the instant it's really playing — no
  gap, no re-download, same moment in the song with different instrumentation.
  Layers present for a piece come from the server's sibling list (duplicates
  removed during extraction may leave gaps in the numbering — the stepper
  steps over them).
- Controls: play/pause, next/prev (prev restarts after 3 s, then history), seek,
  volume (persisted), "up next" preview, auto-skip + retry on errors, keyboard
  shortcuts (space / N / backspace / `[` / `]`).
- **Canvas 3D plumbob renderer** (no assets, no libraries): faceted bipyramid
  gems with beveled cut facets, per-face diffuse+specular lighting, translucent
  backfaces; background field of 18 bouncing gems (random sizes 16–46 px,
  directions, spins, tilts); hero gem spins ~3× faster with pulsing glow while
  playing; `prefers-reduced-motion` → static render.
- Track naming from the filenames: `*_fullmix` → "Piece N · FULL MIX",
  `*_layerK` → "Piece N · LAYER K", plain → "Track N".

## API (all in `index.php`)
- `?a=count` → `{"count": N}`
- `?a=track&i=K` → `{"index", "token", "title", "kind", "layer", "siblings":[{layer, token}...]}`
  for the K-th file in sorted order; `siblings` lists the other layers of the
  same piece (empty for fullmixes/singles).
- `?a=stream&t=<md5>` → audio bytes, Range-capable.

## Requirements
- PHP 5.4+ (written to stay compatible 5.4 → 8.5; uses only `glob`,
  `json_encode`, `preg_match` — no sessions).
- Any web server; PHP must be able to read the audio dir (same user).

## Deployment
```
scp index.php user@host:public_html/simsradio/
scp radio_tool.php user@host:~/
# put the MP3s in ~/radio_audio/ (original names), e.g.:
php radio_tool.php setup /path/to/mp3dir     # or: add <file.mp3> per track
```
`radio_tool.php` (CLI, lives outside the web root, never renames anything):
- `setup [srcdir]` — move `*.mp3` from srcdir into `~/radio_audio/`.
- `add <file.mp3>` — move one track into the library (prints its token).
- `list` — print `md5(filename)  filename` for everything in the library.
- `remove <token|name>` — move a track out to `~/radio_removed/`.

The library is re-scanned on every request, so dropping a file into
`~/radio_audio/` puts it on the air immediately — no redeploy, no map to edit.

## Tuning
- Limits: `LIMIT_NEXT` / `LIMIT_STREAM` constants in `index.php`.
- Layer preloading: `preloadNeighbors()` fetches the ±1 adjacent layers per
  piece; widen the `around` array to preload more (costs bandwidth, gains
  instant jumps to any layer of the piece).
- Visuals: `N` (particle count), particle size/alpha ranges, gem palette
  (`DEEP`/`MID`/`HIGH`/`SPEC`), light direction `L`, bevel `0.18`, facet
  `SHADE` — all in the `<script>` block.
