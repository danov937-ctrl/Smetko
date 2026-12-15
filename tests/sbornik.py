# -*- coding: utf-8 -*-
"""Верни ли са задачите и ключът в сборника за НВО.

Сборникът се печата на хартия – грешка в него не може да се поправи после.
Затова всичко се пресмята наново, независимо от генератора: отговорът се връща
в условието, буквата от ключа се проследява до стойността, която сочи, и се
сверява с решението.

Данните идват от tools/sbornik/tasks.json (пише ги tools/sbornik.js).
"""
import json, os, re, subprocess, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from lib import ok, done

ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..'))
DATA = os.path.join(ROOT, 'tools', 'sbornik', 'tasks.json')

if not os.path.isfile(DATA) or os.path.getmtime(DATA) < os.path.getmtime(os.path.join(ROOT, 'tools', 'sbornik.js')):
    subprocess.run(['node', os.path.join(ROOT, 'tools', 'sbornik.js')], cwd=ROOT,
                   capture_output=True, text=True, timeout=600)

d = json.load(open(DATA, encoding='utf-8'))
TESTS = [('тренировъчен %d' % t['no'], t['tasks']) for t in d['trains']] + \
        [('изпитен %d' % e['no'], e['tasks']) for e in d['exams']]
ALL = [(name, i + 1, t) for name, ts in TESTS for i, t in enumerate(ts)]

NUM = re.compile(r'^-?\d+(?:[.,]\d+)?$')


def num(s):
    """Число от текст: махаме интервалите между хилядите и минуса-тире."""
    s = str(s).replace(' ', '').replace(' ', '').replace(' ', '')
    s = s.replace('−', '-').replace('–', '-').replace(',', '.')
    return float(s) if NUM.match(s) else None


def ev(expr):
    """Собствен пресмятач: + − · : с приоритет и скоби. Нищо от генератора."""
    s = str(expr).replace(' ', '').replace(' ', '').replace(' ', '')
    s = s.replace('−', '-').replace('–', '-').replace('—', '-').replace('·', '*').replace('×', '*')
    s = s.replace(':', '/').replace('÷', '/').replace(',', '.')
    if not s or not re.fullmatch(r'[-+*/().0-9]+', s):
        return None
    try:
        v = eval(compile(s, '<expr>', 'eval'), {'__builtins__': {}}, {})   # само цифри и знаци
        return float(v)
    except Exception:
        return None


bad_struct, bad_ans, bad_letter, bad_dup, bad_full, bad_cmp = [], [], [], [], [], []
n_ans = n_letter = n_full = n_cmp = 0

for name, no, t in ALL:
    q, a, full = str(t.get('q', '')), t.get('answer', None), str(t.get('full', '') or '')
    where = '%s, задача %d' % (name, no)
    if not q or a is None or str(a) == '':
        bad_struct.append(where + ': няма условие или отговор')
        continue

    ch = t.get('choices')
    # --- задачи с букви: а) 9238, б) 9338 ...
    if isinstance(ch, list) and ch and isinstance(ch[0], str) and re.match(r'^[абвг]\)', ch[0]):
        n_letter += 1
        letters = [c.split(')')[0].strip() for c in ch]
        vals = [c.split(')', 1)[1].strip() for c in ch]
        if letters != ['а', 'б', 'в', 'г'][:len(letters)]:
            bad_letter.append(where + ': буквите не са по ред (%s)' % ', '.join(letters))
        elif str(a) not in letters:
            bad_letter.append(where + ': ключът сочи буква „%s“, а я няма' % a)
        else:
            picked = vals[letters.index(str(a))]
            # слагаме избраната стойност на мястото на квадратчето и смятаме наново –
            # така е все едно къде стои неизвестното, отляво или отдясно
            if '{?}' in q:
                filled = q.replace('{?}', picked)
                if '=' in filled:
                    lv, rv = ev(filled.split('=', 1)[0]), ev(filled.split('=', 1)[1])
                    if lv is not None and rv is not None and abs(lv - rv) > 1e-9:
                        bad_letter.append('%s: %s с %s) %s дава %g ≠ %g' % (where, q, a, picked, lv, rv))
            elif '=' in full:
                right, got = num(full.rsplit('=', 1)[1].strip().rstrip('.')), num(picked)
                if right is not None and got is not None and abs(right - got) > 1e-9:
                    bad_letter.append('%s: ключът сочи %s) %s, а решението дава %g' % (where, a, picked, right))
            nums = [num(v) for v in vals]
            if all(x is not None for x in nums) and len(set(nums)) != len(nums):
                bad_letter.append(where + ': два еднакви отговора за избор (%s)' % ', '.join(vals))

    # --- задачи с готови стойности (обекти със стойност и изглед)
    elif isinstance(ch, list) and ch and isinstance(ch[0], dict):
        vs = [c.get('v') for c in ch]
        if a not in vs:
            bad_letter.append(where + ': верният отговор го няма сред възможностите')
        if len(set(map(str, vs))) != len(vs):
            bad_letter.append(where + ': два еднакви отговора за избор')

    # --- сравняване: < = >
    if str(a) in ('<', '=', '>') and '{?}' in q:
        left, right = q.split('{?}')
        l, r = ev(left), ev(right)
        if l is not None and r is not None:
            n_cmp += 1
            good = (l < r) if a == '<' else (l > r) if a == '>' else (l == r)
            if not good:
                bad_cmp.append('%s: %s, а ключът казва „%s“' % (where, q, a))

    # --- отговорът, върнат в условието
    if '{?}' in q and str(a) not in ('<', '=', '>') and not re.match(r'^[абвг]$', str(a)):
        filled = q.replace('{?}', str(a))
        if re.fullmatch(r'[\s\d+\-*/:·×÷−–—().,=]+', filled.replace(' ', ' ')) and '=' in filled:
            l, r = filled.split('=', 1)
            lv, rv = ev(l), ev(r)
            if lv is not None and rv is not None:
                n_ans += 1
                if abs(lv - rv) > 1e-9:
                    bad_ans.append('%s: %s с отговор %s дава %g ≠ %g' % (where, q, a, lv, rv))

    # --- сметката в решението (пропускаме преобразуванията на мерки)
    if '=' in full:
        sides = full.split('=')
        if len(sides) == 2:
            u = [''.join(re.findall(r'[^\W\d_]+', s, re.UNICODE)) for s in sides]
            if u[0] == u[1]:
                lv, rv = ev(re.sub(r'[^\d+\-*/:·×÷−–—().,\s]', ' ', sides[0])), \
                         ev(re.sub(r'[^\d+\-*/:·×÷−–—().,\s]', ' ', sides[1]))
                if lv is not None and rv is not None:
                    n_full += 1
                    if abs(lv - rv) > 1e-9:
                        bad_full.append('%s: решението „%s“ дава %g ≠ %g' % (where, full, lv, rv))

# --- задачите с разширен отговор: всяка сметка в решението трябва да излиза
bad_sol, n_sol = [], 0


VAR = re.compile(r'(^|[\s(+\-*/:])([a-zA-Zа-яА-Я])(\s|$|[+\-*/:)=])')


def check_solution(where, sol_html):
    """Всеки ред от решението се разбива на отделни равенства и се пресмята наново.

    Уравненията с неизвестно („x + 729 = 4302“) не се пресмятат наум: търси се
    решението по-надолу („x = 3573“) и се замества обратно."""
    global n_sol
    txt = re.sub(r'<[^>]+>', '\n', str(sol_html))
    pieces = [x.strip() for x in re.split(r'[\n;]+', txt) if x.strip()]

    # 1) уравнения с неизвестно – заместваме намерената стойност обратно
    sols, eqs = {}, []
    for piece in pieces:
        m = re.match(r'^\s*([a-zA-Zа-яА-Я])\s*=\s*([\d\u00a0 ]+)\s*$', piece)
        if m:
            v = num(m.group(2))
            if v is not None:
                sols[m.group(1)] = v
        elif piece.count('=') == 1 and VAR.search(piece.split('=')[0]):
            eqs.append(piece)
    for piece in eqs:
        mv = VAR.search(piece.split('=')[0])
        name_v = mv.group(2)
        if name_v not in sols:
            continue
        filled = re.sub(r'(^|[\s(+\-*/:])' + re.escape(name_v) + r'(\s|$|[+\-*/:)=])',
                        lambda mm: mm.group(1) + str(int(sols[name_v])) + mm.group(2), piece)
        l_, r_ = filled.split('=')
        lv, rv = ev(re.sub(r'[^\d+\-*/:·×÷−–—().,\s]', ' ', l_)), ev(re.sub(r'[^\d+\-*/:·×÷−–—().,\s]', ' ', r_))
        if lv is None or rv is None:
            continue
        n_sol += 1
        if abs(lv - rv) > 1e-9:
            bad_sol.append('%s: „%s“ с %s = %g не излиза' % (where, piece[:50], name_v, sols[name_v]))

    for piece in pieces:
        if piece.count('=') == 1 and VAR.search(piece.split('=')[0]):
            continue      # уравнение – вече е проверено по-горе
        if piece.count('=') != 1:
            continue
        # деление с остатък: „50 : 6 = 8 и остатък 2“ – проверява се 8 · 6 + 2 = 50
        rem = re.match(r'\s*([\d\u00a0 ]+)\s*[:÷]\s*([\d\u00a0 ]+)\s*=\s*([\d]+)\s*и\s*остатък\s*([\d]+)', piece)
        if rem:
            a_, b_, qt, rr = (num(x) for x in rem.groups())
            if None not in (a_, b_, qt, rr):
                n_sol += 1
                if abs(qt * b_ + rr - a_) > 1e-9 or rr >= b_:
                    bad_sol.append('%s: „%s“ не излиза (%g · %g + %g ≠ %g)' % (where, piece[:60], qt, b_, rr, a_))
            continue
        left, right = piece.split('=')
        # отрязваме думите след числото отдясно („42 евро“, „9 рафта“)
        lm = re.sub(r'[^\d+\-*/:·×÷−–—().,\s]', ' ', left)
        rm = re.match(r'[\s\d.,\u00a0]+', right.strip())
        if not rm:
            continue
        lv, rv = ev(lm), ev(rm.group(0))
        if lv is None or rv is None:
            continue
        n_sol += 1
        if abs(lv - rv) > 1e-9:
            bad_sol.append('%s: „%s“ дава %g ≠ %g' % (where, piece[:60], lv, rv))


for e in d['exams']:
    for j, x in enumerate(e.get('ext') or []):
        check_solution('изпитен %d, задача с решение %d' % (e['no'], j + 1), x.get('sol', ''))
    w3 = e.get('w3') or {}
    for j, sol in enumerate(w3.get('sol') or []):
        check_solution('изпитен %d, подусловие %d' % (e['no'], j + 1), sol)

for name, ts in TESTS:
    qs = [str(x.get('q', '')) for x in ts]
    dup = [x for x in set(qs) if qs.count(x) > 1]
    if dup:
        bad_dup.append('%s: една и съща задача два пъти – %s' % (name, dup[0][:50]))

ok(len(TESTS) == 32, 'сборникът има 32 теста (%d)' % len(TESTS))
ok(len(ALL) >= 480, 'сборникът има всичките си задачи с отговор (%d)' % len(ALL))
ok(not bad_struct, 'всяка задача има условие и отговор: %s' % (bad_struct[:3] or 'наред'))
ok(n_ans > 50, 'проверени отговори с пресмятане (%d)' % n_ans)
ok(not bad_ans, 'отговорът прави условието вярно: %s' % (bad_ans[:3] or 'всички %d са наред' % n_ans))
ok(n_letter > 150, 'проверени задачи с избираем отговор (%d)' % n_letter)
ok(not bad_letter, 'буквата в ключа сочи верния отговор: %s' % (bad_letter[:3] or 'всички %d са наред' % n_letter))
ok(n_cmp > 5, 'проверени задачи за сравняване (%d)' % n_cmp)
ok(not bad_cmp, 'сравненията са верни: %s' % (bad_cmp[:3] or 'всички %d са наред' % n_cmp))
ok(n_full > 100, 'проверени решения (%d)' % n_full)
ok(not bad_full, 'сметката в решението излиза: %s' % (bad_full[:3] or 'всички %d са наред' % n_full))
ok(not bad_dup, 'никой тест не повтаря задача: %s' % (bad_dup[:3] or 'наред'))
ok(n_sol > 50, 'проверени сметки в писаните решения (%d)' % n_sol)
ok(not bad_sol, 'сметките в писаните решения излизат: %s' % (bad_sol[:3] or 'всички %d са наред' % n_sol))

done([])
