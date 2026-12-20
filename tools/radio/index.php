<?php
// ---------------------------------------------------------------------------
// SIMS RADIO — single-file web player (page + playlist API + streamed audio).
//
// Anti-bulk-download design:
//   * MP3s live OUTSIDE the web root (~/radio_audio/<original name>.mp3) with
//     their original filenames — adding tracks is just a file copy, no
//     bookkeeping. No static URL to them exists.
//   * The public side only ever sees md5(filename) tokens. The hash ->
//     filename resolution happens in PHP memory per request; nothing maps
//     tokens to names on the wire or on disk (no map file, no secret salt).
//   * The playlist is never embedded in the page and the server keeps NO
//     per-visitor state: the browser holds the play order (sequential or
//     shuffled) in memory and asks for one track's metadata at a time
//     (?a=count, ?a=track&i=N), so nothing is ever shared between visitors.
//   * Per-IP hourly rate limits on playlist + stream endpoints.
//   * The stream endpoint serves bytes with HTTP Range support (200/206).
//
// PHP 5.4+ compatible. No dependencies.
// ---------------------------------------------------------------------------

define('LIB_DIR',  dirname(dirname(__DIR__)) . '/radio_audio');   // ~/radio_audio (outside web root)
define('RL_DIR',   dirname(dirname(__DIR__)) . '/radio_rl');
define('LIMIT_NEXT',   240);   // playlist requests / hour / ip
define('LIMIT_STREAM', 400);   // track streams   / hour / ip

$action = isset($_GET['a']) ? $_GET['a'] : '';

// ---------------------------------------------------------------- helpers --
function json_out($arr, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($arr);
    exit;
}

// md5(filename) => original filename, recomputed per request (no stored map)
function scan_lib() {
    $map = array();
    foreach ((array)glob(LIB_DIR . '/*.mp3') as $p) {
        $name = basename($p);
        $map[md5($name)] = $name;
    }
    return $map;
}

function pretty_name($orig) {
    $base = preg_replace('/\.mp3$/i', '', $orig);
    if (preg_match('/_(\d{4,6})_fullmix$/i', $base, $m)) return array('Piece ' . $m[1], 'FULL MIX');
    if (preg_match('/_(\d{4,6})_layer(\d+)$/i', $base, $m)) return array('Piece ' . $m[1], 'LAYER ' . $m[2]);
    if (preg_match('/_(\d{4,6})$/i', $base, $m)) return array('Track ' . $m[1], 'TRACK');
    return array(str_replace('_', ' ', $base), '');
}

function rate_ok($kind, $limit) {
    if (!is_dir(RL_DIR)) @mkdir(RL_DIR, 0755, true);
    if (!is_dir(RL_DIR)) return true;   // cannot track -> allow
    $f = RL_DIR . '/' . substr(md5(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '?'), 0, 16)
         . '.' . $kind . '.' . floor(time() / 3600);
    $n = is_file($f) ? count(file($f)) : 0;
    if ($n >= $limit) return false;
    @file_put_contents($f, date('c') . "\n", FILE_APPEND | LOCK_EX);
    if (mt_rand(1, 300) === 1) {        // opportunistic cleanup of old buckets
        foreach (glob(RL_DIR . '/*.' . $kind . '.*') as $old) {
            if (filemtime($old) < time() - 7200) @unlink($old);
        }
    }
    return true;
}

// piece key = filename without the _layerN / _fullmix suffix (groups siblings)
function piece_key($name) {
    $b = preg_replace('/\.mp3$/i', '', $name);
    return preg_replace('/_(layer\d+|fullmix)$/i', '', $b);
}

function serve_stream($token) {
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) json_out(array('error' => 'bad token'), 400);
    if (!rate_ok('stream', LIMIT_STREAM)) json_out(array('error' => 'rate limit'), 429);
    $map = scan_lib();
    if (!isset($map[$token])) json_out(array('error' => 'not found'), 404);
    $path = LIB_DIR . '/' . $map[$token];   // filename came from our own scan
    if (!is_file($path)) json_out(array('error' => 'not found'), 404);

    $size = filesize($path);
    $start = 0; $end = $size - 1; $partial = false;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        $partial = true;
        if ($m[1] === '') { $start = $size - (int)$m[2]; $end = $size - 1; }
        else { $start = (int)$m[1]; if ($m[2] !== '') $end = min((int)$m[2], $size - 1); }
        if ($start > $end || $start >= $size) {
            header('HTTP/1.1 416 Range Not Satisfiable');
            header("Content-Range: bytes */$size");
            exit;
        }
    }
    $len = $end - $start + 1;
    header('Content-Type: audio/mpeg');
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $len);
    if ($partial) {
        header('HTTP/1.1 206 Partial Content');
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Cache-Control: private, max-age=0');
    header('X-Content-Type-Options: nosniff');
    $fh = fopen($path, 'rb');
    fseek($fh, $start);
    $remaining = $len;
    while ($remaining > 0) {
        $chunk = fread($fh, $remaining > 65536 ? 65536 : $remaining);
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        $remaining -= strlen($chunk);
        flush();
        if (connection_aborted()) break;
    }
    fclose($fh);
    exit;
}

// ------------------------------------------------------------ api actions --
if ($action === 'stream') {
    serve_stream(isset($_GET['t']) ? $_GET['t'] : '');
}

if ($action === 'count') {
    if (!rate_ok('next', LIMIT_NEXT)) json_out(array('error' => 'rate limit'), 429);
    $map = scan_lib();
    json_out(array('count' => count($map)));
}

if ($action === 'track') {
    if (!rate_ok('next', LIMIT_NEXT)) json_out(array('error' => 'rate limit'), 429);
    $map = scan_lib();
    $names = array_values($map);
    sort($names);
    if (!$names) json_out(array('error' => 'library empty'));
    $i = isset($_GET['i']) ? (int)$_GET['i'] : -1;
    if ($i < 0 || $i >= count($names)) json_out(array('error' => 'bad index'), 400);
    $name  = $names[$i];
    $layer = null;
    if (preg_match('/_layer(\d+)\.mp3$/i', $name, $m)) $layer = (int)$m[1];
    $siblings = array();
    if ($layer !== null) {
        // all other layers of the same piece: layer number => token
        $pk = preg_quote(piece_key($name), '/');
        $lmap = array();
        foreach ($names as $other) {
            if ($other !== $name && preg_match('/^' . $pk . '_layer(\d+)\.mp3$/i', $other, $m2)) {
                $lmap[(int)$m2[1]] = md5($other);
            }
        }
        ksort($lmap);
        foreach ($lmap as $ln => $tk) $siblings[] = array('layer' => $ln, 'token' => $tk);
    }
    list($title, $kind) = pretty_name($name);
    json_out(array('index' => $i, 'token' => md5($name), 'title' => $title, 'kind' => $kind,
                   'layer' => $layer, 'siblings' => $siblings));
}

// ------------------------------------------------------------------- page --
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sims Radio</title>
<style>
  :root {
    --bg:#0c1220; --card:#151e30; --ink:#e8eef7; --dim:#8fa1bb;
    --acc:#3ddc84; --acc-deep:#17a34a; --acc2:#f7b45a;
  }
  * { box-sizing:border-box; margin:0; padding:0; }
  html, body { height:100%; }
  body {
    background:radial-gradient(1200px 600px at 50% -10%, #1a2a44 0%, var(--bg) 60%);
    color:var(--ink); font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
    min-height:100vh; display:flex; align-items:center; justify-content:center;
    padding:24px; overflow-x:hidden;
  }
  #bgfield { position:fixed; inset:0; z-index:0; pointer-events:none; }

  .card {
    position:relative; z-index:1;
    width:100%; max-width:460px; background:var(--card); border:1px solid #233149;
    border-radius:20px; padding:32px 28px; box-shadow:0 20px 60px rgba(0,0,0,.55); text-align:center;
  }
  h1 { font-size:25px; letter-spacing:3px; font-weight:800; display:flex; align-items:center; justify-content:center; gap:10px; }
  h1 span { color:var(--acc); }
  h1 canvas { display:inline-block; }
  .sub { color:var(--dim); font-size:13px; margin-top:6px; }

  .stage { height:340px; margin:10px auto 6px; display:flex; align-items:center; justify-content:center; position:relative; }
  #hero { position:relative; z-index:1; }
  .glow-ring {
    position:absolute; width:260px; height:260px; border-radius:50%;
    background:radial-gradient(circle, rgba(61,220,132,.18) 0%, transparent 65%);
    opacity:0; transition:opacity .6s;
  }
  .playing .glow-ring { opacity:1; animation:pulseGlow 2.6s ease-in-out infinite; }
  @keyframes pulseGlow { 0%,100% { transform:scale(1); } 50% { transform:scale(1.12); } }

  .now { min-height:52px; }
  .title { font-size:19px; font-weight:700; }
  .badge {
    display:inline-block; padding:3px 10px; border-radius:20px;
    font-size:10.5px; letter-spacing:1.5px; font-weight:700;
    background:#1d3327; color:var(--acc); border:1px solid #2c5140;
  }
  .badge.fm { background:#3a2f1d; color:var(--acc2); border-color:#5c4a2c; }
  .badgerow { display:flex; align-items:center; justify-content:center; gap:8px; margin-top:8px; min-height:28px; }
  .layerctl {
    display:inline-flex; align-items:center; gap:2px;
    background:#1d3327; border:1px solid #2c5140; border-radius:20px; padding:1px 4px;
  }
  .layerctl .lbtn { width:24px; height:24px; font-size:11px; color:var(--acc); }
  .layerctl .lbtn:hover:not(:disabled) { background:#2c5140; }
  .layerctl .lbtn:disabled { opacity:.3; cursor:default; }
  .llbl { font-size:10.5px; letter-spacing:1.5px; font-weight:700; color:var(--acc); min-width:76px; text-align:center; }
  #shuffle.on { color:var(--acc); background:#16281e; box-shadow:inset 0 0 0 1px #2c5140, 0 0 12px rgba(61,220,132,.25); }
  .next { color:var(--dim); font-size:12px; margin-top:14px; min-height:16px; }

  .seek { width:100%; margin-top:18px; }
  input[type=range] { -webkit-appearance:none; width:100%; height:5px; border-radius:3px; background:#2a3a58; outline:none; }
  input[type=range]::-webkit-slider-thumb { -webkit-appearance:none; width:14px; height:14px; border-radius:50%; background:var(--acc); cursor:pointer; }
  input[type=range]::-moz-range-thumb { width:14px; height:14px; border:none; border-radius:50%; background:var(--acc); cursor:pointer; }
  .times { display:flex; justify-content:space-between; color:var(--dim); font-size:11.5px; margin-top:6px; font-variant-numeric:tabular-nums; }

  .controls { display:flex; align-items:center; justify-content:center; gap:16px; margin-top:18px; }
  button {
    background:none; border:none; color:var(--ink); cursor:pointer; font-size:20px;
    width:46px; height:46px; border-radius:50%; transition:background .15s;
  }
  button:hover { background:#22314d; }
  button.main { width:64px; height:64px; font-size:26px; background:var(--acc); color:#06130b; box-shadow:0 4px 18px rgba(61,220,132,.35); }
  button.main:hover { background:#63e79c; }

  .vol { display:flex; align-items:center; gap:10px; margin-top:20px; color:var(--dim); }
  .vol input { flex:1; }
  .foot { color:#5a6b86; font-size:11px; margin-top:22px; }

  #overlay {
    position:fixed; inset:0; background:rgba(8,12,20,.9); display:flex; flex-direction:column;
    align-items:center; justify-content:center; gap:16px; z-index:10; cursor:pointer;
  }
  #overlay .big { font-size:22px; font-weight:700; letter-spacing:1px; }
  .hidden { display:none !important; }
</style>
</head>
<body>

<canvas id="bgfield"></canvas>

<div class="card" id="card">
  <h1><canvas id="tit1" width="22" height="46"></canvas>SIMS<span>RADIO</span><canvas id="tit2" width="22" height="46"></canvas></h1>
  <div class="sub">The Sims 4 soundtrack &middot; endless radio</div>

  <div class="stage">
    <div class="glow-ring"></div>
    <canvas id="hero" width="216" height="340"></canvas>
  </div>

  <div class="now">
    <div class="title" id="title">connecting&hellip;</div>
    <div class="badgerow">
      <span class="badge hidden" id="badge"></span>
      <span class="layerctl hidden" id="layerctl">
        <button class="lbtn" id="ldown" title="Layer down ([)">&#9662;</button>
        <span class="llbl" id="llbl"></span>
        <button class="lbtn" id="lup" title="Layer up (])">&#9652;</button>
      </span>
    </div>
  </div>
  <div class="next" id="next"></div>

  <div class="seek">
    <input type="range" id="seek" min="0" max="1000" value="0" step="1">
    <div class="times"><span id="cur">0:00</span><span id="dur">0:00</span></div>
  </div>

  <div class="controls">
    <button id="prev" title="Previous (backspace)">&#9198;</button>
    <button class="main" id="play" title="Play/Pause (space)">&#9654;</button>
    <button id="nextbtn" title="Next (N)">&#9197;</button>
    <button id="shuffle" title="Shuffle">&#128256;</button>
  </div>

  <div class="vol">&#128266;<input type="range" id="vol" min="0" max="100" value="80"></div>
  <div class="foot">shuffle on/off &middot; seamless layer switching &middot; endless</div>
</div>

<div id="overlay" class="hidden">
  <canvas id="ovgem" width="150" height="250"></canvas>
  <div class="big">Tune in</div>
  <div class="sub" style="color:#8fa1bb">click anywhere to start the radio</div>
</div>

<audio id="audio" preload="auto"></audio>
<audio id="alt" preload="auto"></audio>

<script>
(function () {
  /* ================= plumbob gem renderer (canvas 3D) ================= */
  var GEM = (function () {
    var VERT = [[0, -1, 0], [0, 1, 0]];
    for (var i = 0; i < 4; i++) {
      var a = i * Math.PI / 2;
      VERT.push([Math.cos(a), -0.14, Math.sin(a)]);
    }
    var FACES = [];
    var SHADE = [1.06, 0.84, 1.16, 0.92];
    for (var f = 0; f < 4; f++) {
      var j = (f + 1) % 4;
      FACES.push([0, 2 + f, 2 + j, 1, SHADE[f]]);
      FACES.push([1, 2 + j, 2 + f, 0, SHADE[(f + 2) % 4]]);
    }
    var DEEP = [13, 88, 72], MID = [47, 158, 88], HIGH = [193, 232, 92], SPEC = [236, 255, 240];
    function mix(a, b, t) { return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t, a[2] + (b[2] - a[2]) * t]; }
    function gemColor(diff, spec, isTop, mul) {
      var c = diff < 0.5 ? mix(DEEP, MID, diff * 2) : mix(MID, HIGH, (diff - 0.5) * 2);
      c = [c[0] * mul, c[1] * mul, c[2] * mul];
      if (isTop) c = mix(c, [205, 240, 110], 0.22 * diff);
      if (spec > 0) c = mix(c, SPEC, spec * 0.55);
      return 'rgb(' + (c[0] | 0) + ',' + (c[1] | 0) + ',' + (c[2] | 0) + ')';
    }
    var L = (function () { var l = [-0.45, -0.6, 0.66], n = Math.sqrt(l[0]*l[0]+l[1]*l[1]+l[2]*l[2]); return [l[0]/n, l[1]/n, l[2]/n]; })();

    function draw(ctx, cx, cy, w, h, spin, tilt, alpha, glow) {
      var cs = Math.cos(spin), sn = Math.sin(spin), ct = Math.cos(tilt), st = Math.sin(tilt);
      var R = { x: w / 2, y: h / 2 };
      var proj = [], i;
      for (i = 0; i < VERT.length; i++) {
        var v = VERT[i];
        var x = v[0] * cs - v[2] * sn, z = v[0] * sn + v[2] * cs, y = v[1];
        var y2 = y * ct - z * st, z2 = y * st + z * ct;
        var s = 3.4 / (3.4 - z2);
        proj.push([cx + x * s * R.x, cy + y2 * s * R.y, z2]);
      }
      var list = [];
      for (i = 0; i < FACES.length; i++) {
        var fc = FACES[i], a = proj[fc[0]], b = proj[fc[1]], c = proj[fc[2]];
        var vx = VERT[fc[0]], vy = VERT[fc[1]], vz = VERT[fc[2]];
        var mx = (vx[0]+vy[0]+vz[0])/3, my = (vx[1]+vy[1]+vz[1])/3, mz = (vx[2]+vy[2]+vz[2])/3;
        var mn = Math.sqrt(mx*mx+my*my+mz*mz) || 1;
        var rx = mx*cs - mz*sn, rz0 = mx*sn + mz*cs;
        var ry = my*ct - rz0*st, rz = my*st + rz0*ct;
        var bs = 3.4/(3.4-rz);
        var cen = [cx + (rx + (rx/mn)*0.18)*bs*R.x, cy + (ry + (ry/mn)*0.18)*bs*R.y];
        var e1 = [vy[0]-vx[0], vy[1]-vx[1], vy[2]-vx[2]], e2 = [vz[0]-vx[0], vz[1]-vx[1], vz[2]-vx[2]];
        var nx = e1[1]*e2[2]-e1[2]*e2[1], ny = e1[2]*e2[0]-e1[0]*e2[2], nz = e1[0]*e2[1]-e1[1]*e2[0];
        var nn = Math.sqrt(nx*nx+ny*ny+nz*nz) || 1; nx/=nn; ny/=nn; nz/=nn;
        var rnx = nx*cs - nz*sn, rnz = nx*sn + nz*cs, rny = ny;
        var rny2 = rny*ct - rnz*st, rnz2 = rny*st + rnz*ct;
        if (rnx*rx + rny2*ry + rnz2*rz < 0) { rnx=-rnx; rny2=-rny2; rnz2=-rnz2; }
        var diff = Math.max(0, rnx*L[0] + rny2*L[1] + rnz2*L[2]);
        var spec = Math.pow(diff, 9);
        list.push({ p: [a, b, cen, c], z: (a[2] + b[2] + c[2]) / 3, front: rnz2 > 0,
                    col: gemColor(diff, spec, fc[3], fc[4]) });
      }
      list.sort(function (p, q) { return p.z - q.z; });
      if (glow) { ctx.shadowColor = 'rgba(96,232,140,' + (0.55 * alpha) + ')'; ctx.shadowBlur = w * 0.55; }
      for (i = 0; i < list.length; i++) {
        var F = list[i];
        ctx.globalAlpha = alpha * (F.front ? 1 : 0.34);
        ctx.fillStyle = F.col;
        ctx.beginPath();
        ctx.moveTo(F.p[0][0], F.p[0][1]);
        ctx.lineTo(F.p[1][0], F.p[1][1]);
        ctx.lineTo(F.p[2][0], F.p[2][1]);
        ctx.closePath(); ctx.fill();
        ctx.beginPath();
        ctx.moveTo(F.p[1][0], F.p[1][1]);
        ctx.lineTo(F.p[3][0], F.p[3][1]);
        ctx.lineTo(F.p[2][0], F.p[2][1]);
        ctx.closePath(); ctx.fill();
        ctx.beginPath();
        ctx.moveTo(F.p[3][0], F.p[3][1]);
        ctx.lineTo(F.p[0][0], F.p[0][1]);
        ctx.lineTo(F.p[2][0], F.p[2][1]);
        ctx.closePath(); ctx.fill();
      }
      ctx.globalAlpha = 1; ctx.shadowBlur = 0;
    }
    return { draw: draw };
  })();

  var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ================= background particle field ================= */
  var bg = document.getElementById('bgfield'), bctx = bg.getContext('2d');
  var P = [], N = 18, dpr = Math.min(window.devicePixelRatio || 1, 2);
  function sizeBg() {
    bg.width = innerWidth * dpr; bg.height = innerHeight * dpr;
    bg.style.width = innerWidth + 'px'; bg.style.height = innerHeight + 'px';
    bctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  }
  function seedParticles() {
    P = [];
    for (var i = 0; i < N; i++) {
      var w = 16 + Math.random() * 30;
      var ang = Math.random() * Math.PI * 2;
      var spd = 18 + Math.random() * 46;
      P.push({
        x: Math.random() * innerWidth, y: Math.random() * innerHeight,
        vx: Math.cos(ang) * spd, vy: Math.sin(ang) * spd,
        w: w, al: 0.10 + Math.random() * 0.18,
        spin: Math.random() * 6.28, spinV: (Math.random() < 0.5 ? -1 : 1) * (0.5 + Math.random() * 1.4),
        tilt: (Math.random() - 0.5) * 0.7
      });
    }
  }
  function stepParticles(dt) {
    var W = innerWidth, H = innerHeight;
    for (var i = 0; i < P.length; i++) {
      var p = P[i], rx = p.w / 2, ry = p.w * 1.05;
      p.x += p.vx * dt; p.y += p.vy * dt; p.spin += p.spinV * dt;
      if (p.x < rx)     { p.x = rx;     p.vx =  Math.abs(p.vx); }
      if (p.x > W - rx) { p.x = W - rx; p.vx = -Math.abs(p.vx); }
      if (p.y < ry)     { p.y = ry;     p.vy =  Math.abs(p.vy); }
      if (p.y > H - ry) { p.y = H - ry; p.vy = -Math.abs(p.vy); }
      if (Math.random() < 0.002) {
        var a = Math.atan2(p.vy, p.vx) + (Math.random() - 0.5) * 0.6, s = Math.hypot(p.vx, p.vy);
        p.vx = Math.cos(a) * s; p.vy = Math.sin(a) * s;
      }
    }
  }
  function drawParticles() {
    bctx.clearRect(0, 0, innerWidth, innerHeight);
    for (var i = 0; i < P.length; i++) {
      var p = P[i];
      GEM.draw(bctx, p.x, p.y, p.w, p.w * 2.1, p.spin, p.tilt, p.al, true);
    }
  }

  /* ================= hero / overlay / title gems ================= */
  var hero = document.getElementById('hero'), hctx = hero.getContext('2d');
  var ov = document.getElementById('ovgem'), octx = ov.getContext('2d');
  var t1 = document.getElementById('tit1'), t1c = t1.getContext('2d');
  var t2 = document.getElementById('tit2'), t2c = t2.getContext('2d');
  [hero, ov, t1, t2].forEach(function (c) {
    c.width *= dpr; c.height *= dpr;
    c.style.width = (c.width / dpr) + 'px'; c.style.height = (c.height / dpr) + 'px';
    c.getContext('2d').setTransform(dpr, 0, 0, dpr, 0, 0);
  });
  var heroSpin = 0, ovSpin = 1.2, tSpin = 0.4, playing = false;

  function drawGems(t) {
    hctx.clearRect(0, 0, 216, 340);
    GEM.draw(hctx, 108, 170 + Math.sin(t * 1.3) * 7, 104, 224, heroSpin, 0.26, 1, true);
    octx.clearRect(0, 0, 150, 250);
    GEM.draw(octx, 75, 125, 62, 138, ovSpin, 0.24, 1, true);
    t1c.clearRect(0, 0, 22, 46);
    GEM.draw(t1c, 11, 23, 17, 40, tSpin, 0.2, 0.95, false);
    t2c.clearRect(0, 0, 22, 46);
    GEM.draw(t2c, 11, 23, 17, 40, -tSpin * 1.3, 0.2, 0.95, false);
  }

  var last = 0;
  function loop(ts) {
    var t = ts / 1000;
    var dt = Math.min(0.05, last ? t - last : 0.016);
    last = t;
    heroSpin += dt * (playing ? 2.3 : 0.7);
    ovSpin   += dt * 1.6;
    tSpin    += dt * 0.9;
    stepParticles(dt);
    drawParticles();
    drawGems(t);
    requestAnimationFrame(loop);
  }

  sizeBg(); seedParticles();
  addEventListener('resize', function () { sizeBg(); seedParticles(); });
  if (reduced) { drawParticles(); drawGems(0); }
  else requestAnimationFrame(loop);

  /* ================= radio logic (stateless API, in-browser ordering) ==== */
  var audio   = document.getElementById('audio'),
      alt     = document.getElementById('alt'),
      overlay = document.getElementById('overlay'),
      card    = document.getElementById('card'),
      elTitle = document.getElementById('title'),
      elBadge = document.getElementById('badge'),
      elCtl   = document.getElementById('layerctl'),
      elLbl   = document.getElementById('llbl'),
      btnDown = document.getElementById('ldown'),
      btnUp   = document.getElementById('lup'),
      elNext  = document.getElementById('next'),
      elSeek  = document.getElementById('seek'),
      elCur   = document.getElementById('cur'),
      elDur   = document.getElementById('dur'),
      btnPlay = document.getElementById('play'),
      btnShuf = document.getElementById('shuffle');

  var COUNT = 0, seq = [], order = [], pos = 0, mode = 'shuffle',
      cur = null, curLayer = null, curEl = audio, pendEl = null, layerGen = 0,
      hist = [], started = false, errors = 0, seeking = false, retryTimer = null,
      info = {}, blobs = {}, blobWait = {};

  function api(params, cb, failcb) {
    fetch('index.php?' + params, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(cb)
      .catch(function () { if (failcb) failcb(); });
  }
  function streamURL(tok) { return 'index.php?a=stream&t=' + tok; }

  function fmt(s) {
    if (!isFinite(s)) return '0:00';
    s = Math.max(0, Math.floor(s));
    return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
  }
  function save() {
    try { localStorage.setItem('simsradio', JSON.stringify({v: curEl.volume, m: curEl.muted})); } catch (e) {}
  }
  function loadPrefs() {
    try {
      var s = JSON.parse(localStorage.getItem('simsradio') || '{}');
      if (typeof s.v === 'number') { curEl.volume = s.v; document.getElementById('vol').value = Math.round(s.v * 100); }
      if (s.m) curEl.muted = true;
      var m = localStorage.getItem('simsradiomode');
      if (m === 'seq' || m === 'shuffle') mode = m;
    } catch (e) {}
  }

  // ---- track metadata: one index at a time, cached for the session ----
  function getinfo(i, cb, silent) {
    if (info[i]) { cb(info[i]); return; }
    api('a=track&i=' + i, function (res) {
      if (res.error) { if (!silent) showErr(res.error); return; }
      info[i] = res;
      cb(res);
    }, function () { if (!silent) showErr('network error'); });
  }

  // ---- ordering: lives ONLY in this browser's memory (no server state) --
  function shuffleArr(a) {
    for (var i = a.length - 1; i > 0; i--) {
      var j = Math.floor(Math.random() * (i + 1)), t = a[i]; a[i] = a[j]; a[j] = t;
    }
    return a;
  }
  function buildSeq() { seq = []; for (var i = 0; i < COUNT; i++) seq.push(i); }
  function rebuildOrder() {
    order = (mode === 'shuffle') ? shuffleArr(seq.slice()) : seq.slice();
    pos = (cur && order.indexOf(cur.index) >= 0) ? order.indexOf(cur.index) : 0;
  }
  function applyModeUI() {
    if (mode === 'shuffle') {
      btnShuf.classList.add('on');
      btnShuf.title = 'Shuffle ON \u2014 random list (click for one-by-one)';
    } else {
      btnShuf.classList.remove('on');
      btnShuf.title = 'Shuffle OFF \u2014 one by one (click for random)';
    }
  }

  function showTrack(inf) {
    curLayer = inf.layer;
    elTitle.textContent = inf.title;
    if (inf.layer != null && inf.siblings && inf.siblings.length) {
      elBadge.classList.add('hidden');
      elCtl.classList.remove('hidden');
      updateLayerCtl();
    } else {
      elCtl.classList.add('hidden');
      if (inf.kind) {
        elBadge.textContent = inf.kind;
        elBadge.className = 'badge' + (inf.kind === 'FULL MIX' ? ' fm' : '');
        elBadge.classList.remove('hidden');
      } else {
        elBadge.classList.add('hidden');
      }
    }
  }
  // full ordered layer list for a piece, INCLUDING the playing track itself
  // (server 'siblings' excludes self — stepping must index the union)
  function buildLayers(inf) {
    var all = [{ layer: inf.layer, token: inf.token }];
    for (var i = 0; i < (inf.siblings || []).length; i++) all.push(inf.siblings[i]);
    all.sort(function (a, b) { return a.layer - b.layer; });
    return all;
  }
  function layerIndexOf(inf, layer) {
    for (var i = 0; i < inf.layers.length; i++) if (inf.layers[i].layer === layer) return i;
    return -1;
  }
  function updateLayerCtl() {
    if (!cur || curLayer == null || !cur.layers) return;
    elLbl.textContent = 'LAYER ' + curLayer;
    var at = layerIndexOf(cur, curLayer);
    btnDown.disabled = at <= 0;
    btnUp.disabled = at >= cur.layers.length - 1;
  }
  function updateNext() {
    if (!order.length) { elNext.textContent = ''; return; }
    var ni = order[(pos + 1) % order.length];
    if (info[ni]) {
      var n = info[ni];
      elNext.textContent = 'up next: ' + n.title + (n.kind ? ' (' + n.kind.toLowerCase() + ')' : '');
    } else {
      elNext.textContent = 'up next: \u2026';
      getinfo(ni, function () { updateNext(); }, true);
    }
  }
  function setPlayingUI(on) {
    playing = on;
    card.classList.toggle('playing', on);
    btnPlay.innerHTML = on ? '&#10073;&#10073;' : '&#9654;';
  }

  // ---- neighbour-layer preloading: fetch sibling layers as Blob URLs the
  //      moment a piece starts, so a layer switch never waits on the network
  function clearBlobs() {
    for (var k in blobs) { try { URL.revokeObjectURL(blobs[k]); } catch (e) {} }
    blobs = {};
    blobWait = {};
  }
  function preloadBlob(tok, cb) {
    if (blobs[tok]) { cb(blobs[tok]); return; }
    if (!blobWait[tok]) {
      blobWait[tok] = [];
      fetch(streamURL(tok)).then(function (r) { return r.blob(); }).then(function (b) {
        var u = URL.createObjectURL(b);
        blobs[tok] = u;
        var ws = blobWait[tok] || [];
        blobWait[tok] = null;
        for (var i = 0; i < ws.length; i++) ws[i](u);
      })['catch'](function () {
        var ws = blobWait[tok] || [];
        blobWait[tok] = null;
        for (var i = 0; i < ws.length; i++) ws[i](streamURL(tok));  // fall back to direct stream
      });
    }
    if (cb) blobWait[tok].push(cb);
  }
  function preloadNeighbors(inf, layer) {
    if (layer == null || !inf.layers || inf.layers.length < 2) return;
    var at = layerIndexOf(inf, layer), around = [at - 1, at + 1];
    for (var k = 0; k < around.length; k++) {
      var s = inf.layers[around[k]];
      if (s) preloadBlob(s.token, function () {});
    }
  }

  // ---- queue playback ----
  function freeEl() { return curEl === audio ? alt : audio; }

  function playCurrent() {
    getinfo(order[pos], function (inf) {
      cur = inf;
      if (inf.layer != null) cur.layers = buildLayers(inf);
      if (pendEl) { pendEl.pause(); pendEl.removeAttribute('src'); pendEl = null; }
      clearBlobs();
      curEl.src = streamURL(inf.token);
      var pp = curEl.play();
      if (pp && pp['catch']) pp['catch'](function () { if (!started) overlay.classList.remove('hidden'); });
      showTrack(inf);
      updateNext();
      setPlayingUI(true);
      preloadNeighbors(inf, inf.layer);
    });
  }

  function advance() {
    if (cur) hist.push(cur.index);
    pos++;
    if (pos >= order.length) {
      if (mode === 'shuffle') order = shuffleArr(seq.slice());   // fresh random deck
      pos = 0;                                                   // seq: wrap, play them all
    }
    playCurrent();
  }

  function prevTrack() {
    if (cur && curEl.currentTime > 3) { curEl.currentTime = 0; return; }
    if (hist.length) {
      var at = order.indexOf(hist.pop());
      pos = at >= 0 ? at : 0;
      playCurrent();
      return;
    }
    pos = pos - 1 < 0 ? order.length - 1 : pos - 1;
    playCurrent();
  }

  // ---- seamless layer switch: load the target layer on the spare element
  //      at exactly the current position; when it is really playing, swap.
  function doLayerSwitch(target) {
    if (pendEl) { pendEl.pause(); pendEl.removeAttribute('src'); pendEl = null; }
    var myGen = ++layerGen;
    var go = function (src) {
      if (myGen !== layerGen) return;
      var el = freeEl();
      pendEl = el;
      var wasPaused = curEl.paused;
      var committed = false;
      var commit = function () {
        if (committed || pendEl !== el || myGen !== layerGen) return;
        committed = true;
        if (!wasPaused) curEl.pause();
        curEl = el;
        pendEl = null;
        curLayer = target.layer;
        started = true;
        overlay.classList.add('hidden');
        updateLayerCtl();
        preloadNeighbors(cur, curLayer);
      };
      el.addEventListener('loadedmetadata', function onMeta() {
        el.removeEventListener('loadedmetadata', onMeta);
        if (pendEl !== el || myGen !== layerGen) return;
        el.currentTime = curEl.currentTime;
        if (wasPaused) { commit(); return; }
        el.volume = curEl.volume;
        el.muted = curEl.muted;
        el.addEventListener('playing', function onPlay() {
          el.removeEventListener('playing', onPlay);
          commit();
        });
        var pp = el.play();
        if (pp && pp['catch']) pp['catch'](function () { if (pendEl === el) pendEl = null; });
      });
      el.src = src;
    };
    if (blobs[target.token]) go(blobs[target.token]);
    else preloadBlob(target.token, go);   // not preloaded yet: fetch, then switch
  }
  function layerStep(delta) {
    if (!cur || curLayer == null || !cur.layers || cur.layers.length < 2) return;
    var at = layerIndexOf(cur, curLayer), t = at + delta;
    if (at < 0 || t < 0 || t >= cur.layers.length) return;
    doLayerSwitch(cur.layers[t]);
  }

  function showErr(msg) {
    elTitle.textContent = msg;
    setPlayingUI(false);
    if (retryTimer) return;
    retryTimer = setTimeout(function () { retryTimer = null; if (order.length) playCurrent(); }, 6000);
  }

  // ---- element events (bound to both players; each acts only as the active one)
  function bindEl(el) {
    el.addEventListener('playing', function () {
      if (el !== curEl) return;
      errors = 0; started = true; setPlayingUI(true); overlay.classList.add('hidden');
    });
    el.addEventListener('pause',   function () { if (el === curEl) setPlayingUI(false); });
    el.addEventListener('ended',   function () { if (el === curEl) advance(); });
    el.addEventListener('error',   function () {
      if (el === pendEl) { pendEl = null; return; }
      if (el !== curEl) return;
      errors++;
      if (errors < 6) setTimeout(advance, 1200);
      else showErr('playback error');
    });
    el.addEventListener('timeupdate', function () {
      if (el !== curEl || seeking || !curEl.duration) return;
      elSeek.value = Math.round(curEl.currentTime / curEl.duration * 1000);
      elCur.textContent = fmt(curEl.currentTime);
      elDur.textContent = fmt(curEl.duration);
    });
    el.addEventListener('loadedmetadata', function () {
      if (el === curEl) elDur.textContent = fmt(curEl.duration);
    });
  }
  bindEl(audio); bindEl(alt);

  // ---- controls ----
  elSeek.addEventListener('input',  function () { seeking = true; });
  elSeek.addEventListener('change', function () {
    if (curEl.duration) curEl.currentTime = elSeek.value / 1000 * curEl.duration;
    seeking = false;
  });
  document.getElementById('vol').addEventListener('input', function () {
    curEl.volume = this.value / 100; curEl.muted = false;
    if (pendEl) pendEl.volume = curEl.volume;
    save();
  });
  btnPlay.addEventListener('click', toggle);
  document.getElementById('nextbtn').addEventListener('click', advance);
  document.getElementById('prev').addEventListener('click', prevTrack);
  btnShuf.addEventListener('click', function () {
    mode = (mode === 'shuffle') ? 'seq' : 'shuffle';
    try { localStorage.setItem('simsradiomode', mode); } catch (e) {}
    applyModeUI();
    rebuildOrder();     // turning shuffle on = fresh random list, right now
    updateNext();
  });
  btnDown.addEventListener('click', function () { layerStep(-1); });
  btnUp.addEventListener('click', function () { layerStep(1); });
  overlay.addEventListener('click', function () {
    overlay.classList.add('hidden');
    toggle();
  });
  document.addEventListener('keydown', function (e) {
    if (e.code === 'Space') { e.preventDefault(); toggle(); }
    else if (e.key === 'n' || e.key === 'N') advance();
    else if (e.key === 'Backspace') { e.preventDefault(); prevTrack(); }
    else if (e.key === '[') layerStep(-1);
    else if (e.key === ']') layerStep(1);
  });

  function toggle() {
    if (!started) {
      started = true; overlay.classList.add('hidden');
      if (cur) { var pp = curEl.play(); if (pp && pp['catch']) pp['catch'](function () {}); }
      else if (order.length) playCurrent();
      return;
    }
    if (curEl.paused) curEl.play(); else curEl.pause();
  }

  // boot: fetch the library size, build the in-memory list, start playing
  loadPrefs();
  applyModeUI();
  api('a=count', function (res) {
    if (!res.count) { showErr(res.error || 'library empty'); return; }
    COUNT = res.count;
    buildSeq();
    rebuildOrder();
    playCurrent();
  }, function () { showErr('network error'); });
})();
</script>
</body>
</html>