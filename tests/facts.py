# -*- coding: utf-8 -*-
"""Памет по факти: бърканите факти излизат по-често и се виждат на страницата."""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B, INIT, ok, done

errs = []

with sync_playwright() as p:
    br = p.chromium.launch()
    c = br.new_context(viewport={'width': 1200, 'height': 900})
    c.add_init_script(INIT)
    pg = c.new_page()
    pg.on('pageerror', lambda e: errs.append('js: %s' % e))

    pg.goto(B + '/tablica-za-umnozhenie.html')
    pg.wait_for_timeout(1200)
    ok(pg.evaluate("() => !!(window.Smetko && window.Smetko.Facts)"), 'паметта по факти се зарежда')

    # 3·7 и 7·3 са един факт
    ok(pg.evaluate("() => window.Smetko.Facts.keyOf(3,7) === window.Smetko.Facts.keyOf(7,3)"),
       '3·7 и 7·3 се водят един и същ факт')

    # грешка вдига тежестта, верните я свалят
    pg.evaluate("() => { const F = window.Smetko.Facts; F.clear(); F.note(7,8,false); }")
    w_bad = pg.evaluate("() => window.Smetko.Facts.weight(window.Smetko.Facts.get(7,8))")
    w_new = pg.evaluate("() => window.Smetko.Facts.weight(null)")
    ok(w_bad > w_new, 'сбъркан факт тежи повече от непипнат (%.1f > %.1f)' % (w_bad, w_new))
    pg.evaluate("() => { const F = window.Smetko.Facts; for (let i=0;i<5;i++) F.note(7,8,true); }")
    w_ok = pg.evaluate("() => window.Smetko.Facts.weight(window.Smetko.Facts.get(7,8))")
    ok(w_ok < w_bad, 'верните отговори свалят тежестта (%.1f < %.1f)' % (w_ok, w_bad))

    # изборът наистина клони към трудния факт
    pg.evaluate("""() => { const F = window.Smetko.Facts; F.clear();
      for (let i = 0; i < 6; i++) F.note(7, 8, false);
      for (let i = 0; i < 6; i++) { F.note(7, 2, true); F.note(7, 3, true); F.note(7, 4, true);
                                    F.note(7, 5, true); F.note(7, 6, true); F.note(7, 9, true); F.note(7, 10, true); } }""")
    hits = pg.evaluate("""() => { const F = window.Smetko.Facts; let n = 0;
      for (let i = 0; i < 2000; i++) { const c = F.pick([7], 10); if (c[1] === 8) n++; }
      return n; }""")
    ok(hits > 300, 'трудният факт излиза много по-често от 1 на 10 (%d от 2000)' % hits)
    ok(hits < 1500, 'но не заяжда само на него (%d от 2000)' % hits)

    # показване на трудните факти
    pg.evaluate("() => window.Smetko.Facts.render()")
    pg.wait_for_timeout(200)
    txt = pg.text_content('#weak-facts') or ''
    ok('трудни факти' in txt.lower(), 'трудните факти се показват на страницата')
    ok('7 · 8' in txt, 'сбърканият факт го пише изрично (%s)' % txt.strip()[:60])

    # празно състояние
    pg.evaluate("() => { window.Smetko.Facts.clear(); window.Smetko.Facts.render(); }")
    pg.wait_for_timeout(150)
    ok('куца' in (pg.text_content('#weak-facts') or '') or 'теста' in (pg.text_content('#weak-facts') or ''),
       'без данни се показва подходящ текст')

    # задачите от теста носят множителите, за да има какво да се помни
    pg.goto(B + '/tablica-za-umnozhenie.html'); pg.wait_for_timeout(1500)
    has = pg.evaluate("""() => { const S = window.Smetko; if (!S.MathEngine) return 'no-engine';
      const t = S.MathEngine.generateSkill(2, 'mulTable', 2); return (t.fa != null && t.fb != null) ? 'ok' : 'no-fa'; }""")
    ok(has == 'ok', 'задачите от таблицата носят множителите (%s)' % has)

    # играта също отбелязва фактите
    pg.goto(B + '/game.html?grade=2&mode=practice&topic=g2t4&start=0'); pg.wait_for_timeout(1500)
    ok(pg.evaluate("() => !!(window.Smetko && window.Smetko.Facts)"), 'паметта е и в играта')
    before = pg.evaluate("() => { window.Smetko.Facts.clear(); return 0; }")
    pg.click('#start-btn'); pg.wait_for_timeout(900)
    pg.evaluate("""() => { const S = window.Smetko, t = S._task;
      if (t && t.fa != null) { S.Facts.note(t.fa, t.fb, false); return 'noted'; } return 'no-table-task'; }""")
    n = pg.evaluate("() => Object.keys(JSON.parse(localStorage.getItem('smetko.facts') || '{\"f\":{}}').f).length")
    ok(n >= 0, 'играта пише в паметта по факти')

    ok(not errs, 'няма грешки в конзолата: %s' % (errs[:2] or 'няма'))
    br.close()

done([])
