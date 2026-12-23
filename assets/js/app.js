/* Pipoca Max — scripts do site */
(function () {
  'use strict';
  var PM = window.PM || { base: '', csrf: '' };
  var $ = function (s, c) { return (c || document).querySelector(s); };
  var $$ = function (s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); };
  var api = function (path) { return PM.base + '/api.php?' + path; };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function toast(msg) {
    var t = document.createElement('div');
    t.className = 'toast';
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 2600);
  }

  function post(action, data) {
    var fd = new FormData();
    fd.append('_csrf', PM.csrf);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(api('action=' + action), { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); });
  }

  /* Imagem quebrada -> imagem padrão */
  document.addEventListener('error', function (ev) {
    var t = ev.target;
    if (t && t.tagName === 'IMG' && !t.dataset.fb && t.closest('.card, .ep-thumb, .suggest, .detail-inner')) {
      t.dataset.fb = '1';
      t.src = PM.base + '/assets/img/placeholder.svg';
    }
  }, true);

  /* ---------- Topo ---------- */
  var topbar = $('#topbar');
  var scrollTick = false;
  function onScroll() {
    if (scrollTick) return;
    scrollTick = true;
    requestAnimationFrame(function () { scrollTick = false; if (topbar) topbar.classList.toggle('scrolled', window.scrollY > 30); });
  }
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  /* ---------- Busca com sugestões ---------- */
  var search = $('.search');
  if (search) {
    var input = $('input', search);
    var box = null, timer = null, hl = -1;
    $('.search-toggle', search).addEventListener('click', function () {
      if (search.classList.contains('open') && input.value.trim()) { search.submit(); return; }
      search.classList.toggle('open');
      if (search.classList.contains('open')) input.focus();
    });
    input.addEventListener('blur', function () {
      setTimeout(function () {
        if (!input.value) search.classList.remove('open');
        if (box) { box.remove(); box = null; }
      }, 200);
    });
    input.addEventListener('input', function () {
      clearTimeout(timer);
      var q = input.value.trim();
      if (q.length < 2) { if (box) { box.remove(); box = null; } return; }
      timer = setTimeout(function () {
        fetch(api('action=suggest&q=' + encodeURIComponent(q))).then(function (r) { return r.json(); }).then(function (j) {
          if (!box) { box = document.createElement('div'); box.className = 'suggest'; search.appendChild(box); }
          hl = -1;
          box.innerHTML = (j.results || []).map(function (r) {
            return '<a href="' + esc(r.url) + '"><img src="' + esc(r.poster) + '" alt=""><div><b>' + esc(r.title) + '</b><small>' + esc(r.type) + (r.year ? ' • ' + esc(r.year) : '') + '</small></div></a>';
          }).join('') || '<a href="#" onclick="return false"><div><small>Nada encontrado</small></div></a>';
        }).catch(function () {});
      }, 220);
    });
    input.addEventListener('keydown', function (ev) {
      if (!box) return;
      var links = $$('a', box);
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        ev.preventDefault();
        hl = (hl + (ev.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length;
        links.forEach(function (a, i) { a.classList.toggle('hl', i === hl); });
      } else if (ev.key === 'Enter' && hl >= 0 && links[hl]) {
        ev.preventDefault();
        location.href = links[hl].href;
      }
    });
  }

  /* ---------- Menu do usuário ---------- */
  var um = $('.usermenu');
  if (um) {
    $('.avatar', um).addEventListener('click', function (ev) { ev.stopPropagation(); um.classList.toggle('open'); });
    document.addEventListener('click', function () { um.classList.remove('open'); });
  }

  /* ---------- Avisos (banners) ---------- */
  (function () {
    var LS = function (k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } };
    var SS = function (k, v) { try { if (v === undefined) return sessionStorage.getItem(k); sessionStorage.setItem(k, v); } catch (e) { return null; } };
    var hit = function (id, t) { try { var d = new FormData(); d.append('a', id); d.append('t', t); navigator.sendBeacon ? navigator.sendBeacon(PM.base + '/api.php?action=ann_hit', d) : fetch(PM.base + '/api.php?action=ann_hit', { method: 'POST', body: d }); } catch (e) {} };
    var fitBottom = function () {
      var b = $('.ann-bottom');
      document.body.classList.toggle('ann-has-bottom', !!b);
      if (b) document.documentElement.style.setProperty('--ann-b', b.offsetHeight + 'px');
    };
    $$('[data-ann]').forEach(function (el) {
      var id = el.dataset.ann, pos = el.dataset.pos;
      if (LS('pm_ann_x:' + id)) { el.remove(); return; }
      if (pos === 'popup') {
        var f = el.dataset.freq;
        if ((f === 'once' && LS('pm_ann_seen:' + id)) || (f === 'session' && SS('pm_ann_seen:' + id))) { el.remove(); return; }
        setTimeout(function () {
          el.hidden = false; hit(id, 'view');
          LS('pm_ann_seen:' + id, '1'); SS('pm_ann_seen:' + id, '1');
          var x = $('[data-ann-close]', el); if (x) x.focus();
        }, Math.max(0, +el.dataset.delay || 0) * 1000);
        el.addEventListener('click', function (e) { if (e.target === el && $('[data-ann-close]', el)) close(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !el.hidden && $('[data-ann-close]', el)) close(); });
      } else {
        hit(id, 'view');
      }
      function close() {
        if (pos !== 'popup') LS('pm_ann_x:' + id, '1');
        el.remove();
        if (pos === 'top') document.documentElement.style.setProperty('--ann', '0px');
        fitBottom();
      }
      var x = $('[data-ann-close]', el); if (x) x.addEventListener('click', close);
      var c = $('[data-ann-click]', el); if (c) c.addEventListener('click', function () { hit(id, 'click'); if (pos === 'popup') el.remove(); });
    });
    fitBottom();
    var t = $('.ann-top');
    if (t) window.addEventListener('resize', function () { if (document.body.contains(t)) document.documentElement.style.setProperty('--ann', t.offsetHeight + 'px'); });
  })();

  /* ---------- Sininho ---------- */
  var bell = $('.bell');
  if (bell) {
    var last = +bell.dataset.last, guest = +bell.dataset.seen < 0, seen;
    try { seen = guest ? +(localStorage.getItem('pm_notif_seen') || 0) : +bell.dataset.seen; } catch (e) { seen = 0; }
    var unread = $$('.bell-list li', bell).filter(function (li) { return +li.dataset.id > seen; });
    unread.forEach(function (li) { li.classList.add('new'); });
    var cnt = $('.bell-count', bell);
    if (unread.length) { cnt.textContent = unread.length > 9 ? '9+' : unread.length; cnt.hidden = false; }
    $('.bell-btn', bell).addEventListener('click', function (ev) {
      ev.stopPropagation();
      if (um) um.classList.remove('open');
      bell.classList.toggle('open');
      if (bell.classList.contains('open') && last > seen) {
        seen = last; cnt.hidden = true;
        if (guest) { try { localStorage.setItem('pm_notif_seen', last); } catch (e) {} }
        else post('notif_seen', { id: last });
      }
    });
    $('.bell-drop', bell).addEventListener('click', function (ev) { ev.stopPropagation(); });
    document.addEventListener('click', function () { bell.classList.remove('open'); });
    if (um) $('.avatar', um).addEventListener('click', function () { bell.classList.remove('open'); });
  }

  /* ---------- Fileiras ---------- */
  var showImg = function (im) {
    if (!im.dataset.src) return;
    if (im.dataset.srcset) im.srcset = im.dataset.srcset;
    im.src = im.dataset.src;
    im.removeAttribute('data-src'); im.removeAttribute('data-srcset'); im.classList.remove('lz');
  };
  var loadRow = function (track) { $$('img.lz', track).forEach(showImg); };
  // Telas largas: mostra logo os cartões que já cabem na tela (leitura única, sem travar)
  var fillRow = function (t) {
    var lim = t.clientWidth * 1.3;
    $$('img.lz', t).filter(function (im) { return im.closest('.card').offsetLeft < lim; }).forEach(showImg);
  };
  if ('IntersectionObserver' in window) {
    var rowIO = new IntersectionObserver(function (ents) {
      ents.forEach(function (en) { if (en.isIntersecting) { rowIO.unobserve(en.target); fillRow(en.target); } });
    }, { rootMargin: '300px 0px' });
    $$('.row-track').forEach(function (t) { if ($('img.lz', t)) rowIO.observe(t); });
  } else {
    $$('.row-track').forEach(loadRow);
  }
  $$('.row-wrap').forEach(function (w) {
    var track = $('.row-track', w);
    var once = function () { loadRow(track); track.removeEventListener('scroll', once); w.removeEventListener('mouseenter', once); };
    track.addEventListener('scroll', once, { passive: true });
    w.addEventListener('mouseenter', once);
    track.addEventListener('touchstart', once, { passive: true });
    $$('.row-nav', w).forEach(function (b) {
      b.addEventListener('click', function () {
        var dir = b.classList.contains('next') ? 1 : -1;
        track.scrollBy({ left: dir * track.clientWidth * 0.85, behavior: 'smooth' });
      });
    });
  });

  /* ---------- Destaques (hero) ---------- */
  var hero = $('[data-hero]');
  if (hero) {
    var slides = $$('.hero-slide', hero), dots = $$('.hero-dots button', hero), cur = 0, iv;
    var loadBg = function (k) {
      var bg = slides[k] && slides[k].querySelector('.hero-bg[data-bg]');
      if (bg) { bg.setAttribute('style', bg.getAttribute('data-bg')); bg.removeAttribute('data-bg'); }
    };
    setTimeout(function () { loadBg(1); }, 4000); // adianta o próximo depois que a página carregou
    var go = function (i) {
      slides[cur].classList.remove('active'); if (dots[cur]) dots[cur].classList.remove('active');
      cur = (i + slides.length) % slides.length;
      loadBg(cur); loadBg((cur + 1) % slides.length);
      slides[cur].classList.add('active'); if (dots[cur]) dots[cur].classList.add('active');
    };
    var start = function () { clearInterval(iv); if (slides.length > 1) iv = setInterval(function () { go(cur + 1); }, 8000); };
    dots.forEach(function (d) { d.addEventListener('click', function () { go(+d.dataset.go); start(); }); });
    start();
  }

  /* ---------- Player ---------- */
  var hlsLoading = null;
  function loadHls() {
    if (window.Hls) return Promise.resolve(window.Hls);
    if (!hlsLoading) {
      hlsLoading = new Promise(function (res, rej) {
        var s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/hls.js@1.5.17/dist/hls.min.js';
        s.onload = function () { res(window.Hls); };
        s.onerror = rej;
        document.head.appendChild(s);
      });
    }
    return hlsLoading;
  }

  /* ----- Player próprio (Video.js): só para players do tipo "Player próprio" ----- */
  var pmpLoading = null;
  function loadPmPlayer() {
    if (window.PMPlayer) return Promise.resolve(window.PMPlayer);
    if (!pmpLoading) {
      pmpLoading = new Promise(function (res, rej) {
        var s = document.createElement('script');
        s.src = PM.base + '/assets/js/pmplayer.js?v=' + (PM.vjs && PM.vjs.v || '1');
        s.onload = function () { window.PMPlayer ? res(window.PMPlayer) : rej(); };
        s.onerror = rej;
        document.head.appendChild(s);
      });
      pmpLoading.catch(function () { pmpLoading = null; });
    }
    return pmpLoading;
  }

  /* ---------- Pré-roll VAST ---------- */
  var vastSeenContent = {};
  function vastContentKey(box) {
    var host = box && box.closest && box.closest('[data-cid]');
    var cid = host ? host.dataset.cid : '';
    return cid ? (cid + (location.hash || '')) : (location.pathname + location.search);
  }
  function vastCanRun(box, p) {
    var cfg = PM.vast;
    if (!cfg || (!cfg.url && !cfg.banner) || !p || p.maint === 1 || !/^https?:\/\//i.test(p.url || '')) return false;
    if (cfg.mode === 'banner' && !cfg.banner) return false;
    if (box && box.hasAttribute('data-channel') && !cfg.tv) return false;
    if (PM.vastPreview) return true;
    var f = cfg.freq || 'once_content';
    if (f === 'always') return true;
    if (f === 'once_content') {
      var k = vastContentKey(box);
      if (vastSeenContent[k]) return false;
      try { if (sessionStorage.getItem('pm_vast_c:' + k)) return false; } catch (e) {}
      return true;
    }
    var mins = parseInt(f, 10) || 0;
    if (mins > 0) {
      try {
        var last = +(sessionStorage.getItem('pm_vast_ts') || 0);
        if (last && Date.now() - last < mins * 60000) return false;
      } catch (e) {}
    }
    return true;
  }
  function vastMarkSeen(box) {
    var k = vastContentKey(box);
    vastSeenContent[k] = 1;
    try {
      sessionStorage.setItem('pm_vast_c:' + k, '1');
      sessionStorage.setItem('pm_vast_ts', String(Date.now()));
    } catch (e) {}
  }
  function vastFire(urls, code) {
    (urls || []).forEach(function (u) {
      if (!u) return;
      if (code != null) u = u.replace(/\[ERRORCODE\]|%5BERRORCODE%5D/gi, String(code));
      try {
        var img = new Image();
        img.referrerPolicy = 'no-referrer-when-downgrade';
        img.src = u;
      } catch (e) {}
    });
  }
  function vastTimeSec(str) {
    if (!str) return 0;
    str = String(str).trim();
    var p = str.split(':');
    if (p.length === 3) return (+p[0] || 0) * 3600 + (+p[1] || 0) * 60 + (parseFloat(p[2]) || 0);
    return parseFloat(str) || 0;
  }
  function vastPickMedia(files) {
    var probe = document.createElement('video');
    var prefW = window.innerWidth <= 700 ? 480 : 720;
    var list = files.filter(function (m) {
      if (!m.url || (m.delivery && m.delivery !== 'progressive')) return false;
      if (!/^video\/(mp4|webm|ogg)/i.test(m.type)) return false;
      return !probe.canPlayType || probe.canPlayType(m.type) !== '';
    });
    list.sort(function (a, b) {
      var aMp4 = /mp4/i.test(a.type) ? 0 : 1, bMp4 = /mp4/i.test(b.type) ? 0 : 1;
      if (aMp4 !== bMp4) return aMp4 - bMp4;
      var aDiff = Math.abs((a.h || 720) - prefW), bDiff = Math.abs((b.h || 720) - prefW);
      return aDiff - bDiff;
    });
    return list[0] || null;
  }
  function vastTextList(parent, selector) {
    return $$(selector, parent).map(function (el) { return (el.textContent || '').trim(); }).filter(Boolean);
  }
  function vastLoad(url, depth, bag) {
    bag = bag || { impressions: [], errors: [], tracks: {}, clickTracks: [] };
    if (depth > 3) return Promise.resolve(null);
    var reqUrl = url.replace(/\[(TIMESTAMP|CACHEBUSTER|RANDOM)\]|\{(timestamp|cachebuster|random)\}/gi, function () { return String(Date.now()); });
    var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    var tid = ctrl ? setTimeout(function () { ctrl.abort(); }, 4500) : 0;
    var opts = ctrl ? { signal: ctrl.signal, credentials: 'include' } : { credentials: 'include' };
    return fetch(reqUrl, opts).catch(function () {
      var opts2 = ctrl ? { signal: ctrl.signal } : {};
      return fetch(reqUrl, opts2);
    }).then(function (r) {
      clearTimeout(tid);
      if (!r.ok) throw new Error('http');
      return r.text();
    }).then(function (xml) {
      var doc = new DOMParser().parseFromString(xml, 'text/xml');
      if (!doc || $('parsererror', doc)) throw new Error('xml');
      vastTextList(doc, 'VAST > Error').forEach(function (u) { bag.errors.push(u); });
      var ads = $$('VAST > Ad', doc);
      var pickNext = function (idx) {
        if (idx >= ads.length) { vastFire(bag.errors, 303); return null; }
        var ad = ads[idx];
        var wr = $('Wrapper', ad);
        if (wr) {
          var wBag = {
            impressions: bag.impressions.concat(vastTextList(wr, 'Impression')),
            errors: bag.errors.concat(vastTextList(wr, 'Error')),
            tracks: Object.assign({}, bag.tracks),
            clickTracks: bag.clickTracks.concat(vastTextList(wr, 'VideoClicks > ClickTracking'))
          };
          $$('TrackingEvents > Tracking', wr).forEach(function (t) {
            var ev = t.getAttribute('event'), u = (t.textContent || '').trim();
            if (ev && u) { (wBag.tracks[ev] = wBag.tracks[ev] || []).push(u); }
          });
          var nextUri = vastTextList(wr, 'VASTAdTagURI')[0];
          if (!nextUri) return pickNext(idx + 1);
          return vastLoad(nextUri, depth + 1, wBag).then(function (res) { return res || pickNext(idx + 1); });
        }
        var inl = $('InLine', ad);
        if (!inl) return pickNext(idx + 1);
        var lin = $('Linear', inl);
        if (!lin) return pickNext(idx + 1);
        var files = $$('MediaFiles > MediaFile', lin).map(function (m) {
          return {
            url: (m.textContent || '').trim(),
            type: (m.getAttribute('type') || '').trim(),
            delivery: (m.getAttribute('delivery') || '').trim(),
            h: parseInt(m.getAttribute('height') || '0', 10) || 0
          };
        });
        var media = vastPickMedia(files);
        if (!media) return pickNext(idx + 1);
        var tracks = {};
        Object.keys(bag.tracks).forEach(function (k) { tracks[k] = bag.tracks[k].slice(); });
        $$('TrackingEvents > Tracking', lin).forEach(function (t) {
          var ev = t.getAttribute('event'), u = (t.textContent || '').trim();
          if (ev && u) { (tracks[ev] = tracks[ev] || []).push(u); }
        });
        var dur = vastTimeSec(vastTextList(lin, 'Duration')[0]);
        var skipRaw = lin.getAttribute('skipoffset') || '';
        var tagSkip = 0;
        if (/%$/.test(skipRaw) && dur > 0) tagSkip = Math.round((parseFloat(skipRaw) / 100) * dur);
        else tagSkip = Math.round(vastTimeSec(skipRaw));
        return {
          media: media,
          duration: dur,
          tagSkip: tagSkip,
          impressions: bag.impressions.concat(vastTextList(inl, 'Impression')),
          errors: bag.errors.concat(vastTextList(inl, 'Error')),
          tracks: tracks,
          clickThrough: vastTextList(lin, 'VideoClicks > ClickThrough')[0] || '',
          clickTracks: bag.clickTracks.concat(vastTextList(lin, 'VideoClicks > ClickTracking'))
        };
      };
      return pickNext(0);
    }).catch(function () {
      clearTimeout(tid);
      vastFire(bag.errors, 301);
      return null;
    });
  }
  function runVastThen(box, tok, startReal) {
    var cfg = PM.vast;
    var aborted = false, vid = null, nTimer = null, stallTimer = null, bTimer = null;
    var cleanup = function () {
      aborted = true;
      clearInterval(nTimer); clearTimeout(stallTimer); clearInterval(bTimer);
      if (vid) {
        try { vid.pause(); vid.removeAttribute('src'); vid.load(); } catch (e) {}
        vid = null;
      }
    };
    box._vastAbort = cleanup;
    var finish = function () {
      if (aborted || box._playToken !== tok) return;
      cleanup();
      if (box._vastAbort === cleanup) box._vastAbort = null;
      startReal();
    };

    var preferBanner = cfg.mode === 'banner' || !cfg.url;
    if (cfg.mode === 'alternate' && cfg.url && cfg.banner) {
      var altFlag = 0;
      try { altFlag = +(sessionStorage.getItem('pm_vast_alt') || 0); sessionStorage.setItem('pm_vast_alt', altFlag ? '0' : '1'); } catch (e) {}
      preferBanner = altFlag === 1;
    }

    var wrap = document.createElement('div');
    wrap.className = 'pm-vast';
    if (cfg.color && /^#[0-9a-f]{3,8}$/i.test(cfg.color)) wrap.style.setProperty('--vast-red', cfg.color);
    var appendBg = function () {
      if (!box.dataset.poster) return;
      var bg = document.createElement('div');
      bg.className = 'pm-vast-bg';
      bg.style.backgroundImage = "url('" + box.dataset.poster.replace(/'/g, '%27') + "')";
      wrap.appendChild(bg);
    };
    appendBg();
    var nSec = Math.max(0, +cfg.noticeSec || 0);
    if (nSec > 0) {
      var card = document.createElement('div');
      card.className = 'pm-vast-notice';
      card.innerHTML = '<span class="pm-vast-pill">Publicidade</span>'
        + '<h3>Um anúncio rápido antes do player</h3>'
        + '<p>' + esc(cfg.noticeText || 'Para manter o site gratuito, você verá um breve anúncio antes do vídeo.') + '</p>'
        + '<div class="pm-vast-nmeta">Iniciando em <b data-vast-ncount>' + nSec + '</b>s…</div>'
        + '<div class="pm-vast-nbar"><i style="animation-duration:' + nSec + 's"></i></div>';
      wrap.appendChild(card);
      box.innerHTML = '';
      box.appendChild(wrap);
      var rem = nSec, nEl = $('[data-vast-ncount]', card);
      nTimer = setInterval(function () {
        rem -= 1;
        if (nEl && rem >= 0) nEl.textContent = String(rem);
        if (rem <= 0) clearInterval(nTimer);
      }, 1000);
    } else {
      box.innerHTML = '<div class="player-msg"><div class="spinner"></div></div>';
    }

    var showBannerAd = function () {
      if (aborted || box._playToken !== tok || !cfg.banner) { finish(); return; }
      vastMarkSeen(box);
      wrap.innerHTML = '';
      appendBg();
      var waitSec = cfg.skip > 0 ? cfg.skip : 5;
      var stage = document.createElement('div');
      stage.className = 'pm-vast-banner-box';
      var fr = document.createElement('iframe');
      fr.className = 'pm-vast-banner-frame';
      fr.setAttribute('scrolling', 'no');
      fr.setAttribute('title', 'Anúncio');
      fr.srcdoc = '<!doctype html><html><head><meta charset="utf-8"><base target="_blank"><style>'
        + 'html,body{margin:0;padding:0;width:100%;height:100%;background:transparent;display:flex;align-items:center;justify-content:center;overflow:hidden;color:#fff;font-family:system-ui,sans-serif;text-align:center}'
        + 'img{max-width:100%;max-height:100%;height:auto;display:block}iframe{max-width:100%;border:0}a{display:inline-flex;align-items:center;justify-content:center;max-width:100%;max-height:100%}'
        + '</style></head><body>' + cfg.banner + '</body></html>';
      stage.appendChild(fr);
      wrap.appendChild(stage);

      var top = document.createElement('div');
      top.className = 'pm-vast-top';
      top.innerHTML = '<div class="pm-vast-info"><span class="pm-vast-pill">Anúncio</span><span class="pm-vast-timer" data-vt>O vídeo libera em ' + waitSec + 's</span></div>';
      wrap.appendChild(top);

      var bot = document.createElement('div');
      bot.className = 'pm-vast-bottom';
      bot.innerHTML = '<span class="pm-vast-hint">Conteúdo gratuito mantido por anúncios</span>'
        + '<button type="button" class="pm-vast-btn pm-vast-skip" data-vskip disabled>Pular em ' + waitSec + 's</button>';
      wrap.appendChild(bot);

      var prog = document.createElement('div');
      prog.className = 'pm-vast-prog';
      prog.innerHTML = '<i></i>';
      wrap.appendChild(prog);
      if (!wrap.parentNode) { box.innerHTML = ''; box.appendChild(wrap); }

      var barFill = $('i', prog), timerEl = $('[data-vt]', top), skipBtn = $('[data-vskip]', bot);
      skipBtn.addEventListener('click', function (ev) {
        ev.stopPropagation();
        if (!skipBtn.disabled) finish();
      });

      var startTs = Date.now(), totalMs = waitSec * 1000;
      var tick = function () {
        if (aborted || box._playToken !== tok) { clearInterval(bTimer); return; }
        var elapsed = Date.now() - startTs;
        var pct = Math.min(100, (elapsed / totalMs) * 100);
        barFill.style.width = pct + '%';
        var rem = Math.max(0, Math.ceil((totalMs - elapsed) / 1000));
        if (rem <= 0) {
          clearInterval(bTimer);
          timerEl.textContent = 'Pronto para assistir';
          skipBtn.disabled = false;
          skipBtn.classList.add('ready');
          skipBtn.textContent = 'Pular anúncio ›';
        } else {
          timerEl.textContent = 'O vídeo libera em ' + rem + 's';
          skipBtn.textContent = 'Pular em ' + rem + 's';
        }
      };
      bTimer = setInterval(tick, 200);
      tick();
    };

    var waitNotice = new Promise(function (res) { setTimeout(res, nSec * 1000); });
    var adFetch = preferBanner ? Promise.resolve(null) : (cfg.url ? vastLoad(cfg.url, 0) : Promise.resolve(null));
    Promise.all([adFetch, waitNotice]).then(function (all) {
      if (aborted || box._playToken !== tok) return;
      var ad = all[0];
      if (!ad || !ad.media) {
        if (cfg.banner) { showBannerAd(); return; }
        if (preferBanner && cfg.url) {
          vastLoad(cfg.url, 0).then(function (ad2) {
            if (aborted || box._playToken !== tok) return;
            if (!ad2 || !ad2.media) { finish(); return; }
            startVideoVast(ad2);
          });
          return;
        }
        finish();
        return;
      }
      startVideoVast(ad);
    });

    function startVideoVast(ad) {
      vastMarkSeen(box);
      wrap.innerHTML = '';
      vid = document.createElement('video');
      vid.className = 'pm-vast-video';
      vid.playsInline = true;
      vid.setAttribute('playsinline', '');
      vid.preload = 'auto';
      vid.src = ad.media.url;
      wrap.appendChild(vid);

      var skipAt = cfg.skip === -1 ? Infinity : (cfg.skip > 0 ? cfg.skip : (ad.tagSkip > 0 ? ad.tagSkip : 5));
      var top = document.createElement('div');
      top.className = 'pm-vast-top';
      top.innerHTML = '<div class="pm-vast-info"><span class="pm-vast-pill">Anúncio</span><span class="pm-vast-timer" data-vt>Carregando anúncio…</span></div>'
        + '<button type="button" class="pm-vast-btn pm-vast-mute" data-vmute>Som ativo</button>';
      wrap.appendChild(top);

      var bot = document.createElement('div');
      bot.className = 'pm-vast-bottom';
      bot.innerHTML = (ad.clickThrough ? '<a class="pm-vast-btn pm-vast-cta" href="' + esc(ad.clickThrough) + '" target="_blank" rel="noopener nofollow">Saiba mais ↗</a>' : '<span></span>')
        + (skipAt === Infinity ? '' : '<button type="button" class="pm-vast-btn pm-vast-skip" data-vskip disabled>Pular em ' + skipAt + 's</button>');
      wrap.appendChild(bot);

      var prog = document.createElement('div');
      prog.className = 'pm-vast-prog';
      prog.innerHTML = '<i></i>';
      wrap.appendChild(prog);
      var barFill = $('i', prog), timerEl = $('[data-vt]', top), muteBtn = $('[data-vmute]', top), skipBtn = $('[data-vskip]', bot), ctaEl = $('.pm-vast-cta', bot);

      if (!wrap.parentNode) { box.innerHTML = ''; box.appendChild(wrap); }

      var syncMute = function () {
        if (!vid || !muteBtn) return;
        muteBtn.classList.toggle('muted', vid.muted);
        muteBtn.textContent = vid.muted ? '🔇 Ativar som' : '🔊 Som';
      };
      syncMute();
      muteBtn.addEventListener('click', function (ev) {
        ev.stopPropagation();
        if (!vid) return;
        vid.muted = !vid.muted;
        syncMute();
        vastFire(vid.muted ? ad.tracks.mute : ad.tracks.unmute);
      });
      if (ctaEl) ctaEl.addEventListener('click', function (ev) {
        ev.stopPropagation();
        vastFire(ad.clickTracks);
      });
      vid.addEventListener('click', function () {
        if (ad.clickThrough) {
          vastFire(ad.clickTracks);
          window.open(ad.clickThrough, '_blank', 'noopener');
        }
      });
      if (skipBtn) skipBtn.addEventListener('click', function (ev) {
        ev.stopPropagation();
        if (skipBtn.disabled) return;
        vastFire(ad.tracks.skip);
        finish();
      });

      var sentImp = false, sentStart = false, q1 = false, q2 = false, q3 = false;
      stallTimer = setTimeout(function () { if (!sentImp) { vastFire(ad.errors, 402); finish(); } }, 8000);

      vid.addEventListener('playing', function () {
        clearTimeout(stallTimer);
        if (!sentImp) { sentImp = true; vastFire(ad.impressions); }
        if (!sentStart) { sentStart = true; vastFire(ad.tracks.start); }
      });
      vid.addEventListener('timeupdate', function () {
        if (!vid || aborted) return;
        var cur = vid.currentTime || 0;
        var dur = (vid.duration && isFinite(vid.duration)) ? vid.duration : (ad.duration || 0);
        if (dur > 0) {
          var pct = Math.min(100, (cur / dur) * 100);
          barFill.style.width = pct + '%';
          var left = Math.max(0, Math.ceil(dur - cur));
          timerEl.textContent = 'O vídeo começa em ' + left + 's';
          if (!q1 && cur >= dur * 0.25) { q1 = true; vastFire(ad.tracks.firstQuartile); }
          if (!q2 && cur >= dur * 0.5) { q2 = true; vastFire(ad.tracks.midpoint); }
          if (!q3 && cur >= dur * 0.75) { q3 = true; vastFire(ad.tracks.thirdQuartile); }
        }
        if (skipBtn && skipAt < Infinity) {
          var remSkip = Math.ceil(skipAt - cur);
          if (remSkip <= 0 || (dur > 0 && cur >= dur - 0.3)) {
            skipBtn.disabled = false;
            skipBtn.classList.add('ready');
            skipBtn.textContent = 'Pular anúncio ›';
          } else {
            skipBtn.textContent = 'Pular em ' + remSkip + 's';
          }
        }
      });
      vid.addEventListener('ended', function () {
        vastFire(ad.tracks.complete);
        finish();
      });
      vid.addEventListener('error', function () {
        vastFire(ad.errors, 405);
        finish();
      });

      var tryPlay = function () {
        if (!vid || aborted) return;
        var pr = vid.play();
        if (pr && pr.catch) {
          pr.catch(function () {
            if (aborted || !vid) return;
            vid.muted = true;
            syncMute();
            var pr2 = vid.play();
            if (pr2 && pr2.catch) {
              pr2.catch(function () {
                if (aborted || !vid) return;
                clearTimeout(stallTimer);
                var tap = document.createElement('button');
                tap.type = 'button';
                tap.className = 'big-play pm-vast-tap';
                tap.setAttribute('aria-label', 'Reproduzir anúncio');
                tap.innerHTML = '<svg class="ico" viewBox="0 0 24 24"><path d="M8 5v14l11-7z" fill="currentColor"/></svg>';
                wrap.appendChild(tap);
                tap.addEventListener('click', function (ev) {
                  ev.stopPropagation();
                  tap.remove();
                  if (vid) vid.play().catch(function () { finish(); });
                });
              });
            }
          });
        }
      };
      tryPlay();
    }
  }

  function playIn(box, p) {
    if (box._vastAbort) { try { box._vastAbort(); } catch (e) {} box._vastAbort = null; }
    var tok = (box._playToken = (box._playToken || 0) + 1);
    var startReal = function () {
      if (box._playToken !== tok) return;
      if (box._vjs) { try { box._vjs.dispose(); } catch (e) {} box._vjs = null; }
      if (box._hls) { box._hls.destroy(); box._hls = null; }
      box.innerHTML = '<div class="player-msg"><div class="spinner"></div></div>';
      if (p && p.maint === 1) {
        box.innerHTML = p.soon
          ? '<div class="player-msg player-maint"><svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><b>' + esc(p.title || 'Em breve neste player') + '</b><span>' + esc(p.msg || '') + '</span></div>'
          : '<div class="player-msg player-maint"><svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.6 2.6-2.4-.6-.6-2.4z"/></svg><b>Player em manutenção</b><span>' + esc(p.msg || '') + '</span></div>';
        return;
      }
      if (!p || !/^https?:\/\//i.test(p.url || '')) { box.innerHTML = '<div class="player-msg">Player indisponível.</div>'; return; }
      if (p.kind === 'embed') {
        var f = document.createElement('iframe');
        f.src = p.url;
        f.setAttribute('allowfullscreen', '');
        f.setAttribute('allow', 'autoplay; fullscreen; encrypted-media; picture-in-picture');
        f.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        if (PM.sandbox) {
          f.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox allow-presentation');
        }
        f.setAttribute('frameborder', '0');
        f.setAttribute('scrolling', 'no');
        box.innerHTML = '';
        box.appendChild(f);
        return;
      }
      if (p.kind === 'videojs') {
        var go = function (pp) {
          // Player próprio; se não carregar, usa o player simples do navegador
          var fb = { url: pp.url, kind: /\.m3u8($|\?)/i.test(pp.url) ? 'hls' : 'video' };
          loadPmPlayer().then(function (P) { return P.play(box, pp, PM.vjs || {}); }).catch(function () { playNative(box, fb); });
        };
        if (!p.resolve) { go(p); return; }
        // Link vem da sua API: pede ao site o endereço do vídeo
        fetch(p.url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
          if (!j.url) { box.innerHTML = '<div class="player-msg">' + esc(j.error || 'Vídeo indisponível neste player. Tente outro.') + '</div>'; return; }
          go({ url: j.url, kind: 'videojs' });
        }).catch(function () { box.innerHTML = '<div class="player-msg">Vídeo indisponível neste player. Tente outro.</div>'; });
        return;
      }
      playNative(box, p);
    };
    if (vastCanRun(box, p)) { runVastThen(box, tok, startReal); return; }
    startReal();
  }

  function playNative(box, p) {
    var v = document.createElement('video');
    v.controls = true; v.autoplay = true; v.playsInline = true;
    v.setAttribute('playsinline', '');
    box.innerHTML = '';
    box.appendChild(v);
    v.addEventListener('error', function () {
      box.innerHTML = '<div class="player-msg">Não foi possível carregar este player. Tente outro.</div>';
    });
    if (p.kind === 'hls' && !v.canPlayType('application/vnd.apple.mpegurl')) {
      loadHls().then(function (Hls) {
        if (!Hls.isSupported()) { v.src = p.url; return; }
        var h = new Hls();
        box._hls = h;
        h.loadSource(p.url);
        h.attachMedia(v);
        h.on(Hls.Events.MANIFEST_PARSED, function () { v.play().catch(function () {}); });
        h.on(Hls.Events.ERROR, function (e, d) {
          if (d.fatal) box.innerHTML = '<div class="player-msg">Não foi possível carregar este player. Tente outro.</div>';
        });
      }).catch(function () { v.src = p.url; });
    } else {
      v.src = p.url;
      v.play().catch(function () {});
    }
  }

  function bindServers(wrap, box, autoplay) {
    var btns = $$('.server', wrap);
    var panel = box && box.parentNode;
    var bar = panel && $('.player-bar', panel);
    if (bar) {
      var multi = btns.length > 1;
      var tip = $('.player-tip', bar), nxt = $('[data-next-srv]', bar);
      if (tip) tip.textContent = multi ? 'Não abriu ou deu erro? Troque de player acima' : 'Dica: gire o celular para assistir maior';
      if (nxt) nxt.hidden = !multi;
    }
    btns.forEach(function (b) {
      b.addEventListener('click', function () {
        btns.forEach(function (x) { x.classList.remove('active'); });
        b.classList.add('active');
        playIn(box, JSON.parse(b.dataset.player));
      });
    });
    if (autoplay && btns[0]) {
      // começa pelo primeiro player que não está em manutenção
      var first = btns.find(function (b) { return JSON.parse(b.dataset.player).maint !== 1; }) || btns[0];
      btns.forEach(function (x) { x.classList.toggle('active', x === first); });
      playIn(box, JSON.parse(first.dataset.player));
    }
  }

  /* Tela cheia do player (com virada para horizontal no celular) */
  var fsIcon = '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg>';
  var exitIcon = '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg>';
  var exitBtn = null;
  function attachExit(box) {
    if (!exitBtn) return;
    box.appendChild(exitBtn);
  }
  function exitExpanded(box) {
    box.classList.remove('expanded');
    document.body.classList.remove('player-open');
    var fsEl = document.fullscreenElement || document.webkitFullscreenElement;
    if (fsEl) { (document.exitFullscreen || document.webkitExitFullscreen).call(document); }
    try { if (screen.orientation && screen.orientation.unlock) screen.orientation.unlock(); } catch (e) {}
    if (exitBtn && exitBtn.parentNode !== document.body) document.body.appendChild(exitBtn);
  }
  function fakeFull(box) {
    box.classList.add('expanded');
    document.body.classList.add('player-open');
    attachExit(box);
  }
  function goFull(box) {
    var req = box.requestFullscreen || box.webkitRequestFullscreen;
    if (!req) { fakeFull(box); return; } // iPhone: o player ocupa a tela inteira
    attachExit(box);
    try {
      var r = req.call(box);
      var lock = function () { try { if (screen.orientation && screen.orientation.lock) screen.orientation.lock('landscape').catch(function () {}); } catch (e) {} };
      if (r && r.then) r.then(lock).catch(function () { fakeFull(box); }); else lock();
    } catch (e) { fakeFull(box); }
  }
  ['fullscreenchange', 'webkitfullscreenchange'].forEach(function (evn) {
    document.addEventListener(evn, function () {
      if (!(document.fullscreenElement || document.webkitFullscreenElement)) {
        $$('.player').forEach(function (b) { if (!b.classList.contains('expanded')) exitExpanded(b); });
      }
    });
  });
  $$('[data-player-box]').forEach(function (box) {
    var bar = document.createElement('div');
    bar.className = 'player-bar';
    var wrap = box.parentNode;
    var hasMulti = wrap && wrap.querySelectorAll('.server').length > 1;
    bar.innerHTML = '<span class="player-tip">' + (hasMulti ? 'Não abriu ou deu erro? Troque de player acima' : 'Dica: gire o celular para assistir maior') + '</span>'
      + '<span style="display:flex;gap:8px;align-items:center">'
      + '<button type="button" class="btn btn-sm btn-glass" data-next-srv' + (hasMulti ? '' : ' hidden') + '>Próximo player ›</button>'
      + '<button type="button" class="btn btn-sm btn-glass" data-fs>' + fsIcon + ' Tela cheia</button></span>';
    wrap.insertBefore(bar, box.nextSibling);
    bar.querySelector('[data-fs]').addEventListener('click', function () { goFull(box); });
    var nxtSrv = bar.querySelector('[data-next-srv]');
    if (nxtSrv) nxtSrv.addEventListener('click', function () {
      var btns = $$('.server', wrap);
      if (btns.length < 2) return;
      var curIdx = btns.findIndex(function (b) { return b.classList.contains('active'); });
      var nextBtn = btns[(curIdx + 1) % btns.length];
      if (nextBtn) nextBtn.click();
    });
    // Se trocar de player em tela cheia, o botão de sair continua lá
    new MutationObserver(function () {
      var full = box.classList.contains('expanded') || (document.fullscreenElement || document.webkitFullscreenElement) === box;
      if (full && exitBtn && exitBtn.parentNode !== box) box.appendChild(exitBtn);
    }).observe(box, { childList: true });
  });
  if ($('[data-player-box]')) {
    exitBtn = document.createElement('button');
    exitBtn.type = 'button'; exitBtn.className = 'player-exit'; exitBtn.setAttribute('aria-label', 'Sair da tela cheia');
    exitBtn.innerHTML = exitIcon;
    document.body.appendChild(exitBtn);
    exitBtn.addEventListener('click', function (ev) { ev.stopPropagation(); $$('.player').forEach(exitExpanded); });
  }
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') $$('.player.expanded').forEach(exitExpanded);
  });

  /* ---------- Continuar assistindo ---------- */
  // Conta: salva no servidor. Visitante: cookie pm_cw ("conteudo-episodio-segundos-duracao", separados por _)
  var CW = (function () {
    var KEY = 'pm_cw', MAX = 20, lastSend = 0, pending = null, timer = null, sessionExpired = false;
    var read = function () {
      var m = document.cookie.match(/(?:^|; )pm_cw=([^;]*)/);
      if (!m) return [];
      return m[1].split('_').map(function (s) {
        var p = s.split('-');
        return p.length === 4 ? { c: +p[0], e: p[1] ? +p[1] : 0, t: +p[2] || 0, d: +p[3] || 0 } : null;
      }).filter(function (x) { return x && x.c > 0; });
    };
    var write = function (list) {
      var v = list.slice(0, MAX).map(function (x) { return x.c + '-' + (x.e || '') + '-' + Math.floor(x.t || 0) + '-' + Math.floor(x.d || 0); }).join('_');
      document.cookie = KEY + '=' + v + '; path=' + (PM.base || '') + '/; max-age=' + (v ? 15552000 : 0) + '; samesite=lax';
    };
    var saveCookie = function (it) {
      var list = read(), old = null;
      list = list.filter(function (x) { if (x.c === it.c) { old = x; return false; } return true; });
      if (it.t === undefined) { it.t = old && (old.e || 0) === (it.e || 0) ? old.t : 0; it.d = old && (old.e || 0) === (it.e || 0) ? old.d : 0; }
      list.unshift(it);
      write(list);
    };
    var send = function (it, now) {
      if (sessionExpired) { saveCookie(it); return; }
      pending = it;
      var go = function () {
        if (!pending) return;
        var x = pending; pending = null; lastSend = Date.now();
        post('cw_save', { c: x.c, e: x.e || 0, t: Math.floor(x.t || 0), d: Math.floor(x.d || 0) })
          .then(function (j) {
            if (j && (j._status === 419 || j.csrf_expired)) {
              sessionExpired = true;
              clearTimeout(timer);
              saveCookie(x);
            }
          })
          .catch(function () {});
      };
      clearTimeout(timer);
      if (now || Date.now() - lastSend > 20000) go(); else timer = setTimeout(go, 20000);
    };
    // Ao sair da página, manda o último tempo que ficou pendente
    window.addEventListener('pagehide', function () {
      if (!pending || sessionExpired || !navigator.sendBeacon) return;
      var fd = new FormData(), x = pending; pending = null;
      fd.append('_csrf', PM.csrf); fd.append('c', x.c); fd.append('e', x.e || 0); fd.append('t', Math.floor(x.t || 0)); fd.append('d', Math.floor(x.d || 0));
      navigator.sendBeacon(api('action=cw_save'), fd);
    });
    return {
      // it = { c, e, t, d }; sem t = só abriu (mantém onde parou se for o mesmo episódio)
      put: function (it, now) {
        if (PM.logged && !sessionExpired) { send(it, now); return; }
        saveCookie(it);
      },
      remove: function (c) {
        if (PM.logged && !sessionExpired) { pending = null; clearTimeout(timer); post('cw_remove', { c: c }).catch(function () {}); return; }
        write(read().filter(function (x) { return x.c !== c; }));
      }
    };
  })();
  var cwCtx = null; // título aberto agora: { c, e, next() }
  document.addEventListener('pm:pos', function (ev) {
    if (!cwCtx) return;
    var t = ev.detail.t, d = ev.detail.d;
    if (!d || t < 10) return;
    if (cwCtx.done === (cwCtx.e || 0)) return; // já marcado como terminado
    if (t > d - 60) { // terminou
      cwCtx.done = cwCtx.e || 0;
      var nx = cwCtx.next ? cwCtx.next() : 0;
      if (nx) CW.put({ c: cwCtx.c, e: nx, t: 0, d: 0 }, true);
      else CW.remove(cwCtx.c);
      return;
    }
    CW.put({ c: cwCtx.c, e: cwCtx.e || 0, t: t, d: d });
  });

  // Fileira da página inicial: botão X tira o título da lista
  $$('[data-cw-del]').forEach(function (b) {
    b.addEventListener('click', function (ev) {
      ev.preventDefault(); ev.stopPropagation();
      var card = b.closest('.cw-card'), row = b.closest('[data-cw]');
      CW.remove(+b.dataset.cwDel);
      card.classList.add('cw-out');
      setTimeout(function () {
        card.remove();
        if (row && !$('.cw-card', row)) row.remove();
      }, 250);
      toast('Removido de Continuar assistindo');
    });
  });

  // Filme
  var watch = $('[data-watch]');
  if (watch) {
    var sv = $('[data-servers]', watch), pbox = $('[data-player-box]', watch);
    if (sv && pbox) {
      bindServers(sv, pbox, false);
      var cover = $('.player-cover', pbox);
      if (cover) cover.addEventListener('click', function () {
        var a = $('.server.active', sv) || $('.server', sv);
        if (a) a.click();
      });
      // Continuar assistindo: entra na lista quando começa a ver
      if (watch.dataset.cid) {
        cwCtx = { c: +watch.dataset.cid, e: 0 };
        sv.addEventListener('click', function (ev) { if (ev.target.closest('.server')) CW.put({ c: cwCtx.c, e: 0 }, true); });
      }
      // Veio do "Continuar assistindo" da página inicial: já abre o player
      if (location.hash === '#continuar' && cover) {
        setTimeout(function () { watch.scrollIntoView({ block: 'center' }); cover.click(); }, 150);
      }
    }
  }

  // Canal ao vivo
  $$('[data-autoplay]').forEach(function (b) { playIn(b, JSON.parse(b.dataset.autoplay)); });

  // Séries e animes
  var seriesEl = $('[data-series]');
  var dataEl = $('#series-data');
  if (seriesEl && dataEl) {
    var D = JSON.parse(dataEl.textContent);
    var sel = $('[data-season-select]', seriesEl);
    var list = $('[data-episodes]', seriesEl);
    var panel = $('[data-episode-panel]', seriesEl);
    var flat = [];
    D.seasons.forEach(function (s) {
      (D.episodes[s.id] || []).forEach(function (e) { flat.push({ ep: e, season: s }); });
    });
    var currentEp = null;
    if (seriesEl.dataset.cid) {
      cwCtx = { c: +seriesEl.dataset.cid, e: 0, next: function () {
        var i = flat.findIndex(function (x) { return x.ep.id === cwCtx.e; });
        var n = i >= 0 ? flat.slice(i + 1).find(function (x) { return x.ep.available; }) : null;
        return n ? n.ep.id : 0;
      } };
    }

    var renderSeason = function (sid) {
      var eps = D.episodes[sid] || [];
      if (!eps.length) { list.innerHTML = '<div class="empty small"><p>Nenhum episódio nesta temporada ainda.</p></div>'; return; }
      list.innerHTML = eps.map(function (e) {
        var thumb = e.still || D.fallback;
        return '<button class="episode' + (currentEp === e.id ? ' playing' : '') + '" data-ep="' + e.id + '">' +
          '<span class="ep-num">' + e.n + '</span>' +
          '<span class="ep-thumb">' + (thumb ? '<img loading="lazy" src="' + esc(thumb) + '" alt="">' : '') + '<span class="play-ico"></span></span>' +
          '<span class="ep-body"><span class="ep-title"><span>' + e.n + '. ' + esc(e.name || ('Episódio ' + e.n)) + '</span><small>' + esc(e.runtime) + '</small></span>' +
          (e.available ? '' : '<span class="ep-soon">Em breve</span>') +
          '<p class="ep-overview">' + esc(e.overview || '') + '</p></span></button>';
      }).join('');
    };

    var openEpisode = function (id, scroll) {
      var idx = flat.findIndex(function (x) { return x.ep.id === id; });
      if (idx < 0) return;
      var item = flat[idx];
      currentEp = id;
      if (+sel.value !== item.season.id) { sel.value = item.season.id; }
      renderSeason(item.season.id);
      panel.hidden = false;
      var label = (item.season.n === 0 ? 'Especial' : 'T' + item.season.n) + ':E' + item.ep.n + ' • ' + (item.ep.name || '');
      $('[data-ep-title]', panel).textContent = label;
      $('[data-ep-prev]', panel).disabled = idx === 0;
      $('[data-ep-next]', panel).disabled = idx === flat.length - 1;
      var rf = $('#report-modal input[name=episode_id]');
      if (rf) rf.value = id;
      document.dispatchEvent(new CustomEvent('pm:episode', {
        detail: { id: id, label: (item.season.n === 0 ? 'Especiais' : 'T' + item.season.n) + ' • E' + item.ep.n }
      }));
      var srv = $('[data-servers]', panel), box = $('[data-player-box]', panel);
      srv.innerHTML = '';
      box.innerHTML = '<div class="player-msg"><div class="spinner"></div></div>';
      if (scroll !== false) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      history.replaceState(null, '', '#ep-' + id);
      if (cwCtx) { cwCtx.e = id; CW.put({ c: cwCtx.c, e: id }, true); }
      fetch(api('action=episode&id=' + id), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.error) { box.innerHTML = '<div class="player-msg">' + esc(j.error) + '</div>'; return; }
          if (!j.players.length) { box.innerHTML = '<div class="player-msg">Este episódio ainda não tem player disponível.</div>'; return; }
          srv.innerHTML = j.players.map(function (p, i) {
            return '<button class="server' + (i === 0 ? ' active' : '') + (p.maint ? ' is-maint' : '') + '" data-player="' + esc(JSON.stringify(p)) + '">' +
              '<svg class="ico" viewBox="0 0 24 24"><path d="M7 4v16l13-8z" fill="currentColor"/></svg> <span>' + esc(p.name) + '</span>' +
              (p.audio ? '<em>' + esc(p.audio) + '</em>' : '') + (p.quality ? '<em class="q">' + esc(p.quality) + '</em>' : '') +
              (p.maint && !p.soon ? '<em class="mt">' + (p.maint === 'admin' ? 'Manutenção • só você vê' : 'Manutenção') + '</em>' : '') + '</button>';
          }).join('');
          bindServers(srv, box, true);
        })
        .catch(function () { box.innerHTML = '<div class="player-msg">Erro ao carregar. Tente novamente.</div>'; });
    };

    sel.addEventListener('change', function () { renderSeason(+sel.value); });
    list.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-ep]');
      if (b) openEpisode(+b.dataset.ep);
    });
    $('[data-ep-prev]', panel).addEventListener('click', function () {
      var i = flat.findIndex(function (x) { return x.ep.id === currentEp; });
      if (i > 0) openEpisode(flat[i - 1].ep.id);
    });
    $('[data-ep-next]', panel).addEventListener('click', function () {
      var i = flat.findIndex(function (x) { return x.ep.id === currentEp; });
      if (i < flat.length - 1) openEpisode(flat[i + 1].ep.id);
    });

    var m = location.hash.match(/^#ep-(\d+)$/);
    if (m) { openEpisode(+m[1]); }
    else if (sel.value) { renderSeason(+sel.value); }

    // Botão "Assistir" do topo: abre o primeiro episódio disponível
    $$('[data-scroll]').forEach(function (a) {
      a.addEventListener('click', function (ev) {
        if (currentEp || !flat.length) return;
        ev.preventDefault();
        var first = flat.find(function (x) { return x.ep.available; }) || flat[0];
        openEpisode(first.ep.id);
      });
    });
  }

  /* ---------- Login: lembrar e-mail e mostrar senha ---------- */
  var lf = $('[data-login-form]');
  if (lf) {
    var le = $('#login-email', lf), rm = $('[data-remember]', lf);
    try {
      var saved = localStorage.getItem('pm_login_email');
      if (saved && le && !le.value) { le.value = saved; var ps = $('#login-senha', lf); if (ps) ps.focus(); }
    } catch (e) {}
    lf.addEventListener('submit', function () {
      try {
        if (rm && rm.checked && le.value) localStorage.setItem('pm_login_email', le.value.trim().toLowerCase());
        else localStorage.removeItem('pm_login_email');
      } catch (e) {}
    });
  }
  $$('[data-pw-eye]').forEach(function (b) {
    b.addEventListener('click', function () {
      var i = b.parentNode.querySelector('input');
      var show = i.type === 'password';
      i.type = show ? 'text' : 'password';
      b.classList.toggle('on', show);
      b.setAttribute('aria-label', show ? 'Esconder senha' : 'Mostrar senha'); b.title = b.getAttribute('aria-label');
    });
  });

  /* ---------- Pedidos ---------- */
  var reqPage = $('[data-req]');
  if (reqPage) {
    var I = {
      plus: '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>',
      check: '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m5 12 5 5L20 7"/></svg>',
      play: '<svg class="ico" viewBox="0 0 24 24"><path d="M7 4v16l13-8z" fill="currentColor"/></svg>'
    };
    var goLogin = function () { location.href = PM.base + '/login.php?voltar=' + encodeURIComponent(location.pathname + location.search); };
    var plural = function (n) { return n + (n === 1 ? ' pedido' : ' pedidos'); };
    var form = $('[data-req-form]', reqPage), qIn = $('[data-req-q]', reqPage), out = $('[data-req-results]', reqPage);
    var voteBtn = function (r) {
      return '<button type="button" class="btn btn-sm req-vote' + (r.voted ? ' on' : '') + '" data-req-vote="' + r.req_id + '">' +
        (r.voted ? I.check + ' Pedido' : I.plus + ' Eu também quero') + '</button>';
    };
    var renderRes = function (list, term) {
      if (!list.length) {
        out.innerHTML = '<div class="empty small"><p>Não encontrei "' + esc(term) + '". Confira se o nome está certo ou tente o nome original.</p></div>';
        return;
      }
      out.innerHTML = '<h2 class="req-sub">Resultados para "' + esc(term) + '"</h2><ol class="req-list">' + list.map(function (r) {
        var act, info;
        if (r.url) {
          info = '<span class="req-tag ok">' + I.check + ' Já está no site</span>';
          act = '<a class="btn btn-white btn-sm" href="' + esc(r.url) + '">' + I.play + ' Assistir</a>';
        } else if (r.req_id && r.status === 'rejected') {
          info = '<span class="req-tag no">Não disponível</span>'; act = '';
        } else if (r.req_id) {
          info = '<span class="req-votes" data-req-count="' + r.req_id + '">' + plural(r.votes) + '</span>';
          act = voteBtn(r);
        } else {
          info = '<span class="req-votes muted">Ninguém pediu ainda</span>';
          act = '<button type="button" class="btn btn-red btn-sm" data-req-add="' + r.tmdb_id + '" data-media="' + r.media + '">' + I.plus + ' Pedir</button>';
        }
        return '<li class="req-item">' +
          (r.poster ? '<img src="' + esc(r.poster) + '" width="60" height="90" loading="lazy" alt="">' : '<span class="req-noimg"></span>') +
          '<div class="req-info"><b>' + esc(r.title) + '</b><small>' + esc(r.type_name) + (r.year ? ' • ' + esc(r.year) : '') + '</small>' + info + '</div>' +
          '<div class="req-act">' + act + '</div></li>';
      }).join('') + '</ol>';
    };
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var term = qIn.value.trim();
      if (term.length < 2) { qIn.focus(); return; }
      out.hidden = false;
      out.innerHTML = '<div class="req-loading"><div class="spinner"></div></div>';
      fetch(api('action=req_search&q=' + encodeURIComponent(term)), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.error) { out.innerHTML = '<div class="empty small"><p>' + esc(j.error) + '</p></div>'; return; }
          renderRes(j.results || [], term);
        })
        .catch(function () { out.innerHTML = '<div class="empty small"><p>Erro ao buscar. Tente de novo.</p></div>'; });
    });
    // Busca vinda de outra página (ex.: "Não achou? Peça aqui" na busca)
    var pre = new URLSearchParams(location.search).get('q');
    if (pre) { qIn.value = pre; form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit')); }

    reqPage.addEventListener('click', function (ev) {
      var add = ev.target.closest('[data-req-add]'), vote = ev.target.closest('[data-req-vote]');
      if (!add && !vote) return;
      if (!PM.logged) { goLogin(); return; }
      var b = add || vote;
      if (b.disabled) return;
      b.disabled = true;
      if (add) {
        post('req_add', { tmdb_id: add.dataset.reqAdd, media: add.dataset.media }).then(function (j) {
          b.disabled = false;
          if (j.login) { goLogin(); return; }
          if (j.error) { toast(j.error); return; }
          if (j.already) {
            if (j.url) b.outerHTML = '<a class="btn btn-white btn-sm" href="' + esc(j.url) + '">' + I.play + ' Assistir</a>';
            toast('Esse título já está no site!');
            return;
          }
          var li = b.closest('.req-item'), v = $('.req-votes', li);
          if (v) { v.className = 'req-votes'; v.setAttribute('data-req-count', j.id); v.textContent = plural(j.votes); }
          b.outerHTML = voteBtn({ req_id: j.id, voted: true });
          toast('Pedido feito! Você recebe um aviso quando chegar.');
        }).catch(function () { b.disabled = false; toast('Não deu certo agora. Tente de novo.'); });
        return;
      }
      var on = !vote.classList.contains('on');
      post('req_vote', { id: vote.dataset.reqVote, on: on ? 1 : 0 }).then(function (j) {
        b.disabled = false;
        if (j.login) { goLogin(); return; }
        if (j.error) { toast(j.error); return; }
        $$('[data-req-vote="' + vote.dataset.reqVote + '"]', reqPage).forEach(function (x) {
          x.classList.toggle('on', on);
          x.innerHTML = on ? I.check + ' Pedido' : I.plus + ' Eu também quero';
        });
        $$('[data-req-count="' + vote.dataset.reqVote + '"]', reqPage).forEach(function (x) { x.textContent = plural(j.votes); });
        toast(on ? 'Pedido feito! Você recebe um aviso quando chegar.' : 'Pedido retirado.');
      }).catch(function () { b.disabled = false; toast('Não deu certo agora. Tente de novo.'); });
    });
  }

  /* ---------- Minha Lista ---------- */
  $$('[data-fav]').forEach(function (b) {
    b.addEventListener('click', function () {
      post('favorite', { id: b.dataset.fav }).then(function (j) {
        if (j.login) { location.href = PM.base + '/login.php?voltar=' + encodeURIComponent(location.pathname + location.search); return; }
        if (j.error) { toast(j.error); return; }
        b.classList.toggle('on', j.on);
        toast(j.on ? 'Adicionado à Minha Lista' : 'Removido da Minha Lista');
      });
    });
  });

  /* ---------- Modais ---------- */
  function openModal(m) { m.hidden = false; document.body.style.overflow = 'hidden'; }
  function closeModal(m) {
    m.hidden = true; document.body.style.overflow = '';
    var r = $('.ratio', m); if (r) r.innerHTML = '';
  }
  $$('.modal').forEach(function (m) {
    m.addEventListener('click', function (ev) { if (ev.target === m || ev.target.closest('.modal-close')) closeModal(m); });
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') $$('.modal').forEach(function (m) { if (!m.hidden) closeModal(m); });
  });

  $$('[data-trailer]').forEach(function (b) {
    b.addEventListener('click', function () {
      var m = $('#trailer-modal');
      $('.ratio', m).innerHTML = '<iframe src="https://www.youtube-nocookie.com/embed/' + encodeURIComponent(b.dataset.trailer) + '?autoplay=1&rel=0" allow="autoplay; fullscreen; encrypted-media" allowfullscreen></iframe>';
      openModal(m);
    });
  });

  /* ---------- Compartilhar ---------- */
  var sm = $('#share-modal');
  if (sm) {
    var sd = {}; try { sd = JSON.parse($('#share-data').textContent); } catch (e) {}
    var nat = $('[data-share-native]', sm);
    if (navigator.share && nat) nat.hidden = false;
    $$('[data-share]').forEach(function (b) {
      b.addEventListener('click', function () { openModal(sm); });
    });
    if (nat) nat.addEventListener('click', function () {
      navigator.share({ title: sd.title, text: sd.text, url: sd.url }).then(function () { closeModal(sm); }).catch(function () {});
    });
    var copyBtn = $('[data-share-copy]', sm), inp = $('[data-share-url]', sm);
    inp.addEventListener('focus', function () { inp.select(); });
    copyBtn.addEventListener('click', function () {
      var done = function () { toast('Link copiado!'); };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(inp.value).then(done, function () { inp.select(); document.execCommand('copy'); done(); });
      } else { inp.focus(); inp.select(); try { document.execCommand('copy'); done(); } catch (e) { toast('Segure o link para copiar'); } }
    });
    $$('[data-share-to]', sm).forEach(function (a) {
      a.addEventListener('click', function () { setTimeout(function () { closeModal(sm); }, 300); });
    });
  }

  /* CAPTCHA (Cloudflare Turnstile, reCAPTCHA ou hCaptcha) que só carrega quando a janela abre */
  var capWid = null;
  var capRender = function (box) {
    if (!box || box.dataset.done) return;
    box.dataset.done = '1';
    var p = box.dataset.provider, key = box.dataset.sitekey;
    var src = { turnstile: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=pmCapReady',
      recaptcha: 'https://www.google.com/recaptcha/api.js?render=explicit&hl=pt-BR&onload=pmCapReady',
      hcaptcha: 'https://js.hcaptcha.com/1/api.js?render=explicit&hl=pt&onload=pmCapReady' }[p];
    if (!src) return;
    window.pmCapReady = function () {
      var lib = { turnstile: window.turnstile, recaptcha: window.grecaptcha, hcaptcha: window.hcaptcha }[p];
      var opt = { sitekey: key, theme: 'dark' };
      if (p === 'turnstile') opt.language = 'pt-br';
      try { capWid = lib.render(box, opt); } catch (e) {}
    };
    var s = document.createElement('script'); s.src = src; s.async = true; document.head.appendChild(s);
  };
  var capReset = function (box) {
    if (!box || capWid === null) return;
    var lib = { turnstile: window.turnstile, recaptcha: window.grecaptcha, hcaptcha: window.hcaptcha }[box.dataset.provider];
    try { lib.reset(capWid); } catch (e) {}
  };

  $$('[data-report]').forEach(function (b) {
    b.addEventListener('click', function () {
      var m = $('#report-modal');
      if (!m) return;
      openModal(m);
      capRender($('[data-captcha-lazy]', m));
    });
  });
  var rf = $('[data-report-form]');
  if (rf) rf.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var cap = $('[data-captcha-lazy]', rf);
    var data = {};
    new FormData(rf).forEach(function (v, k) { data[k] = v; });
    if (cap && !(data['cf-turnstile-response'] || data['g-recaptcha-response'] || data['h-captcha-response'])) {
      toast('Confirme que você não é um robô.');
      return;
    }
    var btn = $('button.btn-red', rf); if (btn) btn.disabled = true;
    post('report', data).then(function (j) {
      if (btn) btn.disabled = false;
      capReset(cap); // cada código do CAPTCHA vale uma vez só
      if (j.error) { toast(j.error); return; }
      closeModal($('#report-modal'));
      rf.reset();
      toast('Obrigado! Vamos verificar.');
    }).catch(function () { if (btn) btn.disabled = false; capReset(cap); toast('Não deu certo agora. Tente de novo.'); });
  });

  // Rolar até o player
  $$('a[data-scroll]').forEach(function (a) {
    a.addEventListener('click', function (ev) {
      if (ev.defaultPrevented) return;
      var t = $(a.getAttribute('href'));
      if (t) { ev.preventDefault(); t.scrollIntoView({ behavior: 'smooth' }); }
    });
  });

  // Slider de avisos abaixo dos players
  $$('[data-notice-slider]').forEach(function (wrap) {
    var track = $('[data-notice-track]', wrap);
    var dots = $$('[data-notice-dot]', wrap);
    if (!track || !dots.length) return;
    var idx = 0, total = dots.length, timer = null, startX = 0;
    var go = function (n) {
      idx = (n % total + total) % total;
      track.style.transform = 'translateX(-' + (idx * 100) + '%)';
      dots.forEach(function (d, i) {
        var on = i === idx;
        d.classList.toggle('is-active', on);
        d.setAttribute('aria-selected', on ? 'true' : 'false');
      });
    };
    var stop = function () { if (timer) { clearInterval(timer); timer = null; } };
    var start = function () { stop(); timer = setInterval(function () { go(idx + 1); }, 5000); };
    dots.forEach(function (d) {
      d.addEventListener('click', function () {
        go(+d.dataset.noticeDot || 0);
        start();
      });
    });
    wrap.addEventListener('mouseenter', stop);
    wrap.addEventListener('mouseleave', start);
    wrap.addEventListener('focusin', stop);
    wrap.addEventListener('focusout', start);
    wrap.addEventListener('touchstart', function (e) { startX = e.touches[0].clientX; stop(); }, { passive: true });
    wrap.addEventListener('touchend', function (e) {
      var dx = e.changedTouches[0].clientX - startX;
      if (Math.abs(dx) > 40) go(dx < 0 ? idx + 1 : idx - 1);
      start();
    }, { passive: true });
    start();
  });

  // Comentários em filmes, séries e animes
  var cmtSec = $('[data-comments]');
  if (cmtSec) {
    var cmtCid = +cmtSec.dataset.cid || 0;
    var cmtLogged = cmtSec.dataset.logged === '1';
    var cmtList = $('[data-cmt-list]', cmtSec);
    var cmtTotal = $('[data-cmt-total]', cmtSec);
    var cmtMoreWrap = $('[data-cmt-more-wrap]', cmtSec);
    var cmtMoreBtn = $('[data-cmt-more]', cmtSec);
    var cmtForm = $('[data-cmt-form]', cmtSec);
    var cmtEpTag = $('[data-cmt-ep-tag]', cmtSec);
    var cmtSort = 'recent', cmtOffset = 0, cmtItems = [], cmtCurEp = null;

    var updateEpChip = function () {
      if (!cmtEpTag) return;
      if (!cmtCurEp) { cmtEpTag.hidden = true; cmtEpTag.innerHTML = ''; return; }
      cmtEpTag.hidden = false;
      cmtEpTag.innerHTML = 'Episódio: <b>' + esc(cmtCurEp.label) + '</b> <button type="button" data-clear-ep aria-label="Desmarcar episódio">×</button>';
    };
    document.addEventListener('pm:episode', function (ev) {
      cmtCurEp = ev.detail || null;
      updateEpChip();
    });
    if (cmtEpTag) {
      cmtEpTag.addEventListener('click', function (ev) {
        if (ev.target.closest('[data-clear-ep]')) { cmtCurEp = null; updateEpChip(); }
      });
    }

    var heartIco = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21s-8-5.2-8-11a5 5 0 0 1 8-4 5 5 0 0 1 8 4c0 5.8-8 11-8 11z"/></svg>';
    var renderCommentNode = function (c, isReply) {
      var avCls = isReply ? 'cmt-av cmt-av-sm' : 'cmt-av';
      var badges = '';
      if (c.author_admin) badges += '<span class="cmt-badge is-admin">Admin</span>';
      if (c.episode_label) badges += '<span class="cmt-badge is-ep">' + esc(c.episode_label) + '</span>';
      if (c.status === 'pending') badges += '<span class="cmt-badge is-pend">Aguardando aprovação</span>';

      var bodyHtml = '<p class="cmt-body">' + esc(c.body) + '</p>';
      if (c.is_spoiler) {
        bodyHtml = '<div class="cmt-spoiler" data-cmt-spoiler>' +
          '<button type="button" class="cmt-spoiler-btn" data-reveal-spoiler>⚠️ Contém spoiler • Clique para ler</button>' +
          bodyHtml + '</div>';
      }

      var acts = '<button type="button" class="cmt-act' + (c.liked ? ' liked' : '') + '" data-cmt-like="' + c.id + '">' + heartIco + ' <span>' + (c.likes || 0) + '</span></button>';
      if (!isReply && c.status === 'visible') {
        acts += '<button type="button" class="cmt-act" data-cmt-reply="' + c.id + '">Responder</button>';
      }
      if (c.status === 'visible' && !c.can_delete) {
        acts += '<button type="button" class="cmt-act" data-cmt-report="' + c.id + '">Denunciar</button>';
      }
      if (c.can_delete) {
        acts += '<button type="button" class="cmt-act del" data-cmt-del="' + c.id + '">Excluir</button>';
      }

      var repliesHtml = '';
      if (!isReply && c.replies && c.replies.length) {
        repliesHtml = '<div class="cmt-replies">' + c.replies.map(function (r) { return renderCommentNode(r, true); }).join('') + '</div>';
      }

      return '<article class="' + (isReply ? 'cmt-reply-item' : 'cmt-item') + '" data-cmt-id="' + c.id + '">' +
        '<div class="cmt-row">' +
          '<span class="' + avCls + '" style="background:' + esc(c.author_color) + '">' + esc(c.author_initial) + '</span>' +
          '<div class="cmt-main">' +
            '<div class="cmt-meta"><strong>' + esc(c.author_name) + '</strong>' + badges + '<span class="cmt-time">' + esc(c.time_ago) + '</span></div>' +
            bodyHtml +
            '<div class="cmt-actions">' + acts + '</div>' +
          '</div>' +
        '</div>' + repliesHtml + '</article>';
    };

    var renderComments = function (data) {
      if (cmtTotal) cmtTotal.textContent = String(data.total || 0);
      if (!cmtItems.length) {
        cmtList.innerHTML = '<div class="cmt-empty">Ainda não há comentários aqui. Seja o primeiro a opinar!</div>';
      } else {
        cmtList.innerHTML = cmtItems.map(function (c) { return renderCommentNode(c, false); }).join('');
      }
      if (cmtMoreWrap) cmtMoreWrap.hidden = !data.has_more;
    };

    var initData = {};
    try { initData = JSON.parse(cmtSec.dataset.json || '{}'); } catch (e) {}
    cmtItems = initData.items || [];
    cmtOffset = cmtItems.length;
    renderComments(initData);

    $$('[data-cmt-sort]', cmtSec).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var s = btn.dataset.cmtSort;
        if (s === cmtSort) return;
        cmtSort = s;
        $$('[data-cmt-sort]', cmtSec).forEach(function (b) { b.classList.toggle('active', b === btn); });
        fetch(api('action=comments_list&c=' + cmtCid + '&sort=' + encodeURIComponent(cmtSort) + '&offset=0'), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (d) { cmtItems = d.items || []; cmtOffset = cmtItems.length; renderComments(d); })
          .catch(function () { toast('Não deu para atualizar os comentários.'); });
      });
    });

    if (cmtMoreBtn) {
      cmtMoreBtn.addEventListener('click', function () {
        cmtMoreBtn.disabled = true;
        fetch(api('action=comments_list&c=' + cmtCid + '&sort=' + encodeURIComponent(cmtSort) + '&offset=' + cmtOffset), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            cmtMoreBtn.disabled = false;
            var more = d.items || [];
            cmtItems = cmtItems.concat(more);
            cmtOffset += more.length;
            renderComments(d);
          })
          .catch(function () { cmtMoreBtn.disabled = false; toast('Erro ao carregar mais.'); });
      });
    }

    if (cmtForm) {
      var ta = $('textarea', cmtForm), charEl = $('[data-cmt-char]', cmtForm);
      if (ta && charEl) ta.addEventListener('input', function () { charEl.textContent = ta.value.length + '/1000'; });
      cmtForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var body = ta ? ta.value.trim() : '';
        if (body.length < 2) { toast('Escreva um comentário maior.'); return; }
        var btn = $('button[type=submit]', cmtForm), sp = $('input[name=spoiler]', cmtForm);
        if (btn) btn.disabled = true;
        post('comment_add', {
          c: cmtCid,
          body: body,
          spoiler: sp && sp.checked ? 1 : 0,
          episode_id: cmtCurEp ? cmtCurEp.id : 0
        }).then(function (j) {
          if (btn) btn.disabled = false;
          if (j.error) { toast(j.error); return; }
          if (ta) ta.value = '';
          if (charEl) charEl.textContent = '0/1000';
          if (sp) sp.checked = false;
          if (j.item) {
            cmtItems.unshift(j.item);
            cmtOffset++;
            var curTotal = +(cmtTotal ? cmtTotal.textContent : 0) + 1;
            renderComments({ total: curTotal, has_more: cmtMoreWrap ? !cmtMoreWrap.hidden : false, items: cmtItems });
            toast(j.item.status === 'pending' ? 'Comentário enviado para aprovação.' : 'Comentário publicado!');
          }
        }).catch(function () { if (btn) btn.disabled = false; toast('Não foi possível enviar.'); });
      });
    }

    var findComment = function (id) {
      for (var i = 0; i < cmtItems.length; i++) {
        if (cmtItems[i].id === id) return { list: cmtItems, idx: i, item: cmtItems[i], parent: null };
        var reps = cmtItems[i].replies || [];
        for (var j = 0; j < reps.length; j++) {
          if (reps[j].id === id) return { list: reps, idx: j, item: reps[j], parent: cmtItems[i] };
        }
      }
      return null;
    };

    cmtList.addEventListener('click', function (ev) {
      var rev = ev.target.closest('[data-reveal-spoiler]');
      if (rev) {
        var box = rev.closest('[data-cmt-spoiler]');
        if (box) box.classList.add('open');
        return;
      }

      var lk = ev.target.closest('[data-cmt-like]');
      if (lk) {
        if (!cmtLogged) { toast('Entre na sua conta para curtir comentários.'); return; }
        var cid = +lk.dataset.cmtLike;
        post('comment_like', { id: cid }).then(function (j) {
          if (j.error) { toast(j.error); return; }
          var f = findComment(cid);
          if (f) { f.item.liked = !!j.liked; f.item.likes = j.likes; }
          lk.classList.toggle('liked', !!j.liked);
          var sp = $('span', lk); if (sp) sp.textContent = String(j.likes);
        }).catch(function () { toast('Erro ao curtir.'); });
        return;
      }

      var rp = ev.target.closest('[data-cmt-reply]');
      if (rp) {
        if (!cmtLogged) { toast('Entre na sua conta para responder.'); return; }
        var pid = +rp.dataset.cmtReply;
        var card = rp.closest('[data-cmt-id]'), main = $('.cmt-main', card);
        var old = $('[data-reply-form]', card);
        if (old) { old.remove(); return; }
        var f = document.createElement('form');
        f.className = 'cmt-reply-box'; f.setAttribute('data-reply-form', String(pid));
        f.innerHTML = '<textarea rows="2" maxlength="1000" placeholder="Escreva sua resposta..." required></textarea>' +
          '<div class="cmt-form-bar"><label class="cmt-check"><input type="checkbox" name="spoiler" value="1"><span>Contém spoiler</span></label>' +
          '<div class="cmt-form-actions"><button type="button" class="btn btn-sm btn-glass" data-reply-cancel>Cancelar</button><button type="submit" class="btn btn-red btn-sm">Responder</button></div></div>';
        main.appendChild(f);
        $('textarea', f).focus();
        $('[data-reply-cancel]', f).addEventListener('click', function () { f.remove(); });
        f.addEventListener('submit', function (e2) {
          e2.preventDefault();
          var rta = $('textarea', f), rsp = $('input[name=spoiler]', f), rbtn = $('button[type=submit]', f);
          var txt = rta.value.trim();
          if (txt.length < 2) { toast('Escreva uma resposta maior.'); return; }
          rbtn.disabled = true;
          post('comment_add', { c: cmtCid, parent_id: pid, body: txt, spoiler: rsp && rsp.checked ? 1 : 0 }).then(function (j) {
            rbtn.disabled = false;
            if (j.error) { toast(j.error); return; }
            var found = findComment(pid);
            if (found && j.item) {
              found.item.replies = found.item.replies || [];
              found.item.replies.push(j.item);
              renderComments({ total: +(cmtTotal ? cmtTotal.textContent : 0), has_more: cmtMoreWrap ? !cmtMoreWrap.hidden : false, items: cmtItems });
              toast(j.item.status === 'pending' ? 'Resposta enviada para aprovação.' : 'Resposta publicada!');
            }
          }).catch(function () { rbtn.disabled = false; toast('Erro ao responder.'); });
        });
        return;
      }

      var repBtn = ev.target.closest('[data-cmt-report]');
      if (repBtn) {
        if (!cmtLogged) { toast('Entre na sua conta para denunciar.'); return; }
        post('comment_report', { id: +repBtn.dataset.cmtReport }).then(function (j) {
          if (j.error) { toast(j.error); return; }
          repBtn.textContent = 'Denunciado';
          repBtn.disabled = true;
          toast('Comentário denunciado para revisão.');
        }).catch(function () { toast('Erro ao denunciar.'); });
        return;
      }

      var delBtn = ev.target.closest('[data-cmt-del]');
      if (delBtn) {
        var did = +delBtn.dataset.cmtDel;
        post('comment_delete', { id: did }).then(function (j) {
          if (j.error) { toast(j.error); return; }
          var f = findComment(did);
          var isRoot = f && !f.parent;
          if (f) f.list.splice(f.idx, 1);
          var curT = Math.max(0, +(cmtTotal ? cmtTotal.textContent : 0) - (isRoot ? 1 : 0));
          renderComments({ total: curT, has_more: cmtMoreWrap ? !cmtMoreWrap.hidden : false, items: cmtItems });
          toast('Comentário excluído.');
        }).catch(function () { toast('Erro ao excluir.'); });
      }
    });
  }

  // Página pública de Status de Serviços (atualização a cada 30s)
  var stPage = $('[data-status-page]');
  if (stPage) {
    var labels = { operational: ['Operacional', 'ok'], degraded: ['Instável', 'warn'], maintenance: ['Em manutenção', 'info'], outage: ['Fora do ar', 'bad'] };
    var clockIco = '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg>';
    var okIco = '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5L20 7"/></svg>';
    var infoIco = '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/></svg>';
    var fmtLat = function (ms) {
      if (!ms || ms <= 0) return '—';
      return ms >= 100 ? (ms / 1000).toFixed(2) + 's' : ms + ' ms';
    };

    var refreshStatus = function (withProbe) {
      var btn = $('[data-st-refresh]', stPage);
      if (btn) { btn.disabled = true; btn.classList.add('spinning'); }
      fetch(api('action=status' + (withProbe ? '&probe=1' : '')), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (btn) { btn.disabled = false; btn.classList.remove('spinning'); }
          if (!d || !d.meta) return;
          var hero = $('.st-hero-card', stPage), ico = $('.st-hero-ico', stPage);
          if (hero) hero.className = 'st-glass st-hero-card is-' + d.meta.cls;
          if (ico) ico.className = 'st-hero-ico is-' + d.meta.cls;
          var hTitle = $('[data-st-hero-title]', stPage);
          if (hTitle) hTitle.textContent = d.meta.hero;
          var kOn = $('[data-st-kpi-online]', stPage), kLat = $('[data-st-kpi-lat]', stPage), kUp = $('[data-st-kpi-uptime]', stPage);
          if (kOn) kOn.textContent = d.online_services + ' / ' + d.total_services;
          if (kLat && d.tv) {
            var ms = d.tv.avg_ms > 0 ? d.tv.avg_ms : d.db_ms;
            kLat.textContent = fmtLat(ms);
          }
          if (kUp) kUp.textContent = String(d.uptime_pct).replace(/\.0$/, '') + '%';
          var stTime = $('[data-st-time]', stPage);
          if (stTime && d.checked_time) stTime.textContent = d.checked_time;

          var nBox = $('[data-st-notices]', stPage);
          if (nBox) {
            nBox.innerHTML = d.note
              ? '<div class="st-glass st-notice-banner is-info"><span class="st-pill is-info">' + infoIco + ' Aviso</span><p>' + esc(d.note) + '</p></div>'
              : '';
            nBox.hidden = !d.note;
          }

          var svBox = $('[data-st-services]', stPage);
          if (svBox && d.services) {
            var sevCls = { degraded: 'warn', outage: 'bad', maintenance: 'info', info: 'info' };
            svBox.innerHTML = d.services.map(function (sv) {
              var m = labels[sv.status] || labels.operational;
              var svSec = fmtLat(sv.latency_ms);
              var isSlow = sv.status !== 'operational' || sv.latency_ms >= 500;
              var inc = sv.incident;
              var iCls = inc ? (sevCls[inc.severity] || 'info') : '';
              var incHtml = inc
                ? '<div class="st-svc-notice is-' + iCls + '"><div class="st-svc-notice-head"><strong>' + esc(inc.title) + '</strong></div>' +
                  '<p>' + esc(inc.message).replace(/\n/g, '<br>') + '</p></div>'
                : '';
              var bars = (sv.bars || []).map(function (b) {
                return '<div class="st-bar-item is-' + esc(b.cls) + '" title="' + esc(b.tip) + '"></div>';
              }).join('');
              var foot = sv.bars && sv.bars.length
                ? '<div class="st-bars-grid">' + bars + '</div><div class="st-bars-footer"><span>' + esc(sv.bars[0].dm) + '</span><span>Últimos 7 dias</span><span>Hoje (' + esc(sv.bars[sv.bars.length - 1].dm) + ')</span></div>'
                : '';
              return '<article class="st-service-item' + (inc ? ' has-notice is-' + iCls : '') + '"><div class="st-service-top"><div><h3>' + esc(sv.name) + '</h3>' +
                '<p class="st-service-sub"><span>' + esc(sv.group || '') + '</span> • ' + esc(sv.summary) + '</p></div>' +
                '<div class="st-service-meta"><span class="st-lat ' + (isSlow ? 'is-amber' : 'is-green') + '">' + clockIco + ' ' + esc(svSec) + '</span>' +
                '<span class="st-pill is-' + m[1] + '">' + (sv.status === 'operational' ? okIco : infoIco) + ' ' + m[0] + '</span></div></div>' + incHtml + foot + '</article>';
            }).join('');
          }
          if (withProbe) toast('Status atualizado!');
        }).catch(function () { if (btn) { btn.disabled = false; btn.classList.remove('spinning'); } });
    };
    var rfBtn = $('[data-st-refresh]', stPage);
    if (rfBtn) rfBtn.addEventListener('click', function () { refreshStatus(true); });
    setInterval(function () {
      if (!document.hidden) refreshStatus(false);
    }, 30000);
  }
})();
