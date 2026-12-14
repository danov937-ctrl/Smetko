<?php
/* Седмично предизвикателство.
   GET → темата на седмицата за всеки клас.
   POST {token, grade} → класацията на седмицата (само за играчи с код).
   POST {token, grade, scope:'classes'} → състезанието между класове по темата на седмицата. */
declare(strict_types=1);
require __DIR__ . '/lib.php';
const MIN_PLAYED = 3;   // толкова ученици от класа трябва да са играли, за да влезе в класирането
$week = week_key();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $g = [];
    for ($i = 1; $i <= 4; $i++) { $c = challenge_for($week, $i); $g[$i] = ['title' => $c['title'], 'skills' => $c['skills']]; }
    header('Cache-Control: public, max-age=300');
    json_out(['ok' => true, 'week' => $week, 'ends' => date('Y-m-d', strtotime('sunday this week')), 'goal' => CHALLENGE_GOAL, 'grades' => $g]);
}
if (too_many('league', 240, 600)) json_out(['ok' => false, 'error' => 'Твърде чести заявки.'], 429);
note_attempt('league');
$in = json_in();
$grade = max(1, min(4, (int)($in['grade'] ?? 1)));
$acc = league_access($in);
if (!$acc) json_out(['ok' => true, 'locked' => true, 'list' => []]);
$t = $acc['t'] ?: ['c' => '', 'd' => ''];

/* Състезание между класове по темата на седмицата.
   Класира се по среден резултат на участвал ученик, за да е честно между малки и големи
   класове; показва се и колко от класа са играли – това е, което интересува учителя. */
if (($in['scope'] ?? '') === 'classes') {
    $pdo = db();
    $st = $pdo->prepare("SELECT b.id AS bid, b.class_name, s.name AS sname, s.town,
            COUNT(DISTINCT cs.rid) AS played, SUM(cs.best) AS total, MAX(cs.best) AS top
        FROM challenge_scores cs
        JOIN redemptions r ON r.id = cs.rid
        JOIN codes c ON c.code = r.code
        JOIN batches b ON b.id = c.batch_id
        LEFT JOIN schools s ON s.id = b.school_id
        WHERE cs.week = ? AND cs.grade = ? AND r.hidden = 0 AND c.revoked = 0
          AND b.type = 'class' AND COALESCE(b.public, 1) = 1
        GROUP BY b.id");
    $st->execute([$week, $grade]);
    $rows = $st->fetchAll();

    /* колко ученици има в класа – за дела на участвалите */
    $size = [];
    $q = $pdo->prepare("SELECT b.id, COUNT(*) AS n FROM redemptions r JOIN codes c ON c.code = r.code
        JOIN batches b ON b.id = c.batch_id WHERE c.revoked = 0 AND c.expires_at >= ? AND b.type = 'class' GROUP BY b.id");
    $q->execute([today()]);
    foreach ($q as $x) $size[(int)$x['id']] = (int)$x['n'];

    $out = [];
    foreach ($rows as $r) {
        $played = (int)$r['played'];
        if ($played < MIN_PLAYED) continue;
        $n = max($played, $size[(int)$r['bid']] ?? $played);
        $out[] = ['bid' => (int)$r['bid'], 'class' => $r['class_name'] ?: 'Клас', 'school' => $r['sname'] ?: '',
                  'town' => $r['town'] ?? '', 'played' => $played, 'size' => $n,
                  'avg' => round((int)$r['total'] / $played, 1), 'top' => (int)$r['top'],
                  'share' => (int)round($played / $n * 100)];
    }
    usort($out, fn($a, $b) => $b['avg'] <=> $a['avg'] ?: $b['played'] <=> $a['played']);
    foreach ($out as $i => &$o) $o['place'] = $i + 1;
    unset($o);

    /* моят клас – дори ако е под чертата */
    $myBid = 0;
    if ($t['c'] !== '') {
        $q = $pdo->prepare("SELECT b.id FROM codes c JOIN batches b ON b.id = c.batch_id WHERE c.code = ?");
        $q->execute([$t['c']]);
        $myBid = (int)($q->fetchColumn() ?: 0);
    } elseif ($acc['account']) {
        $q = $pdo->prepare("SELECT b.id FROM batches b JOIN codes c ON c.batch_id = b.id
            WHERE c.account_id = ? AND c.type = 'class' ORDER BY c.expires_at DESC LIMIT 1");
        $q->execute([(int)$acc['account']['id']]);
        $myBid = (int)($q->fetchColumn() ?: 0);
    }
    $mine = null;
    foreach ($out as $o) if ($o['bid'] === $myBid) { $mine = $o; break; }
    foreach ($out as &$o) { $o['mine'] = $o['bid'] === $myBid; unset($o['bid']); }
    unset($o);

    json_out(['ok' => true, 'week' => $week, 'grade' => $grade, 'scope' => 'classes',
              'min' => MIN_PLAYED, 'list' => array_slice($out, 0, 50), 'mine' => $mine]);
}

$st = db()->prepare("SELECT cs.best, cs.at, r.id, r.device, r.code, r.nickname, b.class_name, s.name AS sname, s.town
    FROM challenge_scores cs JOIN redemptions r ON r.id = cs.rid JOIN codes c ON c.code = r.code JOIN batches b ON b.id = c.batch_id LEFT JOIN schools s ON s.id = b.school_id
    WHERE cs.week = ? AND cs.grade = ? AND r.hidden = 0 AND (b.type <> 'class' OR COALESCE(b.public, 1) = 1) AND c.revoked = 0 ORDER BY cs.best DESC, cs.at ASC");
$st->execute([$week, $grade]);
$list = []; $mine = null;
foreach ($st->fetchAll() as $i => $r) {
    $isMe = $r['code'] === $t['c'] && hash_equals($r['device'], $t['d']);
    if ($isMe) $mine = ['place' => $i + 1, 'best' => (int)$r['best']];
    if ($i < 50 || $isMe) $list[] = ['place' => $i + 1, 'name' => $r['nickname'] ?: 'Играч', 'class' => $r['class_name'] ?: '', 'school' => $r['sname'] ?: '', 'town' => $r['town'] ?? '', 'best' => (int)$r['best'], 'mine' => $isMe];
}
json_out(['ok' => true, 'week' => $week, 'grade' => $grade, 'list' => $list, 'mine' => $mine]);
