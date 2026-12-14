# -*- coding: utf-8 -*-
"""Пробен НВО тест: след решаване излиза карта по областите на изпита."""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B, INIT, ok, done

errs = []

with sync_playwright() as p:
    br = p.chromium.launch()
    c = br.new_context(viewport={'width': 1100, 'height': 1000})
    c.add_init_script(INIT)
    pg = c.new_page()
    pg.on('pageerror', lambda e: errs.append('js: %s' % e))

    pg.goto(B + '/nvo-4-klas-probni-testove.html')
    pg.wait_for_timeout(2000)
    n = pg.evaluate("() => document.querySelectorAll('.qz').length")
    ok(n >= 1, 'страницата има пробни тестове (%d)' % n)
    # тестът тръгва с бутон, защото часовникът започва оттам
    pg.evaluate("() => document.querySelector('.qz button').click()")
    pg.wait_for_timeout(1800)
    ok(pg.evaluate("() => document.querySelectorAll('.qz-q').length") > 0, 'задачите се зареждат')
    ok(pg.evaluate("() => !!document.querySelector('.qz-time')"), 'тестът върви с хронометър')
    areas = pg.evaluate("""() => { const s = new Set();
      document.querySelectorAll('.qz-plan b').forEach(b => s.add(b.textContent.trim()));
      return [...s]; }""")
    ok(len(areas) >= 2, 'задачите са белязани по области: %s' % ', '.join(areas[:5]))

    # решаваме първия тест: половината вярно, половината грешно
    pg.evaluate("""() => {
      const el = document.querySelector('.qz'), E = window.Smetko.MathEngine;
      el.querySelectorAll('.qz-q').forEach((li, i) => {
        const inp = li.querySelector('.qz-in'), chs = li.querySelectorAll('.qz-ch');
        const t = window.__qt ? window.__qt[i] : null;
        if (chs.length) { chs[i % 2 === 0 ? 0 : Math.min(1, chs.length - 1)].click(); }
        else if (inp) { inp.value = i % 2 === 0 ? '0' : '1'; inp.dispatchEvent(new Event('input', {bubbles:true})); }
      });
    }""")
    pg.wait_for_timeout(200)
    pg.evaluate("() => document.querySelector('.qz .qz-check').click()")
    pg.wait_for_timeout(600)

    ok(pg.is_visible('.qz-map'), 'картата по областите се показва')
    rows = pg.evaluate("() => [...document.querySelectorAll('.qz-map li')].map(li => li.querySelector('.qm-name').textContent)")
    ok(len(rows) >= 2, 'картата изброява областите (%s)' % ', '.join(rows))
    nums = pg.evaluate("() => [...document.querySelectorAll('.qz-map .qm-num')].map(e => e.textContent.trim())")
    ok(all(' от ' in x for x in nums), 'за всяка област пише колко от колко (%s)' % '; '.join(nums[:3]))

    tot = pg.evaluate("""() => [...document.querySelectorAll('.qz-map .qm-num')]
      .reduce((s, e) => s + (+e.textContent.trim().split(' от ')[1] || 0), 0)""")
    qn = pg.evaluate("() => document.querySelectorAll('.qz-q').length")
    ok(tot == qn, 'сборът по области покрива всички проверени задачи (%d от %d)' % (tot, qn))

    low = pg.evaluate("() => document.querySelectorAll('.qz-map li.low').length")
    ok(low <= 1, 'най-слабата област е най-много една (%d)' % low)
    tip = pg.text_content('.qm-tip') or ''
    ok('Най-слабо' in tip or low == 0, 'казва откъде да се започне (%s)' % tip.strip()[:60])

    ok(not errs, 'няма грешки в конзолата: %s' % (errs[:2] or 'няма'))
    br.close()

done([])
