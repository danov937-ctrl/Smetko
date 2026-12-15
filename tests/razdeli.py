# -*- coding: utf-8 -*-
"""Имената на разделите в „Приключение“: различни са и описват какво има вътре.

Преди имената се взимаха от мисията по средата на раздела – затова в 3. клас при
Просвета Плюс два раздела се казваха „Събиране“, а раздел с изваждане нямаше.
"""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B, INIT, ok, done

GENERIC = ('самопроверка', 'входно ниво', 'изходно ниво', 'междинно ниво', 'уча и играя', 'знам и мога')

with sync_playwright() as p:
    br = p.chromium.launch()
    c = br.new_context(viewport={'width': 1200, 'height': 900})
    c.add_init_script(INIT)
    pg = c.new_page()
    errs = []
    pg.on('pageerror', lambda e: errs.append(str(e)))
    pg.goto(B + '/game.html?grade=3&mode=adventure&start=0')
    pg.wait_for_timeout(1800)

    ok(pg.evaluate("() => typeof window.Smetko.MapNames === 'function'"), 'имената на разделите се смятат')

    data = pg.evaluate("""() => {
      const out = [];
      const books = window.Smetko.Books && window.Smetko.Books.BOOKS;
      if (!books) return 'няма учебници';
      for (const g of ['1','2','3','4']) for (const b of (books[g] || [])) {
        out.push({ g: g, pub: b.publisher, id: b.id, names: window.Smetko.MapNames(b.missions) });
      }
      return out;
    }""")
    ok(isinstance(data, list) and len(data) >= 8, 'намерени са учебниците (%s)' % (len(data) if isinstance(data, list) else data))

    if isinstance(data, list):
        bad_dup, bad_pref, bad_gen, empty = [], [], [], []
        for b in data:
            n = b['names']
            if len(n) != len(set(n)):
                bad_dup.append('%s кл. %s' % (b['g'], b['pub']))
            # „изглеждат еднакво“ = съвпадат по първите 12 видими знака
            keys = [x.lower()[:12] for x in n]
            if len(keys) != len(set(keys)):
                bad_pref.append('%s кл. %s: %s' % (b['g'], b['pub'], ' | '.join(n)))
            for x in n:
                if any(x.lower().startswith(g) for g in GENERIC) and len(n) > 1:
                    bad_gen.append('%s кл. %s: %s' % (b['g'], b['pub'], x))
                if not x.strip():
                    empty.append('%s кл. %s' % (b['g'], b['pub']))
        ok(not bad_dup, 'никой учебник няма два еднакви раздела: %s' % (bad_dup or 'наред'))
        ok(not bad_pref, 'няма два раздела, които да изглеждат еднакво: %s' % (bad_pref or 'наред'))
        ok(not bad_gen, 'разделите не се казват „Самопроверка“ и подобни: %s' % (bad_gen[:3] or 'наред'))
        ok(not empty, 'всеки раздел си има име: %s' % (empty or 'наред'))

        pp3 = [b for b in data if b['id'] == 'pp3']
        if pp3:
            n = [x.lower() for x in pp3[0]['names']]
            heads = [x[:12] for x in n]
            ok(len(heads) == len(set(heads)), '3. клас Просвета Плюс: разделите се различават на пръв поглед (%s)' % ', '.join(pp3[0]['names']))
            ok(any(x.startswith('изваждане') for x in n), '3. клас Просвета Плюс: има и раздел за изваждане')

    # и на самата карта се виждат същите имена
    pg.wait_for_timeout(400)
    shown = pg.evaluate("() => [...document.querySelectorAll('#map-chapters .ch small')].map(e => e.textContent.trim())")
    ok(len(shown) > 1, 'картата показва разделите (%d)' % len(shown))
    ok(len(shown) == len(set(shown)), 'на картата няма два еднакви раздела: %s' % ' | '.join(shown))


    # --- и самите данни на учебниците: всяка мисия ражда ли задачи
    audit = pg.evaluate("""() => {
      const S = window.Smetko, E = S.MathEngine, books = S.Books.BOOKS;
      const bad = { nosk: [], broken: [], lvl: [], thin: [] }, seen = {};
      for (const g of ['1','2','3','4']) for (const b of (books[g] || [])) {
        if (!b.missions || b.missions.length < 20) bad.thin.push(g + 'кл ' + b.publisher);
        (b.missions || []).forEach((m) => {
          const title = m[0], sk = m[1], lvl = m[2];
          if (!sk || !sk.length) bad.nosk.push(g + 'кл ' + b.publisher + ': ' + title);
          if (!(lvl >= 1 && lvl <= 3)) bad.lvl.push(g + 'кл ' + b.publisher + ': ' + title);
          (sk || []).forEach((pair) => {
            const key = g + '|' + pair[0];
            if (seen[key]) return; seen[key] = 1;
            try {
              const t = E.generateSkill(+g, pair[0], 2);
              if (!t || t.q == null || t.answer == null) bad.broken.push(key);
            } catch (e) { bad.broken.push(key + ' (' + String(e).slice(0, 40) + ')'); }
          });
        });
      }
      return { bad: bad, skills: Object.keys(seen).length };
    }""")
    a = audit['bad']
    ok(audit['skills'] > 150, 'проверени са уменията от всички учебници (%d)' % audit['skills'])
    ok(not a['thin'], 'никой учебник не е наполовина празен: %s' % (a['thin'][:3] or 'наред'))
    ok(not a['nosk'], 'всяка мисия има поне едно умение: %s' % (a['nosk'][:3] or 'наред'))
    ok(not a['lvl'], 'всяка мисия е с ниво от 1 до 3: %s' % (a['lvl'][:3] or 'наред'))
    ok(not a['broken'], 'всяко умение ражда задача: %s' % (a['broken'][:5] or 'наред'))

    ok(not errs, 'без грешки: %s' % (errs[:1] or 'няма'))
    br.close()

done([])
