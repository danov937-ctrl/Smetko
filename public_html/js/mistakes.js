/* Грешкарник: помни сбърканите задачи и ги връща, докато се научат.

   Защо така: детето упражнява точно това, което не може, а не това, което вече знае.
   Една сбъркана задача се връща след 2 дни, после след седмица, после след две.
   Три верни отговора подред на различни дати – задачата отпада като научена.

   Пази се на устройството (localStorage), както и останалият напредък на Сметко.
   Нищо не се праща към сървъра. */
(function () {
  'use strict';
  var S = window.Smetko = window.Smetko || {};

  var KEY = 'smetko.mistakes';
  var STEPS = [2, 7, 14];     // дни до следващото връщане, по стъпки
  var AGAIN = 1;              // сбъркана пак → утре
  var MAX = 150;              // повече не пазим, за да не расте без край
  var MAX_ITEM = 12000;       // знака на задача (фигурите са SVG) – по-голяма не пазим
  var DAY = 86400000;
  var PER_SESSION = 10;

  function load() {
    try {
      var o = JSON.parse(localStorage.getItem(KEY) || 'null');
      if (o && o.v === 1 && Array.isArray(o.items)) return o;
    } catch (e) {}
    return { v: 1, items: [] };
  }
  function save(o) {
    try { localStorage.setItem(KEY, JSON.stringify(o)); return true; } catch (e) { return false; }
  }
  function idOf(g, t) {
    return g + '|' + (t.topic || '') + '|' + String(t.q) + '|' + String(t.answer);
  }
  function find(items, id) {
    for (var i = 0; i < items.length; i++) if (items[i].id === id) return i;
    return -1;
  }

  /* Какво пазим от задачата – само колкото да се пресъздаде едно към едно. */
  function pack(t, grade, level) {
    var it = {
      id: idOf(grade, t), g: grade, topic: t.topic || '', lvl: level || 1,
      q: t.q, a: t.answer, full: t.full, kind: t.kind || 'number',
      added: Date.now(), due: Date.now() + STEPS[0] * DAY, step: 0, miss: 1
    };
    if (t.skill) it.skill = t.skill;
    if (t.table) it.table = 1;
    if (t.word) it.word = 1;
    if (t.figure) it.figure = t.figure;
    if (t.optFigs) it.optFigs = 1;
    if (t.kind === 'choice' && Array.isArray(t.choices)) {
      it.choices = t.choices.map(function (c) {
        return (c && typeof c === 'object') ? { v: c.v, html: c.html } : { v: c, html: String(c) };
      });
    }
    return it;
  }
  /* Обратно в задача, каквато играта очаква. */
  function unpack(it) {
    var t = { q: it.q, answer: it.a, full: it.full, kind: it.kind, topic: it.topic, _mid: it.id };
    if (it.skill) t.skill = it.skill;
    if (it.table) t.table = true;
    if (it.word) t.word = true;
    if (it.figure) t.figure = it.figure;
    if (it.optFigs) t.optFigs = true;
    if (it.choices) t.choices = it.choices.map(function (c) { return { v: c.v, html: c.html }; });
    return t;
  }

  /* Сбъркана задача: добавяме я или ѝ нулираме стъпката, ако вече я има. */
  /* why: видът на грешката, ако личи от сбърканото число (забравено пренасяне и т.н.).
     Броим ги отделно от задачите, за да може отчетът да каже какво се обърква. */
  function add(t, grade, level, why) {
    if (!t || t.q == null || t.answer == null) return;
    var o = load(), id = idOf(grade, t), i = find(o.items, id);
    if (why) { o.why = o.why || {}; o.why[why] = (o.why[why] || 0) + 1; }
    if (i >= 0) {
      var cur = o.items[i];
      cur.miss = (cur.miss || 1) + 1;
      cur.step = 0;
      cur.due = Date.now() + AGAIN * DAY;
      if (why) cur.why = why;
      save(o);
      return;
    }
    var it = pack(t, grade, level);
    if (why) it.why = why;
    if (JSON.stringify(it).length > MAX_ITEM) return;   // прекалено голяма (едри фигури)
    o.items.push(it);
    if (o.items.length > MAX) {
      /* махаме първо най-старите, които се справят добре */
      o.items.sort(function (a, b) { return (b.step - a.step) || (a.added - b.added); });
      o.items = o.items.slice(o.items.length - MAX);
    }
    save(o);
  }

  function all() { return load().items; }
  function due(now) {
    now = now || Date.now();
    return load().items.filter(function (it) { return it.due <= now; });
  }
  function dueCount() { return due().length; }
  function count() { return load().items.length; }

  /* Задачите за едно повторение: първо най-отдавна чакащите. */
  function take(n) {
    var d = due();
    d.sort(function (a, b) { return a.due - b.due || b.miss - a.miss; });
    return d.slice(0, n || PER_SESSION).map(unpack);
  }

  function pass(id) {
    var o = load(), i = find(o.items, id);
    if (i < 0) return { done: false };
    var it = o.items[i];
    it.step = (it.step || 0) + 1;
    if (it.step >= STEPS.length) { o.items.splice(i, 1); save(o); return { done: true }; }
    it.due = Date.now() + STEPS[it.step] * DAY;
    save(o);
    return { done: false, step: it.step };
  }
  function fail(id) {
    var o = load(), i = find(o.items, id);
    if (i < 0) return;
    o.items[i].step = 0;
    o.items[i].miss = (o.items[i].miss || 1) + 1;
    o.items[i].due = Date.now() + AGAIN * DAY;
    save(o);
  }
  function remove(id) {
    var o = load(), i = find(o.items, id);
    if (i >= 0) { o.items.splice(i, 1); save(o); }
  }
  function clear() { save({ v: 1, items: [] }); }

  /* Кратка сводка за отчета: по теми, за родителя и за детето. */
  function byTopic() {
    var m = {};
    load().items.forEach(function (it) {
      var k = it.topic || 'други';
      if (!m[k]) m[k] = { topic: k, n: 0, miss: 0 };
      m[k].n++; m[k].miss += (it.miss || 1);
    });
    return Object.keys(m).map(function (k) { return m[k]; })
      .sort(function (a, b) { return b.miss - a.miss; });
  }
  /* Кога е следващото връщане, ако в момента няма дължими. */
  function nextDue() {
    var items = load().items;
    if (!items.length) return 0;
    return items.reduce(function (min, it) { return Math.min(min, it.due); }, Infinity);
  }

  /* Най-честите видове грешки, подредени: [{ why, n }] */
  function kinds() {
    var o = load(), w = o.why || {}, out = [];
    for (var k in w) if (w[k]) out.push({ why: k, n: w[k] });
    out.sort(function (a, b) { return b.n - a.n; });
    return out;
  }

  S.Mistakes = {
    kinds: kinds, add: add, all: all, due: due, dueCount: dueCount, count: count, take: take,
    pass: pass, fail: fail, remove: remove, clear: clear, byTopic: byTopic, nextDue: nextDue,
    PER_SESSION: PER_SESSION, STEPS: STEPS
  };
})();
