<?php
// ---------------------------------------------------------------------------
// SIMS RADIO — self-contained shuffle player for The Sims 4 music library.
// Recursively scans this directory for .mp3 files, shuffles, plays forever.
// Visuals: canvas-rendered 3D plumbob gems (faceted crystal, per-face lighting)
//   - background particle field: random sizes/directions, bouncing off edges
//   - hero plumbob spins faster + glows while music plays
// PHP 5.4+ compatible. No external assets, no libraries.
// ---------------------------------------------------------------------------
$root = __DIR__;
$files = array();
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $f) {
    if ($f->isFile() && strtolower($f->getExtension()) === 'mp3') {
        $files[] = substr($f->getPathname(), strlen($root) + 1);
    }
}
sort($files);

function pretty_name($rel) {
    $base = basename($rel, '.mp3');
    if (preg_match('/_(\d{4,6})_fullmix$/i', $base, $m)) {
        return array('Piece ' . $m[1], 'FULL MIX');
    }
    if (preg_match('/_(\d{4,6})_layer(\d+)$/i', $base, $m)) {
        return array('Piece ' . $m[1], 'LAYER ' . $m[2]);
    }
    if (preg_match('/_(\d{4,6})$/i', $base, $m)) {
        return array('Track ' . $m[1], 'TRACK');
    }
    return array(str_replace('_', ' ', $base), '');
}

$playlist = array();
foreach ($files as $rel) {
    $url = implode('/', array_map('rawurlencode', explode('/', $rel)));
    list($title, $kind) = pretty_name($rel);
    $playlist[] = array('url' => $url, 'title' => $title, 'kind' => $kind);
}
$count = count($playlist);
$json  = json_encode($playlist);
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
    display:inline-block; margin-top:8px; padding:3px 10px; border-radius:20px;
    font-size:10.5px; letter-spacing:1.5px; font-weight:700;
    background:#1d3327; color:var(--acc); border:1px solid #2c5140;
  }
  .badge.fm { background:#3a2f1d; color:var(--acc2); border-color:#5c4a2c; }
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
  <div class="sub">The Sims 4 soundtrack &middot; shuffled forever</div>

  <div class="stage">
    <div class="glow-ring"></div>
    <canvas id="hero" width="216" height="340"></canvas>
  </div>

  <div class="now">
    <div class="title" id="title"><?php echo $count ? '&nbsp;' : 'No music found on server'; ?></div>
    <div><span class="badge hidden" id="badge"></span></div>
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
    <button id="shuffle" title="Reshuffle">&#128256;</button>
  </div>

  <div class="vol">&#128266;<input type="range" id="vol" min="0" max="100" value="80"></div>
  <div class="foot"><?php echo $count; ?> tracks &middot; random order &middot; endless</div>
</div>

<div id="overlay" class="hidden">
  <canvas id="ovgem" width="150" height="250"></canvas>
  <div class="big">Tune in</div>
  <div class="sub" style="color:#8fa1bb">click anywhere to start the radio</div>
</div>

<audio id="audio" preload="auto"></audio>

<script>
(function () {
  var PL = <?php echo $json; ?>;

  /* ================= plumbob gem renderer (canvas 3D) ================= */
  var GEM = (function () {
    // vertices: 0=top apex, 1=bottom apex, 2..5 = equatorial ring (belt above center)
    var VERT = [[0, -1, 0], [0, 1, 0]];
    for (var i = 0; i < 4; i++) {
      var a = i * Math.PI / 2;
      VERT.push([Math.cos(a), -0.14, Math.sin(a)]);
    }
    var FACES = [];   // [i0,i1,i2, isTop, shadeMul]
    var SHADE = [1.06, 0.84, 1.16, 0.92];
    for (var f = 0; f < 4; f++) {
      var j = (f + 1) % 4;
      FACES.push([0, 2 + f, 2 + j, 1, SHADE[f]]);          // crown (top pyramid)
      FACES.push([1, 2 + j, 2 + f, 0, SHADE[(f + 2) % 4]]); // pavilion (bottom)
    }
    // palette: deep teal-green -> emerald -> lime highlight (Sims 4 gem)
    var DEEP = [13, 88, 72], MID = [47, 158, 88], HIGH = [193, 232, 92], SPEC = [236, 255, 240];
    function mix(a, b, t) { return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t, a[2] + (b[2] - a[2]) * t]; }
    function gemColor(diff, spec, isTop, mul) {
      var c = diff < 0.5 ? mix(DEEP, MID, diff * 2) : mix(MID, HIGH, (diff - 0.5) * 2);
      c = [c[0] * mul, c[1] * mul, c[2] * mul];
      if (isTop) c = mix(c, [205, 240, 110], 0.22 * diff);   // lime kiss on crown facets
      if (spec > 0) c = mix(c, SPEC, spec * 0.55);
      return 'rgb(' + (c[0] | 0) + ',' + (c[1] | 0) + ',' + (c[2] | 0) + ')';
    }
    var L = (function () { var l = [-0.45, -0.6, 0.66], n = Math.sqrt(l[0]*l[0]+l[1]*l[1]+l[2]*l[2]); return [l[0]/n, l[1]/n, l[2]/n]; })();

    // draw one gem centered at (cx,cy); w=width px, h=height px
    function draw(ctx, cx, cy, w, h, spin, tilt, alpha, glow) {
      var cs = Math.cos(spin), sn = Math.sin(spin), ct = Math.cos(tilt), st = Math.sin(tilt);
      var R = { x: w / 2, y: h / 2 };
      var proj = [], i;
      for (i = 0; i < VERT.length; i++) {
        var v = VERT[i];
        var x = v[0] * cs - v[2] * sn, z = v[0] * sn + v[2] * cs, y = v[1];
        var y2 = y * ct - z * st, z2 = y * st + z * ct;          // tilt
        var s = 3.4 / (3.4 - z2);                                // perspective
        proj.push([cx + x * s * R.x, cy + y2 * s * R.y, z2]);
      }
      // faces with beveled centroid split (cut-gem look)
      var list = [];
      for (i = 0; i < FACES.length; i++) {
        var fc = FACES[i], a = proj[fc[0]], b = proj[fc[1]], c = proj[fc[2]];
        var vx = VERT[fc[0]], vy = VERT[fc[1]], vz = VERT[fc[2]];
        var mx = (vx[0]+vy[0]+vz[0])/3, my = (vx[1]+vy[1]+vz[1])/3, mz = (vx[2]+vy[2]+vz[2])/3;
        var mn = Math.sqrt(mx*mx+my*my+mz*mz) || 1;
        // rotate centroid same as verts
        var rx = mx*cs - mz*sn, rz0 = mx*sn + mz*cs;
        var ry = my*ct - rz0*st, rz = my*st + rz0*ct;
        var bx = rx + (rx/mn)*0.18, by = ry + (ry/mn)*0.18, bz = rz + (rz/mn)*0.18;
        var bs = 3.4/(3.4-bz);
        var cen = [cx + bx*bs*R.x, cy + by*bs*R.y];
        // normal in rotated space (for lighting + culling)
        var e1 = [vy[0]-vx[0], vy[1]-vx[1], vy[2]-vx[2]], e2 = [vz[0]-vx[0], vz[1]-vx[1], vz[2]-vx[2]];
        var nx = e1[1]*e2[2]-e1[2]*e2[1], ny = e1[2]*e2[0]-e1[0]*e2[2], nz = e1[0]*e2[1]-e1[1]*e2[0];
        var nn = Math.sqrt(nx*nx+ny*ny+nz*nz) || 1; nx/=nn; ny/=nn; nz/=nn;
        var rnx = nx*cs - nz*sn, rnz = nx*sn + nz*cs, rny = ny;
        var rny2 = rny*ct - rnz*st, rnz2 = rny*st + rnz*ct;
        if (rnx*rx + rny2*ry + rnz2*rz < 0) { rnx=-rnx; rny2=-rny2; rnz2=-rnz2; }  // outward
        var diff = Math.max(0, rnx*L[0] + rny2*L[1] + rnz2*L[2]);
        var spec = Math.pow(diff, 9);
        list.push({ p: [a, b, cen, c], z: (a[2] + b[2] + c[2]) / 3, front: rnz2 > 0,
                    col: gemColor(diff, spec, fc[3], fc[4]) });
      }
      list.sort(function (p, q) { return p.z - q.z; });   // far -> near
      if (glow) { ctx.shadowColor = 'rgba(96,232,140,' + (0.55 * alpha) + ')'; ctx.shadowBlur = w * 0.55; }
      for (i = 0; i < list.length; i++) {
        var F = list[i];
        ctx.globalAlpha = alpha * (F.front ? 1 : 0.34);   // crystal backfaces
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
      var w = 16 + Math.random() * 30;                 // 16-46 px wide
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
      var p = P[i], rx = p.w / 2, ry = p.w * 1.05;   // gems are 2.1x taller than wide
      p.x += p.vx * dt; p.y += p.vy * dt; p.spin += p.spinV * dt;
      if (p.x < rx)     { p.x = rx;     p.vx =  Math.abs(p.vx); }
      if (p.x > W - rx) { p.x = W - rx; p.vx = -Math.abs(p.vx); }
      if (p.y < ry)     { p.y = ry;     p.vy =  Math.abs(p.vy); }
      if (p.y > H - ry) { p.y = H - ry; p.vy = -Math.abs(p.vy); }
      if (Math.random() < 0.002) {                     // tiny jitter keeps paths organic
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

  /* ================= radio logic ================= */
  if (!PL.length) return;

  var audio   = document.getElementById('audio'),
      overlay = document.getElementById('overlay'),
      card    = document.getElementById('card'),
      elTitle = document.getElementById('title'),
      elBadge = document.getElementById('badge'),
      elNext  = document.getElementById('next'),
      elSeek  = document.getElementById('seek'),
      elCur   = document.getElementById('cur'),
      elDur   = document.getElementById('dur'),
      btnPlay = document.getElementById('play'),
      order   = [], pos = 0, history = [], started = false, errors = 0, seeking = false;

  function shuffle(a) {
    for (var i = a.length - 1; i > 0; i--) {
      var j = Math.floor(Math.random() * (i + 1)), t = a[i]; a[i] = a[j]; a[j] = t;
    }
    return a;
  }
  function fmt(s) {
    if (!isFinite(s)) return '0:00';
    s = Math.max(0, Math.floor(s));
    return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
  }
  function save() {
    try { localStorage.setItem('simsradio', JSON.stringify({v: audio.volume, m: audio.muted})); } catch (e) {}
  }
  function load() {
    try {
      var s = JSON.parse(localStorage.getItem('simsradio') || '{}');
      if (typeof s.v === 'number') { audio.volume = s.v; document.getElementById('vol').value = Math.round(s.v * 100); }
      if (s.m) audio.muted = true;
    } catch (e) {}
  }

  function showTrack(i) {
    var t = PL[order[i]];
    elTitle.textContent = t.title;
    if (t.kind) {
      elBadge.textContent = t.kind;
      elBadge.className = 'badge' + (t.kind === 'FULL MIX' ? ' fm' : '');
      elBadge.classList.remove('hidden');
    } else {
      elBadge.classList.add('hidden');
    }
    var n = PL[order[(pos + 1) % order.length]];
    elNext.textContent = 'up next: ' + n.title + (n.kind ? ' (' + n.kind.toLowerCase() + ')' : '');
  }

  function playIndex(i) {
    pos = ((i % order.length) + order.length) % order.length;
    audio.src = PL[order[pos]].url;
    var pp = audio.play();
    if (pp && pp['catch']) pp['catch'](function () {});
    showTrack(pos);
    setPlayingUI(true);
  }

  function nextTrack(fromEnd) {
    if (!fromEnd && pos >= 0) history.push(pos);
    pos++;
    if (pos >= order.length) { order = shuffle(order.map(function (_, i) { return i; })); pos = 0; }
    playIndex(pos);
  }

  function prevTrack() {
    if (audio.currentTime > 3) { audio.currentTime = 0; return; }
    if (history.length) { playIndex(history.pop()); return; }
    playIndex(pos - 1 < 0 ? order.length - 1 : pos - 1);
  }

  function setPlayingUI(on) {
    playing = on;
    card.classList.toggle('playing', on);
    btnPlay.innerHTML = on ? '&#10073;&#10073;' : '&#9654;';
  }

  audio.addEventListener('playing', function () { errors = 0; setPlayingUI(true); overlay.classList.add('hidden'); });
  audio.addEventListener('pause',   function () { setPlayingUI(false); });
  audio.addEventListener('ended',   function () { nextTrack(true); });
  audio.addEventListener('error',   function () {
    errors++;
    if (errors < 6) setTimeout(function () { nextTrack(true); }, 1200);
    else { elTitle.textContent = 'Playback error — check server files'; setPlayingUI(false); }
  });
  audio.addEventListener('timeupdate', function () {
    if (seeking || !audio.duration) return;
    elSeek.value = Math.round(audio.currentTime / audio.duration * 1000);
    elCur.textContent = fmt(audio.currentTime);
    elDur.textContent = fmt(audio.duration);
  });
  audio.addEventListener('loadedmetadata', function () { elDur.textContent = fmt(audio.duration); });

  elSeek.addEventListener('input',  function () { seeking = true; });
  elSeek.addEventListener('change', function () {
    if (audio.duration) audio.currentTime = elSeek.value / 1000 * audio.duration;
    seeking = false;
  });
  document.getElementById('vol').addEventListener('input', function () {
    audio.volume = this.value / 100; audio.muted = false; save();
  });
  btnPlay.addEventListener('click', toggle);
  document.getElementById('nextbtn').addEventListener('click', function () { nextTrack(false); });
  document.getElementById('prev').addEventListener('click', prevTrack);
  document.getElementById('shuffle').addEventListener('click', function () {
    order = shuffle(order.map(function (_, i) { return i; })); pos = 0; history = [];
    playIndex(0);
  });
  overlay.addEventListener('click', function () {
    overlay.classList.add('hidden');
    if (!started) { started = true; playIndex(0); } else { audio.play(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.code === 'Space') { e.preventDefault(); toggle(); }
    else if (e.key === 'n' || e.key === 'N') nextTrack(false);
    else if (e.key === 'Backspace') { e.preventDefault(); prevTrack(); }
  });

  function toggle() {
    if (!started) { started = true; overlay.classList.add('hidden'); playIndex(0); return; }
    if (audio.paused) audio.play(); else audio.pause();
  }

  load();
  order = shuffle(PL.map(function (_, i) { return i; }));
  audio.src = PL[order[0]].url;
  showTrack(0);
  var p = audio.play();
  if (p && p.then) p.then(function () { started = true; overlay.classList.add('hidden'); });
  if (p && p['catch']) p['catch'](function () { overlay.classList.remove('hidden'); });
})();
</script>
</body>
</html>