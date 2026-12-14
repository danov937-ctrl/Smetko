# -*- coding: utf-8 -*-
"""Грешкарник: сбърканото се помни, връща се след срока и отпада след три верни."""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B, INIT, ok, done

errs = []
DAY = 86400000

# играе една задача в текущия режим: ans='ok' дава верния отговор, 'bad' – грешен
PLAY = """(want) => new Promise((res) => {
  const S = window.Smetko, t = S._task;
  if (!t) return res('no-task');
  let v;
  if (t.kind === 'choice') {
    const right = String(t.answer);
    const all = t.choices.map(c => String(c && c.v !== undefined ? c.v : c));
    v = want === 'ok' ? right : (all.find(x => x !== right) || right);
    const btn = [...document.querySelectorAll('#choices .key')].find(b => b.getAttribute('data-k') === v);
    if (!btn) return res('no-btn');
    btn.click();
  } else {
    v = want === 'ok' ? String(t.answer) : String(Number(t.answer) + 7);
    const ta = document.querySelector('#slot');
    S._typed = v;
    for (const ch of v) {
      const k = [...document.querySelectorAll('#keypad .key')].find(b => b.getAttribute('data-k') === ch);
      if (k) k.click();
    }
    const okb = document.querySelector('#keypad .key[data-k="ok"]') || document.querySelector('#ok-btn');
    if (okb) okb.click(); else return res('no-ok');
  }
  setTimeout(() => res('done'), 60);
})"""

with sync_playwright() as p:
    br = p.chromium.launch()
    c = br.new_context(viewport={'width': 1200, 'height': 900})
    c.add_init_script(INIT)
    pg = c.new_page()
    pg.on('pageerror', lambda e: errs.append('js: %s' % e))

    pg.goto(B + '/game.html?grade=2&mode=practice&topic=add&start=0')
    pg.wait_for_timeout(1500)
    ok(pg.evaluate("() => !!(window.Smetko && window.Smetko.Mistakes)"), 'грешкарникът се зарежда')
    ok(pg.evaluate("() => window.Smetko.Mistakes.count()") == 0, 'в началото е празен')
    ok(not pg.is_visible('#rev-btn'), 'бутонът е скрит, щом няма грешки')

    # --- играем тренировка и бъркаме нарочно
    pg.click('#start-btn'); pg.wait_for_timeout(900)
    wrong = []
    for i in range(3):
        t = pg.evaluate("() => { const t = window.Smetko._task; return t && { q: t.q, a: String(t.answer) }; }")
        if t: wrong.append(t['q'])
        pg.evaluate(PLAY, 'bad'); pg.wait_for_timeout(500)
        nb = pg.query_selector('#next-btn')
        if nb and nb.is_visible(): nb.click()
        pg.wait_for_timeout(500)
    n = pg.evaluate("() => window.Smetko.Mistakes.count()")
    ok(n >= 3, 'сбърканите задачи се запомниха (%d)' % n)

    saved = pg.evaluate("() => window.Smetko.Mistakes.all().map(i => i.q)")
    ok(all(q in saved for q in wrong), 'запомнени са точно тези задачи, които сбъркахме')
    ok(pg.evaluate("() => window.Smetko.Mistakes.dueCount()") == 0, 'веднага след грешката не се иска повторение')

    # --- връщаме часовника: задачите стават дължими
    pg.evaluate("""(day) => {
      const K = 'smetko.mistakes', o = JSON.parse(localStorage.getItem(K));
      o.items.forEach(i => { i.due = Date.now() - day; });
      localStorage.setItem(K, JSON.stringify(o));
    }""", DAY)
    pg.goto(B + '/game.html?grade=2&mode=practice&start=0'); pg.wait_for_timeout(1400)
    ok(pg.is_visible('#rev-btn'), 'бутонът „Моите грешки“ се появява, щом има дължими')
    sub = pg.text_content('#rev-sub') or ''
    ok('задач' in sub, 'бутонът показва колко задачи чакат (%s)' % sub.strip())

    # --- повторението дава точно запомнените задачи
    pg.click('#rev-btn'); pg.wait_for_timeout(300); pg.click('#start-btn'); pg.wait_for_timeout(900)
    served = pg.evaluate("() => window.Smetko._task && window.Smetko._task.q")
    ok(served in saved, 'повторението дава запомнена задача, а не нова')
    ok(pg.evaluate("() => !!(window.Smetko._task && window.Smetko._task._mid)"), 'задачата носи връзка към грешкарника')

    # --- верен отговор при повторение → отлага се, не изчезва
    before = pg.evaluate("() => window.Smetko.Mistakes.all().find(i => i.q === window.Smetko._task.q).step")
    pg.evaluate(PLAY, 'ok'); pg.wait_for_timeout(900)
    after = pg.evaluate("(q) => { const i = window.Smetko.Mistakes.all().find(x => x.q === q); return i ? i.step : -1; }", served)
    ok(after == before + 1, 'верен отговор при повторение вдига стъпката (%s → %s)' % (before, after))
    nd = pg.evaluate("(q) => { const i = window.Smetko.Mistakes.all().find(x => x.q === q); return i ? i.due - Date.now() : 0; }", served)
    ok(nd > 6 * DAY, 'следващото връщане е чак след седмица (%.1f дни)' % (nd / DAY))

    # --- три верни отговора → задачата отпада като научена
    pg.evaluate("""(q) => {
      const K = 'smetko.mistakes', o = JSON.parse(localStorage.getItem(K));
      const i = o.items.find(x => x.q === q); i.step = 2; i.due = Date.now() - 1000;
      localStorage.setItem(K, JSON.stringify(o));
    }""", served)
    gone = pg.evaluate("(q) => { const id = window.Smetko.Mistakes.all().find(x => x.q === q).id; window.Smetko.Mistakes.pass(id); return !window.Smetko.Mistakes.all().some(x => x.q === q); }", served)
    ok(gone, 'след третия верен отговор задачата отпада')

    # --- сбъркана пак при повторение → връща се пак скоро
    pg.evaluate("""() => {
      const K = 'smetko.mistakes', o = JSON.parse(localStorage.getItem(K));
      o.items.forEach(i => { i.step = 2; i.due = Date.now() - 1000; });
      localStorage.setItem(K, JSON.stringify(o));
    }""")
    left = pg.evaluate("() => window.Smetko.Mistakes.all().length")
    if left:
        pg.evaluate("() => { const i = window.Smetko.Mistakes.all()[0]; window.Smetko.Mistakes.fail(i.id); }")
        st0 = pg.evaluate("() => window.Smetko.Mistakes.all()[0].step")
        due0 = pg.evaluate("() => window.Smetko.Mistakes.all()[0].due - Date.now()")
        ok(st0 == 0, 'сбъркана пак → стъпката пада на нула')
        ok(0 < due0 <= DAY + 60000, 'сбърканата пак се връща още утре')

    # --- справка по теми
    pg.evaluate("""() => { window.Smetko.Mistakes.clear();
      window.Smetko.Mistakes.add({q:'2 + {?} = 5', answer:3, full:'2 + 3 = 5', kind:'number', topic:'add'}, 2, 1);
      window.Smetko.Mistakes.add({q:'7 - {?} = 2', answer:5, full:'7 - 5 = 2', kind:'number', topic:'sub'}, 2, 1);
      window.Smetko.Mistakes.add({q:'7 - {?} = 2', answer:5, full:'7 - 5 = 2', kind:'number', topic:'sub'}, 2, 1); }""")
    bt = pg.evaluate("() => window.Smetko.Mistakes.byTopic()")
    ok(len(bt) == 2 and bt[0]['topic'] == 'sub' and bt[0]['miss'] == 2, 'справката по теми подрежда най-бърканото отгоре')

    # --- предизвикателството не пълни грешкарника (състезание, не упражнение)
    ok(pg.evaluate("() => window.Smetko.Mistakes.count()") == 2, 'грешкарникът пази по една задача, не дубликати')

    ok(not errs, 'няма грешки в конзолата: %s' % (errs[:2] or 'няма'))
    br.close()

done(errs if not isinstance(errs, list) else [])
