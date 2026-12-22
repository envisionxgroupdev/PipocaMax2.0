/* Neve cristalina e bokeh do tema de Natal: leve, visível e sem bloquear cliques ou players */
(function () {
  var reduced = !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  var speedScale = reduced ? 0.55 : 1;
  var me = document.currentScript, allowToggle = me && me.dataset.toggle === '1';
  var KEY = 'pm_snow_off', off = false;
  try { off = localStorage.getItem(KEY) === '1'; } catch (e) {}

  var cv = null, ctx, W = 0, H = 0, dpr = 1, flakes = [], raf = 0, last = 0, windPhase = 0;

  // Sprite pré-renderizado de floco cristalino de 6 pontas para desenho leve e nítido
  var crystalSprite = null;
  var getCrystalSprite = function () {
    if (crystalSprite) return crystalSprite;
    var s = document.createElement('canvas');
    s.width = 48; s.height = 48;
    var c = s.getContext('2d');
    c.translate(24, 24);
    c.strokeStyle = '#ffffff';
    c.lineWidth = 2.1;
    c.lineCap = 'round';
    for (var i = 0; i < 6; i++) {
      c.save();
      c.rotate((Math.PI / 3) * i);
      c.beginPath();
      c.moveTo(0, 0);
      c.lineTo(0, -19);
      c.moveTo(0, -11);
      c.lineTo(-4.5, -15);
      c.moveTo(0, -11);
      c.lineTo(4.5, -15);
      c.moveTo(0, -6);
      c.lineTo(-3, -8.5);
      c.moveTo(0, -6);
      c.lineTo(3, -8.5);
      c.stroke();
      c.restore();
    }
    c.fillStyle = '#ffffff';
    c.beginPath(); c.arc(0, 0, 2.2, 0, 6.283); c.fill();
    crystalSprite = s;
    return s;
  };

  var count = function () {
    var base = Math.round(Math.min(130, Math.max(48, (innerWidth * innerHeight) / 11500)));
    return reduced ? Math.round(base * 0.72) : base;
  };

  var make = function (top) {
    var rnd = Math.random();
    var layer = rnd < 0.42 ? 0 : (rnd < 0.80 ? 1 : 2);
    var crystal = layer === 2 || (layer === 1 && Math.random() < 0.35);
    var r = layer === 0 ? (Math.random() * 1.4 + 1.1) : (crystal ? (Math.random() * 6 + 6.5) : (Math.random() * 2.2 + 2.0));
    return {
      layer: layer,
      crystal: crystal,
      x: Math.random() * (W || innerWidth),
      y: top ? -18 - Math.random() * 26 : Math.random() * (H || innerHeight),
      r: r,
      vy: (layer === 0 ? 0.45 : (layer === 1 ? 0.82 : 1.15)) + Math.random() * 0.45,
      vx: (layer === 0 ? 0.16 : (layer === 1 ? 0.3 : 0.45)),
      w: Math.random() * 6.283,
      rot: Math.random() * 6.283,
      vrot: (Math.random() - 0.5) * 0.018,
      o: layer === 0 ? (Math.random() * 0.25 + 0.42) : (layer === 1 ? (Math.random() * 0.28 + 0.58) : (Math.random() * 0.22 + 0.72))
    };
  };

  var size = function () {
    dpr = Math.min(window.devicePixelRatio || 1, 2);
    W = innerWidth; H = innerHeight;
    cv.width = W * dpr; cv.height = H * dpr;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    var n = count();
    while (flakes.length < n) flakes.push(make(false));
    flakes.length = n;
  };

  var tick = function (t) {
    raf = requestAnimationFrame(tick);
    var dt = (Math.min(50, t - (last || t)) / 16.7) * speedScale;
    last = t;
    windPhase += 0.004 * dt;
    var gust = reduced ? 0.12 : Math.sin(windPhase) * 0.42;
    var sprite = getCrystalSprite();

    ctx.clearRect(0, 0, W, H);
    for (var i = 0; i < flakes.length; i++) {
      var f = flakes[i];
      f.y += f.vy * dt;
      f.w += (0.012 + f.layer * 0.004) * dt;
      f.x += (Math.sin(f.w) * f.vx + gust * (0.4 + f.layer * 0.35)) * dt;
      f.rot += f.vrot * dt;

      if (f.y > H + 18) { flakes[i] = make(true); continue; }
      if (f.x > W + 18) f.x = -14;
      else if (f.x < -18) f.x = W + 14;

      ctx.globalAlpha = f.o;
      if (f.crystal) {
        var sz = f.r * 1.9;
        ctx.save();
        ctx.translate(f.x, f.y);
        ctx.rotate(f.rot);
        ctx.drawImage(sprite, -sz * 0.5, -sz * 0.5, sz, sz);
        ctx.restore();
      } else {
        if (f.layer === 2) {
          ctx.fillStyle = 'rgba(255,255,255,0.28)';
          ctx.beginPath(); ctx.arc(f.x, f.y, f.r * 2.0, 0, 6.283); ctx.fill();
        }
        ctx.fillStyle = '#ffffff';
        ctx.beginPath(); ctx.arc(f.x, f.y, f.r, 0, 6.283); ctx.fill();
      }
    }
    ctx.globalAlpha = 1;
  };

  var start = function () {
    if (cv) return;
    cv = document.createElement('canvas');
    cv.id = 'xmas-snow';
    cv.setAttribute('aria-hidden', 'true');
    document.body.appendChild(cv);
    ctx = cv.getContext('2d');
    flakes = [];
    size();
    last = 0;
    raf = requestAnimationFrame(tick);
  };

  var stop = function () {
    cancelAnimationFrame(raf);
    raf = 0;
    if (cv) { cv.remove(); cv = null; }
  };

  var go = function () {
    if (!off) start();
    if (allowToggle) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'xmas-snow-btn' + (off ? ' off' : '');
      b.title = off ? 'Ligar a neve' : 'Desligar a neve';
      b.setAttribute('aria-label', b.title);
      b.addEventListener('click', function () {
        off = !off;
        try { localStorage.setItem(KEY, off ? '1' : '0'); } catch (e) {}
        b.classList.toggle('off', off);
        b.title = off ? 'Ligar a neve' : 'Desligar a neve';
        b.setAttribute('aria-label', b.title);
        if (off) stop(); else start();
      });
      document.body.appendChild(b);
    }
    var rt;
    addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { if (cv) size(); }, 200); });
    document.addEventListener('visibilitychange', function () {
      if (!cv) return;
      if (document.hidden) { cancelAnimationFrame(raf); raf = 0; }
      else if (!raf) { last = 0; raf = requestAnimationFrame(tick); }
    });
  };

  var later = function () { (window.requestIdleCallback || function (f) { setTimeout(f, 200); })(go); };
  if (document.readyState === 'complete') later();
  else addEventListener('load', later);
})();
