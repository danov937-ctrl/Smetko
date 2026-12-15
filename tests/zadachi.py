# -*- coding: utf-8 -*-
"""Верни ли са отговорите на задачите.

Проверява се независимо от машината: отговорът се замества в условието и изразът
се пресмята наново със собствен пресмятач. Проверява се и обяснението – дали
сметката в него излиза и дали отговорът ѝ съвпада.

Така се хвана задачата „Днес е 20 февруари. Коя дата ще бъде след 10 дни? ⬜ февруари“,
чийто отговор 2 всъщност е 2 март.
"""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright
from lib import B, INIT, ok, done

PER_SKILL = 25        # задачи на умение и ниво

JS = r"""(N) => {
  const S = window.Smetko, E = S.MathEngine, books = S.Books.BOOKS;

  /* Собствен пресмятач – нарочно не ползва нищо от машината. */
  function evalExpr(s) {
    s = String(s).replace(/ /g, ' ').replace(/[−–—]/g, '-').replace(/[·×]/g, '*')
                 .replace(/[:÷]/g, '/').replace(/\s+/g, '');
    if (!/^[-+*/()0-9.]+$/.test(s) || s === '') return null;
    let i = 0;
    function expr() { let v = term(); while (s[i] === '+' || s[i] === '-') { const o = s[i++]; const r = term(); v = o === '+' ? v + r : v - r; } return v; }
    function term() { let v = fact(); while (s[i] === '*' || s[i] === '/') { const o = s[i++]; const r = fact(); if (o === '/' && r === 0) return NaN; v = o === '*' ? v * r : v / r; } return v; }
    function fact() { if (s[i] === '(') { i++; const v = expr(); if (s[i] === ')') i++; return v; } if (s[i] === '-') { i++; return -fact(); }
      let j = i; while (i < s.length && /[0-9.]/.test(s[i])) i++; return j === i ? NaN : parseFloat(s.slice(j, i)); }
    const v = expr();
    return (i === s.length && isFinite(v)) ? v : null;
  }
  const thin = (s) => String(s).replace(/(\d)\s(?=\d{3}\b)/g, '$1');          // „13 706“ → „13706“
  // без \b – границата на дума в JS не работи с кирилица и връщаше празно
  const units = (s) => (String(s).match(/\p{L}+/gu) || []).join(' ');          // мерните думи от едната страна
  function mathOnly(s) {
    return String(s).replace(/[\p{L}]+\./gu, ' ')          // съкращения: „дес.“, „ед.“
                    .replace(/[^\d+\-*/:·×÷−–—().=\s]/gu, ' ')
                    .replace(/\s+/g, ' ').trim();
  }

  const skills = new Set();
  for (const g of ['1', '2', '3', '4']) for (const b of (books[g] || []))
    for (const m of b.missions) for (const p of (m[1] || [])) skills.add(g + '|' + p[0]);

  const badQ = [], badFull = [], badAns = [], badDate = [];
  let nQ = 0, nFull = 0, nAns = 0, nDate = 0;

  const DAYS = { януари: 31, февруари: 28, март: 31, април: 30, май: 31, юни: 30,
                 юли: 31, август: 31, септември: 30, октомври: 31, ноември: 30, декември: 31 };
  const NEXT = { януари: 'февруари', февруари: 'март', март: 'април', април: 'май', май: 'юни', юни: 'юли',
                 юли: 'август', август: 'септември', септември: 'октомври', октомври: 'ноември',
                 ноември: 'декември', декември: 'януари' };

  for (const key of skills) {
    const [g, name] = key.split('|');
    for (let lvl = 1; lvl <= 3; lvl++) for (let k = 0; k < N; k++) {
      let t;
      try { t = E.generateSkill(+g, name, lvl); } catch (e) { continue; }
      if (!t || t.q == null || t.answer == null) continue;
      const q = String(t.q), full = String(t.full || '');

      /* 1. Отговорът, върнат в условието, прави ли го вярно */
      const filled = thin(q.replace('{?}', String(t.answer)));
      if (/^[\s0-9+\-*/:·×÷−–—().,=<>]+$/.test(filled)) {
        const eq = filled.split('=');
        if (eq.length === 2) {
          const l = evalExpr(eq[0]), r = evalExpr(eq[1]);
          if (l !== null && r !== null) { nQ++; if (Math.abs(l - r) > 1e-9) badQ.push({ key, lvl, q, a: String(t.answer), got: l + ' ≠ ' + r }); }
        } else {
          const c = filled.match(/^(.*?)([<>])(.*)$/);
          if (c) { const l = evalExpr(c[1]), r = evalExpr(c[3]);
            if (l !== null && r !== null) { nQ++; const good = c[2] === '<' ? l < r : l > r;
              if (!good) badQ.push({ key, lvl, q, a: String(t.answer), got: l + ' ' + c[2] + ' ' + r }); } }
        }
      }

      /* 2. Сметката в обяснението излиза ли (без преобразуванията на мерки – там страните са в различни единици) */
      if (full.includes('=')) {
        const sides = thin(full).split('=');
        if (sides.length === 2 && units(sides[0]) === units(sides[1])) {
          const l = evalExpr(mathOnly(sides[0])), r = evalExpr(mathOnly(sides[1]));
          if (l !== null && r !== null) { nFull++; if (Math.abs(l - r) > 1e-9) badFull.push({ key, lvl, q, full, got: l + ' ≠ ' + r }); }
        }
      }

      /* 3. Отговорът личи ли в обяснението, когато то съобщава резултат */
      const a = String(t.answer).trim();
      if (full.includes('=') && /^[0-9]+$/.test(a) && t.kind !== 'choice') {
        nAns++;
        const re = new RegExp('(^|[^0-9])' + a + '([^0-9]|$)');
        if (!re.test(thin(full))) badAns.push({ key, lvl, q, a, full });
      }

      /* 4. Датите: месецът в питането трябва да е месецът на отговора */
      const m = q.match(/Днес е (\d+) ([а-я]+)\. Коя дата ще бъде след (\d+) дни\?\s*\{\?\}\s*([а-я]+)/);
      if (m) {
        nDate++;
        const d = +m[1], mon = m[2], n = +m[3], shown = m[4], dim = DAYS[mon] || 31;
        const roll = d + n > dim, expect = roll ? d + n - dim : d + n, wantMon = roll ? NEXT[mon] : mon;
        if (+t.answer !== expect || shown !== wantMon)
          badDate.push({ q, a: String(t.answer), expect, shown, wantMon });
      }
    }
  }
  return { skills: skills.size, nQ, nFull, nAns, nDate,
           badQ: badQ.slice(0, 6), cQ: badQ.length,
           badFull: badFull.slice(0, 6), cFull: badFull.length,
           badAns: badAns.slice(0, 6), cAns: badAns.length,
           badDate: badDate.slice(0, 6), cDate: badDate.length };
}"""

with sync_playwright() as p:
    br = p.chromium.launch()
    c = br.new_context(viewport={'width': 1100, 'height': 900})
    c.add_init_script(INIT)
    pg = c.new_page()
    errs = []
    pg.on('pageerror', lambda e: errs.append(str(e)))
    pg.goto(B + '/game.html?grade=3&mode=adventure&start=0')
    pg.wait_for_timeout(1800)

    r = pg.evaluate(JS, PER_SKILL)

    ok(r['skills'] > 150, 'проверени са уменията от всички учебници (%d)' % r['skills'])
    ok(r['nQ'] > 5000, 'проверени условия с отговора вътре (%d)' % r['nQ'])
    ok(r['cQ'] == 0, 'отговорът прави условието вярно: %s' % (r['badQ'] or 'всички %d са наред' % r['nQ']))
    ok(r['nFull'] > 3000, 'проверени сметки в обясненията (%d)' % r['nFull'])
    ok(r['cFull'] == 0, 'сметката в обяснението излиза: %s' % (r['badFull'] or 'всички %d са наред' % r['nFull']))
    ok(r['cAns'] == 0, 'отговорът съвпада с обяснението: %s' % (r['badAns'] or 'всички %d са наред' % r['nAns']))
    ok(r['nDate'] > 10, 'проверени задачи с дати (%d)' % r['nDate'])
    ok(r['cDate'] == 0, 'при смяна на месеца се пише новият месец: %s' % (r['badDate'] or 'всички %d са наред' % r['nDate']))

    # --- чертежите на триъгълниците: видът им трябва да личи от самите ъгли
    tri = pg.evaluate("""() => {
      const E = window.Smetko.MathEngine;
      const figs = new Set(); let n = 0, bad = [], minA = 999;
      for (let i = 0; i < 500; i++) {
        const t = E.generateSkill(3, 'triAngles', 2);
        if (!t || !t.figure) continue;
        n++; figs.add(String(t.figure));
        const m = String(t.figure).match(/points="([^"]+)"/);
        if (!m) { bad.push('няма точки'); continue; }
        const P = m[1].trim().split(/\\s+/).map(s => s.split(',').map(Number));
        if (P.length !== 3) { bad.push('не е триъгълник'); continue; }
        const ang = [0,1,2].map(j => { const a = P[j], b = P[(j+1)%3], c = P[(j+2)%3];
          const u = [b[0]-a[0], b[1]-a[1]], v = [c[0]-a[0], c[1]-a[1]];
          return Math.acos(Math.max(-1, Math.min(1, (u[0]*v[0]+u[1]*v[1]) / (Math.hypot(u[0],u[1])*Math.hypot(v[0],v[1]))))) * 180 / Math.PI; });
        const mx = Math.max.apply(null, ang), k = String(t.answer);
        const good = k === 'правоъгълен' ? Math.abs(mx - 90) < 1.5 : k === 'тъпоъгълен' ? mx > 95 : mx < 85;
        if (!good) bad.push(k + ', а най-големият ъгъл е ' + mx.toFixed(0) + '°');
        if (Math.abs(ang[0]+ang[1]+ang[2] - 180) > 1) bad.push('сборът не е 180°');
        minA = Math.min(minA, Math.min.apply(null, ang));
        for (const q of P) if (q[0] < -1 || q[0] > 211 || q[1] < -1 || q[1] > 131) bad.push('излиза от кутията');
      }
      return { n, figs: figs.size, bad: bad.slice(0,3), nbad: bad.length, minA };
    }""")
    ok(tri['n'] > 300, 'нарисувани триъгълници (%d)' % tri['n'])
    ok(tri['figs'] > 200, 'триъгълникът се чертае различно всеки път (%d различни)' % tri['figs'])
    ok(tri['nbad'] == 0, 'видът на триъгълника личи от ъглите му: %s' % (tri['bad'] or 'всички %d са наред' % tri['n']))
    ok(tri['minA'] >= 18, 'няма триъгълници-игли (най-малък ъгъл %.0f°)' % tri['minA'])

    # ---- грешните отговори за избор: типични детски грешки, не случайни числа ----
    w = pg.evaluate("""() => {
      const E = window.Smetko.MathEngine, books = window.Smetko.Books.BOOKS, skills = new Set();
      for (const g of ['1','2','3','4']) for (const b of (books[g]||[]))
        for (const m of b.missions) for (const pr of (m[1]||[])) skills.add(g+'|'+pr[0]);
      let withModel = 0, total = 0; const bad = [];
      for (const key of skills) { const [g, name] = key.split('|');
        for (let i = 0; i < 10; i++) {
          let t; try { t = E.generateSkill(+g, name, 2); } catch (e) { continue; }
          if (!t || !Number.isInteger(Number(t.answer))) continue;
          total++;
          const a = Number(t.answer), ws = E.wrongAnswers(t, 3) || [], vs = ws.map(x => x.v);
          if (ws.some(x => x.why && x.why !== 'близко число')) withModel++;
          if (vs.length < 3) bad.push('по-малко от 3 грешни отговора: ' + t.q);
          if (vs.includes(a)) bad.push('грешният съвпада с верния: ' + t.q);
          if (new Set(vs).size !== vs.length) bad.push('повторен грешен отговор: ' + t.q);
          if (vs.some(v => v < 0)) bad.push('отрицателен грешен отговор: ' + t.q);
          if (vs.some(v => !Number.isInteger(v))) bad.push('грешен отговор, който не е цяло число: ' + t.q);
        } }
      // етикетът трябва да е верен: иначе обяснението лъже детето
      for (const key of skills) { const [g, name] = key.split('|');
        for (let i = 0; i < 4; i++) {
          let t; try { t = E.generateSkill(+g, name, 2); } catch (e) { continue; }
          if (!t || !Number.isInteger(Number(t.answer))) continue;
          const a = Number(t.answer);
          for (const x of (E.wrongAnswers(t, 3) || [])) {
            if (x.why === E.WHY.place && x.v !== a * 10 && x.v !== Math.round(a / 10))
              bad.push('нарича „сбъркан разред“ нещо, което не е десет пъти: ' + a + ' → ' + x.v);
            if (x.why === E.WHY.ten && Math.abs(x.v - a) !== 10)
              bad.push('нарича „една десетица“ нещо, което не е с 10 настрани: ' + a + ' → ' + x.v);
            if (x.why === E.WHY.swap && String(x.v).length !== String(a).length)
              bad.push('нарича „разменени цифри“ число с друг брой цифри: ' + a + ' → ' + x.v);
          }
        } }

      // самите модели на грешките, върху познати случаи
      const probe = [
        [{q:'', answer:85, full:'47 + 38 = 85'}, 75, 'забравено пренасяне'],
        [{q:'', answer:25, full:'52 − 27 = 25'}, 35, 'вместо заемане'],
        [{q:'', answer:141, full:'47 · 3 = 141'}, 121, 'забравен пренос'],
        [{q:'', answer:56, full:'7 · 8 = 56'}, 49, 'съседен факт']
      ];
      for (const [t, want, what] of probe) {
        const vs = (E.wrongAnswers(t, 3) || []).map(x => x.v);
        if (!vs.includes(want)) bad.push(what + ': очаквах ' + want + ', а излязоха ' + vs.join(', '));
      }
      return { withModel, total, bad: bad.slice(0, 3), nbad: bad.length };
    }""")
    ok(w['nbad'] == 0, 'грешните отговори са редовни: %s' % (w['bad'] or 'всички %d задачи са наред' % w['total']))
    share = round(w['withModel'] / max(1, w['total']) * 100)
    ok(share >= 75, 'грешните отговори са типични детски грешки (%d%% от задачите)' % share)

    ok(not errs, 'без грешки в конзолата: %s' % (errs[:1] or 'няма'))
    br.close()

done([])
