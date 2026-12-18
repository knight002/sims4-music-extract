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
3. **The playlist is never in the page source.** The player asks the server for
   **one track at a time** (`index.php?a=next`); the server keeps a shuffled
   per-visitor order in a PHP session and reshuffles when exhausted or when the
   library changes. Viewing source or curling the page yields zero track URLs.
4. **Streamed through PHP with Range support** (`index.php?a=stream&t=<32-hex>`):
   200/206 with correct `Content-Range`, so seeking works. Tokens are validated
   against the md5 format and resolved against a fresh directory scan.
5. **Per-IP hourly rate limits** (flat-file buckets in `~/radio_rl/`):
   240 playlist requests and 400 streams per hour by default.

Honest caveats:
- Anyone who *can stream* can record the stream — that's true of every web
  radio. What's blocked: page-source scraping, URL guessing, directory
  listing, and casual scripted grabs. For real gating, put the page behind a
  login/basic-auth at the web server level.
- The md5 is **unsalted**, so anyone who can guess an exact filename could
  compute its token. In practice the names embed non-guessable DBPF hex keys
  (e.g. `ClientDeltaBuild3_01EEF63A_...`), and the playlist leak is closed —
  but if you ever want salted tokens, it's a one-line change in `scan_lib()`
  (`md5($salt . $name)`, salt read from a file outside the web root).

## Player features
- Shuffle-forever radio with server-side order; autoplay attempted on load with
  a "Tune in" overlay fallback for autoplay-blocked browsers.
- Controls: play/pause, next/prev (prev restarts after 3 s, then history), seek,
  volume (persisted), reshuffle, "up next" preview (client keeps a 1-track
  lookahead), auto-skip + retry on errors, keyboard shortcuts (space / N /
  backspace).
- **Canvas 3D plumbob renderer** (no assets, no libraries): faceted bipyramid
  gems with beveled cut facets, per-face diffuse+specular lighting, translucent
  backfaces; background field of 18 bouncing gems (random sizes 16–46 px,
  directions, spins, tilts); hero gem spins ~3× faster with pulsing glow while
  playing; `prefers-reduced-motion` → static render.
- Track naming from the filenames: `*_fullmix` → "Piece N · FULL MIX",
  `*_layerK` → "Piece N · LAYER K", plain → "Track N".

## Requirements
- PHP 5.4+ (written to stay compatible 5.4 → 8.5; uses only sessions, `glob`,
  `json_encode`, `preg_match`).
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
- Visuals: `N` (particle count), particle size/alpha ranges, gem palette
  (`DEEP`/`MID`/`HIGH`/`SPEC`), light direction `L`, bevel `0.18`, facet
  `SHADE` — all in the `<script>` block.
