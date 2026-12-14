# -*- coding: utf-8 -*-
"""Нищо не излиза встрани на тесен телефон (320px).

Задачите в тестовете се измислят наново при всяко зареждане, затова всяка страница
се проверява по няколко пъти – иначе широка задача с чертеж се хваща през път.
"""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B, ok, done

W = 320
TRIES = 6
PAGES = [
    '/',
    '/game.html',
    '/2-klas-sabirane-i-izvazhdane-do-100-s-preminavane.html',
    '/izhodno-nivo-matematika.html',
    '/tablica-za-umnozhenie.html',
    '/nvo-4-klas-probni-testove.html',
    '/listovki.html',
    '/rabotni-listove.html',
    '/koleden-kalendar.html',
    '/achievements.html',
    '/liga.html',
]

WIDEST = """(w) => {
  const doc = document.documentElement;
  if (doc.scrollWidth <= w + 2) return null;
  let worst = null;
  [...document.querySelectorAll('body *')].forEach(e => {
    const cs = getComputedStyle(e);
    if (cs.position === 'fixed' || cs.display === 'none' || cs.visibility === 'hidden') return;
    const r = e.getBoundingClientRect();
    if (r.width === 0 || r.height === 0 || r.right <= w + 2) return;
    let p = e.parentElement, clipped = false;
    while (p && p !== document.body) {
      const pc = getComputedStyle(p);
      if (pc.overflow === 'hidden' || pc.overflowX === 'hidden' || pc.overflowX === 'clip') { clipped = true; break; }
      p = p.parentElement;
    }
    if (clipped) return;
    if (!worst || r.right > worst.r) worst = { t: e.tagName.toLowerCase(), c: (e.className || '').toString().slice(0, 30), r: Math.round(r.right) };
  });
  return { doc: doc.scrollWidth, worst: worst };
}"""

with sync_playwright() as p:
    br = p.chromium.launch()
    for url in PAGES:
        bad = None
        for i in range(TRIES):
            c = br.new_context(viewport={'width': W, 'height': 900})
            pg = c.new_page()
            try:
                pg.goto(B + url, wait_until='load', timeout=20000)
                pg.wait_for_timeout(500)
                r = pg.evaluate(WIDEST, W)
            except Exception as e:
                r = None
                bad = 'не се зарежда: %s' % str(e)[:60]
            c.close()
            if bad:
                break
            if r:
                wst = r.get('worst')
                bad = 'страницата е %dpx%s' % (r['doc'], (' заради %s.%s (до %d)' % (wst['t'], wst['c'], wst['r'])) if wst else '')
                break
        ok(bad is None, '%s не излиза встрани на 320px%s' % (url, '' if bad is None else ' – ' + bad))
    br.close()

done([])
