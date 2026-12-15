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


    # --- отчетът за родителя показва какво чака повторение
    pg.goto(B + '/otchet.html'); pg.wait_for_timeout(1000)
    pg.evaluate("""() => {
      const st = JSON.parse(localStorage.getItem('smetko.v1') || '{}');
      st.points = 120; st.correct = 40; st.answered = 50; st.lastGrade = 2;
      st.skills = Object.assign({}, st.skills, { add2: [8, 12] });
      const d = new Date().toISOString().slice(0, 10);
      st.days = Object.assign({}, st.days, { [d]: [20, 15] });
      localStorage.setItem('smetko.v1', JSON.stringify(st));
      const M = window.Smetko.Mistakes; M.clear();
      M.add({q:'47 + {?} = 85', answer:38, full:'47 + 38 = 85', kind:'number', topic:'add'}, 2, 1);
      M.add({q:'7 \u00b7 {?} = 56', answer:8, full:'7 \u00b7 8 = 56', kind:'number', topic:'mul'}, 2, 1);
      M.add({q:'7 \u00b7 {?} = 56', answer:8, full:'7 \u00b7 8 = 56', kind:'number', topic:'mul'}, 2, 1);
      const K = 'smetko.mistakes', o = JSON.parse(localStorage.getItem(K));
      o.items.forEach(i => { i.due = Date.now() - 1000; });
      localStorage.setItem(K, JSON.stringify(o)); }""")
    pg.reload(); pg.wait_for_timeout(1600)
    ok(pg.evaluate("() => !!document.querySelector('.rp-mist')"), 'отчетът показва какво чака повторение')
    rtxt = pg.text_content('.rp-mist') or ''
    ok('47 + \u25a1 = 85' in rtxt, 'показва самата задача, с празно квадратче')
    ok('\u0441\u0431\u044a\u0440\u043a\u0430\u043d\u0430 2 \u043f\u044a\u0442\u0438' in rtxt, 'казва колко пъти е сбъркана')
    ok(pg.evaluate("() => { const a = document.querySelector('.rp-mist a'); return a && a.getAttribute('href'); }") == 'game.html?mode=review',
       'бутонът води направо към повторението')
    ok('\u0442\u043e\u0432\u0430 \u0443\u0441\u0442\u0440\u043e\u0439\u0441\u0442\u0432\u043e' in rtxt, 'казва честно, че броят е от това устройство')
    pg.evaluate("() => window.Smetko.Mistakes.clear()"); pg.reload(); pg.wait_for_timeout(1400)
    ok(not pg.evaluate("() => !!document.querySelector('.rp-mist')"), 'без сбъркани задачи картата изчезва')

    # ---- в самата игра: сбъркаш типично, играта ти казва какво точно ----
    TYPE = """(v) => new Promise((res) => {
      const S = window.Smetko, t = S._task;
      if (!t || t.kind === 'choice') return res('skip');
      for (const ch of String(v)) {
        const k = [...document.querySelectorAll('#keypad .key')].find(b => b.getAttribute('data-k') === ch);
        if (k) k.click();
      }
      const okb = document.querySelector('#keypad .key[data-k="ok"]') || document.querySelector('#ok-btn');
      if (okb) okb.click(); else return res('no-ok');
      setTimeout(() => res('done'), 80);
    })"""
    pg.goto(B + '/game.html?grade=2&mode=practice&topic=add&start=0'); pg.wait_for_timeout(1500)
    pg.evaluate("() => window.Smetko.Mistakes.clear()")
    pg.click('#start-btn'); pg.wait_for_timeout(900)
    told = 0; tried = 0
    for _ in range(14):
        info = pg.evaluate("""() => {
          const S = window.Smetko, t = S._task, E = S.MathEngine;
          if (!t || t.kind === 'choice') return null;
          const w = (E.wrongAnswers(t, 3) || []).filter(x => x.why && x.why !== 'близко число');
          return w.length ? { v: String(w[0].v), why: w[0].why, tip: E.TIP[w[0].why] } : null;
        }""")
        if info:
            tried += 1
            pg.evaluate(TYPE, info['v']); pg.wait_for_timeout(450)
            txt = pg.inner_text('#explain')
            if info['tip'] and info['tip'] in txt and 'Вярно е' in txt: told += 1
        else:
            pg.evaluate(PLAY, 'ok'); pg.wait_for_timeout(400)
        nb = pg.query_selector('#next-btn')
        if nb and nb.is_visible(): nb.click()
        pg.wait_for_timeout(350)
    ok(tried >= 3, 'има задачи с разпознаваема грешка в тренировката (%d)' % tried)
    ok(tried and told == tried, 'играта казва каква е грешката при всяка от тях (%d от %d)' % (told, tried))
    kk = pg.evaluate("() => window.Smetko.Mistakes.kinds()")
    ok(bool(kk), 'грешкарникът записа вида им от самата игра: %s' % kk[:2])
    pg.evaluate("() => window.Smetko.Mistakes.clear()")

    # ---- видът на грешката стига до отчета ----
    pg.goto(B + '/otchet.html'); pg.wait_for_timeout(1400)
    pg.evaluate("""() => {
      const M = window.Smetko.Mistakes, E = window.Smetko.MathEngine;
      M.clear();
      // две еднакви по вид грешки: 47+38 и 56+27, и двете със забравен пренос
      const pairs = [[47, 38, 85, 75], [56, 27, 83, 73], [63, 19, 82, 72]];
      for (const [a, b, r, given] of pairs) {
        const t = { q: a + ' + ' + b + ' = {?}', answer: r, full: a + ' + ' + b + ' = ' + r, topic: 'събиране' };
        M.add(t, 3, 2, E.diagnose(t, given));
      }
    }""")
    kinds = pg.evaluate("() => window.Smetko.Mistakes.kinds()")
    ok(bool(kinds) and kinds[0]['why'] == 'забравено пренасяне' and kinds[0]['n'] == 3,
       'грешкарникът брои вида на грешката: %s' % kinds)
    ok(pg.evaluate("() => window.Smetko.MathEngine.diagnose({answer:85, full:'47 + 38 = 85'}, 83)") == '',
       'при непознато сбъркано число не се налучква нищо')
    pg.goto(B + '/otchet.html'); pg.wait_for_timeout(1500)
    rtxt = pg.inner_text('body')
    ok('Най-често се обърква' in rtxt, 'отчетът казва какво се обърква, а не само колко')
    ok('забравено пренасяне' in rtxt, 'назовава самата грешка')
    ok('3 пъти' in rtxt, 'казва колко пъти се е случила')
    pg.evaluate("() => window.Smetko.Mistakes.clear()")

    ok(not errs, 'няма грешки в конзолата: %s' % (errs[:2] or 'няма'))
    br.close()

done(errs if not isinstance(errs, list) else [])
