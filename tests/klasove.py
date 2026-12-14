# -*- coding: utf-8 -*-
"""Състезание между класове по темата на седмицата: класира се честно и показва участието."""
import json, os, subprocess, sys, urllib.request
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from lib import B, ok, done

API = B + '/api/challenge.php'
HERE = os.path.dirname(os.path.abspath(__file__))
PUB = os.path.abspath(os.path.join(HERE, '..', 'public_html'))

SEED = r'''<?php
require '__LIB__';
$pdo = db();
$week = week_key();
foreach (['A','B','C'] as $i => $nm) { }
$pdo->exec("DELETE FROM challenge_scores");
$mk = function ($label, $cls, $n, $scores) use ($pdo, $week) {
    $pdo->prepare("INSERT INTO batches(label, type, max_uses, expires_at, created_at, class_name, grade, public)
                   VALUES(?, 'class', 40, date('now','+1 year'), date('now'), ?, 2, 1)")->execute([$label, $cls]);
    $bid = (int)$pdo->lastInsertId();
    foreach (range(1, $n) as $k) {
        $code = strtoupper(substr(md5($label . $k), 0, 10));
        $pdo->prepare("INSERT INTO codes(code, batch_id, type, max_uses, expires_at, created_at, revoked)
                       VALUES(?, ?, 'class', 1, date('now','+1 year'), date('now'), 0)")->execute([$code, $bid]);
        $pdo->prepare("INSERT INTO redemptions(code, device, created_at, last_seen, nickname, hidden, points, correct, stars, join_base, week_base, week, synced_at)
                       VALUES(?, ?, date('now'), date('now'), ?, 0, 0,0,0,0,0, ?, ?)")
            ->execute([$code, 'dev' . $label . $k, 'Уч' . $k, $week, time()]);
        $rid = (int)$pdo->lastInsertId();
        if (isset($scores[$k - 1])) {
            $pdo->prepare("INSERT INTO challenge_scores(rid, week, grade, best, at) VALUES(?, ?, 2, ?, datetime('now'))")
                ->execute([$rid, $week, $scores[$k - 1]]);
        }
    }
    return $bid;
};
// клас „2А“: 10 ученици, играли 5, средно 20
$mk('seed-2a', '2А', 10, [18, 19, 20, 21, 22]);
// клас „2Б“: 4 ученици, играли 4, средно 30  → трябва да води, макар да е по-малък
$mk('seed-2b', '2Б', 4, [28, 29, 31, 32]);
// клас „2В“: играли само 2 → под прага, не влиза
$mk('seed-2v', '2В', 8, [40, 40]);
echo "ok\n";
'''

seed = os.path.join(HERE, '_seed_klasove.php')
open(seed, 'w', encoding='utf-8').write(SEED.replace('__LIB__', os.path.join(PUB, 'api', 'lib.php')))
r = subprocess.run(['php', seed], capture_output=True, text=True)
os.unlink(seed)
if 'ok' not in r.stdout:
    print('FAIL не можах да напълня базата: ' + (r.stderr or r.stdout)[:300]); sys.exit(1)


def post(body):
    req = urllib.request.Request(API, data=json.dumps(body).encode(), headers={'Content-Type': 'application/json'})
    return json.loads(urllib.request.urlopen(req).read())


# без код класациите са заключени – това е старото правило, пазим го
j = post({'grade': 2, 'scope': 'classes'})
ok(j.get('ok') and (j.get('locked') or j.get('list') == []), 'без достъп класацията не се дава')

# с достъп на ученик от 2А
import sqlite3
db = os.path.join(PUB, 'api', 'data', 'smetko.sqlite')
con = sqlite3.connect(db)
code, dev = con.execute("""SELECT r.code, r.device FROM redemptions r JOIN codes c ON c.code = r.code
    JOIN batches b ON b.id = c.batch_id WHERE b.class_name = '2А' LIMIT 1""").fetchone()
con.close()

tok = subprocess.run(['php', '-r',
    'require $argv[1]; echo make_token($argv[2], $argv[3], date("Y-m-d", strtotime("+1 year")));',
    '--', os.path.join(PUB, 'api', 'lib.php'), code, dev], capture_output=True, text=True)
token = (tok.stdout or '').strip()
ok(bool(token), 'направихме достъп за проба')

j = post({'grade': 2, 'scope': 'classes', 'token': token})
ok(j.get('ok') and not j.get('locked'), 'с достъп класацията се връща')
lst = j.get('list') or []
names = [r['class'] for r in lst]
ok(len(lst) == 2, 'класовете под прага не влизат (%d: %s)' % (len(lst), ', '.join(names)))
ok('2В' not in names, 'клас с под 3 играли не се класира')
ok(names and names[0] == '2Б', 'по-малкият клас с по-добър среден резултат води (%s)' % ', '.join(names))
ok(lst[0]['avg'] > lst[1]['avg'], 'подредбата е по среден резултат (%.1f > %.1f)' % (lst[0]['avg'], lst[1]['avg']))

a = [r for r in lst if r['class'] == '2А'][0]
ok(a['played'] == 5 and a['size'] == 10, '2А: играли 5 от 10 (%s от %s)' % (a['played'], a['size']))
ok(a['share'] == 50, 'делът на игралите е верен (%d%%)' % a['share'])
ok(a['avg'] == 20.0, 'средният резултат е верен (%.1f)' % a['avg'])
ok(a['mine'] is True, 'моят клас е отбелязан')
ok(j.get('mine') and j['mine']['class'] == '2А', 'моят клас се връща отделно')
ok(all('bid' not in r for r in lst), 'вътрешните номера не изтичат навън')

# ученическата класация продължава да работи
j2 = post({'grade': 2, 'token': token})
ok(j2.get('ok') and len(j2.get('list') or []) >= 9, 'ученическата класация не е развалена (%d)' % len(j2.get('list') or []))

done([])
