/* Памет по факти от таблицата за умножение.

   Таблицата не се разбира, а се запомня – и всяко дете засича на свои няколко факта.
   Тук се помни кой точно факт куца (7·8, а не „таблицата за 8“) и той излиза по-често,
   докато се затвърди. 3·7 и 7·3 са един и същ факт.

   Пази се на устройството (localStorage). Нищо не се праща към сървъра. */
(function () {
  'use strict';
  var S = window.Smetko = window.Smetko || {};

  var KEY = 'smetko.facts';
  var DAY = 86400000;
  var FRESH = 10;        // дни, в които една грешка още тежи
  var MAX_W = 12;        // таван на тежестта, за да не заяжда на един факт
  var SURPRISE = 0.25;   // част от задачите – напълно случайни, за разнообразие

  function load() {
    try {
      var o = JSON.parse(localStorage.getItem(KEY) || 'null');
      if (o && o.v === 1 && o.f && typeof o.f === 'object') return o;
    } catch (e) {}
    return { v: 1, f: {} };
  }
  function save(o) { try { localStorage.setItem(KEY, JSON.stringify(o)); } catch (e) {} }
  function keyOf(a, b) { a = +a; b = +b; return (a < b ? a + 'x' + b : b + 'x' + a); }

  /* Колко често да излиза този факт: 1 = както всички останали, 12 = най-често. */
  function weight(rec) {
    if (!rec) return 1;
    var w = 1 + 4 * ((rec.w || 0) + 1) / ((rec.r || 0) + 1);
    if (rec.lw) {
      var days = (Date.now() - rec.lw) / DAY;
      if (days < FRESH) w += 3 * (1 - days / FRESH);     // скорошна грешка тежи повече
    }
    w -= Math.min(3, rec.s || 0);                        // поред верни – сваляме я
    return Math.max(1, Math.min(MAX_W, w));
  }

  function note(a, b, ok) {
    if (a == null || b == null) return;
    var o = load(), k = keyOf(a, b), r = o.f[k] || { w: 0, r: 0, s: 0, lw: 0 };
    if (ok) { r.r = (r.r || 0) + 1; r.s = (r.s || 0) + 1; }
    else { r.w = (r.w || 0) + 1; r.s = 0; r.lw = Date.now(); }
    o.f[k] = r;
    save(o);
  }

  function get(a, b) { return load().f[keyOf(a, b)] || null; }

  /* Избира факт измежду числата nums (напр. [6,7,8]) с уклон към трудните. */
  function pick(nums, maxB) {
    nums = (nums && nums.length) ? nums : [2, 3, 4, 5, 6, 7, 8, 9, 10];
    maxB = maxB || 10;
    var o = load(), cands = [], i, j;
    for (i = 0; i < nums.length; i++) for (j = 1; j <= maxB; j++) cands.push([nums[i], j]);
    if (!cands.length) return [nums[0] || 2, 1];
    if (Math.random() < SURPRISE) return cands[Math.floor(Math.random() * cands.length)];
    var total = 0, ws = cands.map(function (c) { var w = weight(o.f[keyOf(c[0], c[1])]); total += w; return w; });
    var hit = Math.random() * total;
    for (i = 0; i < cands.length; i++) { hit -= ws[i]; if (hit <= 0) return cands[i]; }
    return cands[cands.length - 1];
  }

  /* Най-трудните факти в момента – за показване на детето. */
  function weak(n) {
    var o = load(), out = [];
    Object.keys(o.f).forEach(function (k) {
      var r = o.f[k];
      if (!r.w) return;
      var p = k.split('x');
      out.push({ a: +p[0], b: +p[1], wrong: r.w, right: r.r || 0, w: weight(r) });
    });
    out.sort(function (x, y) { return y.w - x.w || y.wrong - x.wrong; });
    return out.slice(0, n || 6);
  }

  /* Колко факта се знаят уверено: поне 2 верни подред и без скорошна грешка. */
  function known() {
    var o = load(), n = 0;
    Object.keys(o.f).forEach(function (k) {
      var r = o.f[k];
      if ((r.s || 0) >= 2 && (!r.lw || Date.now() - r.lw > FRESH * DAY)) n++;
    });
    return n;
  }
  function clear() { save({ v: 1, f: {} }); }

  /* Показва трудните факти, ако страницата е оставила място за тях. */
  function render() {
    var box = document.getElementById('weak-facts');
    if (!box) return;
    var list = weak(6), kn = known();
    if (!list.length) {
      box.innerHTML = kn
        ? '<p class="wf-none">Няма факти, които да ти куцат. Знаеш уверено <b>' + kn + '</b>.</p>'
        : '<p class="wf-none">Направи теста долу и Сметко ще запомни кои факти да повтаряте по-често.</p>';
      return;
    }
    var html = '<h3 class="wf-h">Твоите трудни факти</h3><div class="wf-row">';
    list.forEach(function (f) {
      html += '<span class="wf-chip"><b>' + f.a + ' · ' + f.b + '</b><small>= ' + (f.a * f.b) + '</small></span>';
    });
    html += '</div><p class="wf-note">Тези излизат по-често в теста и в играта, докато се затвърдят.'
      + (kn ? ' Уверено знаеш <b>' + kn + '</b> факта.' : '') + '</p>';
    box.innerHTML = html;
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', render);
  else render();

  S.Facts = { note: note, get: get, pick: pick, weak: weak, known: known, clear: clear, weight: weight, keyOf: keyOf, render: render };
})();
