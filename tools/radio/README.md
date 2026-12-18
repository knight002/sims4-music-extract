# Sims Radio — web player

Single-file PHP player for the extracted Sims 4 music library, designed so the
collection can't be trivially bulk-downloaded. Upload `index.php` to a
web-accessible directory, keep the audio **outside** the web root, and open the
URL: it shuffles through everything, forever.

## Anti-bulk-download architecture
1. **Audio lives outside the web root** — `~/radio_audio/<token>.mp3`, where
   `<token>` is a random 64-bit hex name (`radio_tool.php` renames files on
   setup/add). No static URL to the MP3s exists; directory listing and hotlinks
   are moot.
2. **The playlist is never in the page source.** The player asks the server for
   **one track at a time** (`index.php?a=next`); the server keeps a shuffled
   per-visitor order in a PHP session and reshuffles when exhausted. Viewing
   source or curling the page yields zero track URLs.
3. **Streamed through PHP with Range support** (`index.php?a=stream&t=<token>`):
   200/206 with correct `Content-Range`, so seeking works; tokens are validated
   against the 16-hex format and file existence.
4. **Per-IP hourly rate limits** (flat-file buckets in `~/radio_rl/`):
   240 playlist requests and 400 streams per hour by default — looping the API
   to rip the set becomes impractical.

Residual honesty: anyone who *can stream* can record the stream — that's true of
every web radio. The point is that casual downloading (page source, URL
guessing, directory listing, scripted grabs) is blocked. For real gating, put
the page behind a login/basic-auth at the web server level.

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
- Track naming from the original filenames: `*_fullmix` → "Piece N · FULL MIX",
  `*_layerK` → "Piece N · LAYER K", plain → "Track N".

## Requirements
- PHP 5.4+ (written to stay compatible 5.4 → 8.5; uses only sessions,
  `RecursiveDirectoryIterator`-free logic, `json_encode`, `preg_match`).
- Any web server; PHP must be able to read the audio dir (same user).

## Deployment
```
scp index.php user@host:public_html/simsradio/
scp radio_tool.php user@host:~/
ssh user@host 'php ~/radio_tool.php setup'        # move+rename existing MP3s
```
`radio_tool.php` (CLI, lives outside the web root):
- `setup [srcdir]` — move+rename all `*.mp3` from srcdir (default
  `~/public_html/simsradio/layered`) into `~/radio_audio/` with token names,
  writing `library.json` (token → original filename).
- `add <file.mp3>` — add one track.
- `list` — print the token map.

The playlist is rebuilt per request from `library.json`, so adding tracks needs
no redeploy (just `radio_tool.php add`).

## Tuning
- Limits: `LIMIT_NEXT` / `LIMIT_STREAM` constants in `index.php`.
- Visuals: `N` (particle count), particle size/alpha ranges, gem palette
  (`DEEP`/`MID`/`HIGH`/`SPEC`), light direction `L`, bevel `0.18`, facet
  `SHADE` — all in the `<script>` block.