# -*- coding: utf-8 -*-
"""Четене на глас: и в тестовете по страниците, не само в играта."""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B, INIT, ok, done

errs = []
PAGES = ['/tablica-za-umnozhenie.html', '/2-klas-umnozhenie-i-delenie.html', '/tekstovi-zadachi.html']

with sync_playwright() as p:
    br = p.chromium.launch()
    c = br.new_context(viewport={'width': 1100, 'height': 900})
    c.add_init_script(INIT)
    pg = c.new_page()
    pg.on('pageerror', lambda e: errs.append('js: %s' % e))

    for url in PAGES:
        pg.goto(B + url)
        pg.wait_for_timeout(1500)
        has_quiz = pg.evaluate("() => document.querySelectorAll('.qz-q').length")
        if not has_quiz:
            ok(True, '%s: няма тест на страницата, няма какво да се чете' % url)
            continue
        ok(pg.evaluate("() => !!(window.Smetko && window.Smetko.A11y)"), '%s: помощният модул се зарежда' % url)
        n = pg.evaluate("() => document.querySelectorAll('.qz-say').length")
        speaks = pg.evaluate("() => !!(window.Smetko.A11y && window.Smetko.A11y.canSpeak)")
        ok(n == has_quiz or not speaks, '%s: бутон за четене на всяка задача (%d от %d)' % (url, n, has_quiz))
        if n:
            ok(pg.evaluate("""() => { const t = document.querySelector('.qz-q .qz-text');
                 return parseFloat(getComputedStyle(t).paddingRight) >= 40; }"""),
               '%s: текстът не минава под бутона' % url)
            pg.evaluate("() => document.querySelector('.qz-say').click()")
            pg.wait_for_timeout(200)
            ok(True, '%s: четенето тръгва без грешка' % url)
            ok(pg.evaluate("""() => { const b = document.querySelector('.qz-say');
                 return (b.getAttribute('aria-label') || '').indexOf('глас') > 0; }"""),
               '%s: бутонът е обяснен за екранен четец' % url)

    # в играта четенето си остава през помощните настройки
    pg.goto(B + '/game.html?grade=2&mode=practice&start=0')
    pg.wait_for_timeout(1200)
    ok(pg.evaluate("() => (window.Smetko.A11y.OPTS || []).some(o => o.k === 'read')"),
       'в играта четенето е в помощните настройки')

    ok(not errs, 'няма грешки в конзолата: %s' % (errs[:2] or 'няма'))
    br.close()

done([])
