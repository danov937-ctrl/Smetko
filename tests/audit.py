# -*- coding: utf-8 -*-
"""Обща проверка на всички страници: как изглеждат на тесен телефон и дали нещо гърми.

Не е част от run.sh – пуска се ръчно, когато се търсят проблеми:
    python3 -I tests/audit.py            (всички страници)
    python3 -I tests/audit.py koleden    (само страниците с това в името)
"""
import glob, json, os, re, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B

HERE = os.path.dirname(os.path.abspath(__file__))
PUB = os.path.abspath(os.path.join(HERE, '..', 'public_html'))
NARROW, WIDE = 320, 1280
only = sys.argv[1] if len(sys.argv) > 1 else ''

pages = sorted(os.path.basename(p) for p in glob.glob(os.path.join(PUB, '*.html')))
pages = [p for p in pages if not p.startswith('_') and (not only or only in p)]

CHECK = """(w) => {
  const out = { over: [], small: [], noalt: [], clipped: [] };
  const doc = document.documentElement;
  if (doc.scrollWidth > w + 2) {
    [...document.querySelectorAll('body *')].forEach(e => {
      const s = getComputedStyle(e);
      if (s.position === 'fixed' || s.display === 'none' || s.visibility === 'hidden') return;
      const r = e.getBoundingClientRect();
      if (r.width === 0 || r.height === 0) return;
      if (e.closest('.skip, [hidden]')) return;
      let anc = e.parentElement, clipped = false;
      while (anc && anc !== document.body) {
        const ac = getComputedStyle(anc);
        if (ac.overflow === 'hidden' || ac.overflowX === 'hidden' || ac.overflowX === 'clip') { clipped = true; break; }
        anc = anc.parentElement;
      }
      if (clipped) return;
      if (r.right > w + 2 || r.left < -2) {
        // интересува ни най-външният виновник, не всяко дете в него
        let p = e.parentElement, inner = false;
        while (p && p !== document.body) {
          const pr = p.getBoundingClientRect();
          if (pr.right > w + 2 || pr.left < -2) { inner = true; break; }
          p = p.parentElement;
        }
        if (!inner) out.over.push({ t: e.tagName.toLowerCase(), c: (e.className || '').toString().slice(0, 40),
                                    l: Math.round(r.left), r: Math.round(r.right) });
      }
    });
  }
  // бутони и връзки, по които се цели с пръст
  [...document.querySelectorAll('a, button, input[type=checkbox], input[type=radio], select')].forEach(e => {
    const s = getComputedStyle(e);
    if (s.display === 'none' || s.visibility === 'hidden' || s.position === 'fixed') return;
    const r = e.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) return;
    const inProse = e.tagName === 'A' && e.parentElement
      && /^(P|LI|SMALL|TD|SPAN|H1|H2|H3|H4)$/.test(e.parentElement.tagName);
    if (!inProse && !e.closest('nav, footer, .mob-nav, .crumbs, .foot, .skip-print, label')
        && (r.height < 32 || r.width < 32)) {
      out.small.push({ t: e.tagName.toLowerCase(), c: (e.className || '').toString().slice(0, 30),
                       txt: (e.textContent || '').trim().slice(0, 22), w: Math.round(r.width), h: Math.round(r.height) });
    }
  });
  // картинки без описание
  [...document.querySelectorAll('img')].forEach(e => {
    if (!e.getAttribute('alt') && !e.getAttribute('aria-hidden')) out.noalt.push(e.getAttribute('src') || '?');
  });
  // текст, който излиза от кутията си
  [...document.querySelectorAll('h1, h2, h3, p, li, td, b, span.pill, .chip')].forEach(e => {
    if (e.scrollWidth > e.clientWidth + 4 && e.clientWidth > 40 && getComputedStyle(e).overflow !== 'auto'
        && getComputedStyle(e).textOverflow !== 'ellipsis') {
      out.clipped.push({ t: e.tagName.toLowerCase(), c: (e.className || '').toString().slice(0, 30),
                         txt: (e.textContent || '').trim().slice(0, 30), sw: e.scrollWidth, cw: e.clientWidth });
    }
  });
  return out;
}"""

found = {'over': [], 'small': [], 'noalt': [], 'clipped': [], 'err': []}

with sync_playwright() as p:
    br = p.chromium.launch()
    for w in (NARROW, WIDE):
        c = br.new_context(viewport={'width': w, 'height': 900}, device_scale_factor=1)
        pg = c.new_page()
        errs = []
        pg.on('pageerror', lambda e: errs.append(str(e)))
        pg.on('console', lambda m: m.type == 'error' and errs.append(m.text[:160]))
        for name in pages:
            errs.clear()
            try:
                pg.goto(B + '/' + name, wait_until='load', timeout=20000)
                pg.wait_for_timeout(900)
                r = pg.evaluate(CHECK, w)
            except Exception as e:
                found['err'].append((name, w, 'не се зарежда: %s' % str(e)[:80]))
                continue
            for o in r['over']:
                found['over'].append((name, w, '%s.%s излиза (%d→%d)' % (o['t'], o['c'], o['l'], o['r'])))
            if w == NARROW:
                for s in r['small'][:4]:
                    found['small'].append((name, w, '%s "%s" %dx%d' % (s['t'], s['txt'], s['w'], s['h'])))
            for a in r['noalt'][:3]:
                found['noalt'].append((name, w, 'img без alt: %s' % a[:60]))
            for cl in r['clipped'][:3]:
                found['clipped'].append((name, w, '%s "%s" %d>%d' % (cl['t'], cl['txt'], cl['sw'], cl['cw'])))
            for e in errs[:2]:
                found['err'].append((name, w, e))
        c.close()
    br.close()

TITLES = {'over': 'ИЗЛИЗА ВСТРАНИ', 'clipped': 'ОТРЯЗАН ТЕКСТ', 'small': 'ТВЪРДЕ МАЛКИ ЗА ПРЪСТ (320px)',
          'noalt': 'КАРТИНКИ БЕЗ ОПИСАНИЕ', 'err': 'ГРЕШКИ'}
total = 0
for k in ('err', 'over', 'clipped', 'small', 'noalt'):
    if not found[k]:
        continue
    print('\n=== %s (%d) ===' % (TITLES[k], len(found[k])))
    seen = set()
    for name, w, msg in found[k]:
        key = (name, msg)
        if key in seen:
            continue
        seen.add(key)
        total += 1
        print('  %-42s %4dpx  %s' % (name, w, msg))
print('\nстраници: %d · находки: %d' % (len(pages), total))
