"""Независима проверка на работните листове за печат.

Чете вече отпечатания лист от страницата и преизчислява отговорите сам, без да
пита машината: за задачите, които са чиста сметка, смята наум; за останалите
проверява уравнението, което стои на страницата с отговорите. Така една грешка в
машината и същата грешка в проверката не могат да се прикрият взаимно.
"""
import re
import sys

sys.path.insert(0, '/home/claude/smetko/tests')
from playwright.sync_api import sync_playwright          # noqa: E402
from lib import B, INIT, ok, done                        # noqa: E402

errs = []

# „47 + 38 =“ и подобните: само чиста сметка, нищо с думи
BARE = re.compile(r'^(\d+)\s*([+\-−–·*:×÷])\s*(\d+)\s*=$')
# цялото решение, с колкото члена и да е: „1 + 2 + 2 = 5“, „4 · 3 − 2 = 10“
KEY = re.compile(r'^([\d\s+\-−–·*:×÷().]+?)\s*=\s*(\d[\d\s]*)$')


def num(s):
    return int(re.sub(r'[\s  ]', '', s))


def value_of(key):
    """Пресмята лявата страна на решението и я връща заедно с дясната.

    Връща (None, защо) за всичко, което не е чиста сметка: мерки, думи,
    деление с остатък. По-добре да пропусне, отколкото да отсъди погрешно.
    """
    k = key.replace('⬜', '').replace('□', '').replace('\u00a0', ' ').replace('\u2009', '')
    m = KEY.match(k.strip())
    if not m:
        return None, 'решение без уравнение'
    lhs, rhs = m.group(1), m.group(2)
    expr = (lhs.replace('−', '-').replace('–', '-').replace('·', '*')
            .replace('×', '*').replace('÷', '/').replace(':', '/').replace(' ', ''))
    if not re.fullmatch(r'[0-9+\-*/().]+', expr) or not re.search(r'\d', expr):
        return None, 'решение без уравнение'
    if re.search(r'\d\s*\.\s*\d', expr):          # десетична точка – не я пресмятаме
        return None, 'с десетична дроб'
    try:
        got = eval(expr, {'__builtins__': {}}, {})   # само цифри и знаци, проверени отгоре
    except Exception:
        return None, 'решение без уравнение'
    if got != int(got):
        return None, 'деление с остатък'
    return (int(got), num(rhs)), ''


def apply(a, op, b):
    if op in '+':
        return a + b
    if op in '-−–':
        return a - b
    if op in '·*×':
        return a * b
    if op in ':÷':
        return a / b if b else None
    return None


with sync_playwright() as p:
    br = p.chromium.launch()
    c = br.new_context(viewport={'width': 1200, 'height': 900})
    c.add_init_script(INIT)
    pg = c.new_page()
    pg.on('pageerror', lambda e: errs.append('js: %s' % e))
    pg.on('console', lambda m: errs.append(m.text) if m.type == 'error' else None)

    pg.goto(B + '/rabotni-listove.html')
    pg.wait_for_timeout(1500)
    ok(pg.evaluate("() => !!document.querySelector('#ws-sheet ol')"), 'листът се построява при отваряне')

    checked = bad = sheets = tasks_seen = bare = eqs = 0
    skipped = {}
    problems = []

    def grab():
        """Връща отпечатаните задачи и ключа, както ги вижда човек на хартия."""
        return pg.evaluate("""() => {
          const t = [...document.querySelectorAll('#ws-sheet li')].map(li => {
            const cl = li.cloneNode(true);
            cl.querySelectorAll('.ws-opts, .ws-fig, .ws-tag').forEach(x => x.remove());
            return {
              text: cl.innerText.replace(/\\s+/g, ' ').trim(),
              opts: [...li.querySelectorAll('.ws-opts span')].map(s => s.innerText.trim()),
              hasFig: !!li.querySelector('.ws-fig')
            };
          });
          const k = [...document.querySelectorAll('#ws-key li')].map(li => li.innerText.trim());
          return { t, k };
        }""")

    for grade in ('1', '2', '3', '4'):
        pg.select_option('#ws-grade', grade)
        pg.wait_for_timeout(500)
        topics = pg.evaluate("() => [...document.querySelectorAll('#ws-topic option')].map(o => o.value)")
        for kind in ('sheet', 'week', 'nvo') if grade == '4' else ('sheet', 'week'):
            pg.select_option('#ws-kind', kind)
            pg.wait_for_timeout(300)
            for topic in topics[:6]:
                for level in ('1', '3'):
                    # в режим НВО темата и трудността са заключени – не ги пипаме
                    if not pg.evaluate("() => document.querySelector('#ws-topic').disabled"):
                        pg.select_option('#ws-topic', topic)
                    if not pg.evaluate("() => document.querySelector('#ws-level').disabled"):
                        pg.select_option('#ws-level', level)
                    pg.evaluate("() => document.querySelector('#ws-new') && document.querySelector('#ws-new').click()")
                    pg.wait_for_timeout(420)
                    g = grab()
                    sheets += 1
                    if not g['t']:
                        problems.append('празен лист: %s клас, %s, %s' % (grade, kind, topic))
                        continue
                    if len(g['k']) != len(g['t']):
                        problems.append('%d задачи, а %d отговора (%s клас, %s, %s)'
                                        % (len(g['t']), len(g['k']), grade, kind, topic))
                        continue
                    for task, key in zip(g['t'], g['k']):
                        tasks_seen += 1
                        txt = task['text']
                        if task['opts']:
                            # задача с готови отговори: ключът е буква
                            letters = [o.split(')')[0].strip() for o in task['opts']]
                            vals = [o.split(')', 1)[1].strip() if ')' in o else o for o in task['opts']]
                            # вариантите могат да са фигури: тогава няма текст за сравняване
                            words = [v for v in vals if v]
                            if len(words) == len(vals) and len(set(words)) != len(words):
                                problems.append('повторен вариант: %s' % txt[:60])
                            if key not in letters:
                                problems.append('ключът „%s“ не е сред %s: %s' % (key, letters, txt[:50]))
                                bad += 1
                                continue
                            picked = vals[letters.index(key)]
                            m = BARE.match(txt.replace('⬜', '').replace('□', '').strip())
                            if m and not task['hasFig']:
                                want = apply(num(m.group(1)), m.group(2), num(m.group(3)))
                                if want is None or want != int(want):
                                    skipped['деление с остатък'] = skipped.get('деление с остатък', 0) + 1
                                    continue
                                checked += 1
                                bare += 1
                                if num(picked) != int(want):
                                    bad += 1
                                    problems.append('%s → ключът сочи %s, а е %d' % (txt, picked, int(want)))
                            else:
                                skipped['с думи или фигура'] = skipped.get('с думи или фигура', 0) + 1
                        else:
                            # задача за писане: ключът е самото решение
                            want, why = value_of(key)
                            if want is None:
                                skipped[why] = skipped.get(why, 0) + 1
                                continue
                            checked += 1
                            eqs += 1
                            if want[0] != want[1]:
                                bad += 1
                                problems.append('в отговорите пише „%s“, а лявата страна прави %s' % (key, want[0]))

    ok(sheets >= 50, 'построени са много листове (%d)' % sheets)
    ok(tasks_seen >= 800, 'прегледани задачи (%d)' % tasks_seen)
    ok(bare >= 30, 'проверени сметки с готови отговори (%d)' % bare)
    ok(eqs >= 200, 'проверени решения от страницата с отговори (%d)' % eqs)
    ok(bad == 0, 'отговорите са верни: %s' % (problems[:3] or 'всички %d проверени са наред' % checked))
    ok(not [x for x in problems if 'задачи, а' in x or 'празен' in x or 'повторен' in x],
       'листът и ключът си съответстват: %s' % ([x for x in problems if 'задачи, а' in x or 'празен' in x or 'повторен' in x][:2] or 'да'))
    print('   пропуснати (не могат да се сметнат отвън): %s' % skipped)

    # ---------------- коледният календар: 24 врати × 4 класа ----------------
    pg.goto(B + '/koleden-kalendar.html')
    pg.wait_for_timeout(1600)
    adv = pg.evaluate("""() => {
      const A = window.Smetko.Advent, E = window.Smetko.MathEngine, out = [];
      if (!A || !A.taskFor) return null;
      for (const g of [1, 2, 3, 4]) for (let n = 1; n <= 24; n++) {
        const t = A.taskFor(n, g);
        if (!t) { out.push({ g, n, missing: true }); continue; }
        const o = { g, n, q: String(t.q), full: String(t.full || ''), a: String(t.answer), kind: t.kind };
        if (t.dots) {
          const h = E.dotsHTML(t.dots), d = document.createElement('div');
          d.innerHTML = h;
          o.dotsOp = t.dots.op;
          o.drawn = d.querySelectorAll('i').length;
          o.crossed = d.querySelectorAll('i.x').length;
          o.groups = [...d.querySelectorAll('.grp')].map(x => x.querySelectorAll('i').length);
        }
        out.push(o);
      }
      return out;
    }""")
    ok(adv is not None, 'календарът дава задачите си')
    adv = adv or []
    ok(len(adv) == 96, 'двайсет и четири врати за всеки клас (%d)' % len(adv))
    ok(not [x for x in adv if x.get('missing')], 'всеки ден има задача: %s'
       % ([('%d клас, ден %d' % (x['g'], x['n'])) for x in adv if x.get('missing')][:3] or 'да'))

    acheck = abad = []
    acheck, abad = 0, []
    for x in adv:
        if x.get('missing'):
            continue
        v, why = value_of(x['full'])
        if v is not None:
            acheck += 1
            if v[0] != v[1]:
                abad.append('%d клас, ден %d: %s' % (x['g'], x['n'], x['full']))
    ok(acheck >= 40, 'проверени сметки в календара (%d)' % acheck)
    ok(not abad, 'отговорите в календара са верни: %s' % (abad[:3] or 'всички %d проверени са наред' % acheck))

    # точиците са част от задачата: трябва да са нарисувани и да отговарят на числата
    dots = [x for x in adv if x.get('dotsOp')]
    dbad = []
    for x in dots:
        if not x.get('drawn'):
            dbad.append('%d клас, ден %d: няма нарисувани точици' % (x['g'], x['n']))
            continue
        if x['dotsOp'] == 'count' and x['drawn'] != int(x['a']):
            dbad.append('%d клас, ден %d: %d точици, а отговорът е %s' % (x['g'], x['n'], x['drawn'], x['a']))
        if x['dotsOp'] == '+' and len(x['groups']) == 2 and sum(x['groups']) != int(x['a']):
            dbad.append('%d клас, ден %d: %s точици, а сборът е %s' % (x['g'], x['n'], x['groups'], x['a']))
        if x['dotsOp'] == '-' and x['drawn'] - x['crossed'] != int(x['a']):
            dbad.append('%d клас, ден %d: %d точици без %d зачертани, а остават %s'
                        % (x['g'], x['n'], x['drawn'], x['crossed'], x['a']))
    ok(len(dots) >= 5, 'календарът има задачи с точици (%d)' % len(dots))
    ok(not dbad, 'точиците отговарят на задачата: %s' % (dbad[:3] or 'всички %d са наред' % len(dots)))

    # и на самата страница, не само в кода
    pg.evaluate("() => { const s = document.querySelector('#ac-grade'); if (s) { s.value = '1'; s.dispatchEvent(new Event('change')); } }")
    pg.wait_for_timeout(700)
    day = next((x['n'] for x in dots if x['g'] == 1 and x['dotsOp'] == 'count'), None)
    if day:
        el = pg.query_selector('.ac-day[data-d="%d"]' % day) or pg.query_selector('.ac-day:nth-child(%d)' % day)
        if el:
            el.click()
            pg.wait_for_timeout(600)
            want = next(int(x['a']) for x in dots if x['g'] == 1 and x['n'] == day)
            shown = pg.evaluate("() => document.querySelectorAll('.ac-fig .dots i, .ac-q + .ac-fig .dots i').length")
            ok(shown == want, 'на екрана се виждат точно толкова точици, колкото е отговорът (%d от %d)' % (shown, want))

    ok(not errs, 'няма грешки в конзолата: %s' % (errs[:2] or 'няма'))
    br.close()

done([])
