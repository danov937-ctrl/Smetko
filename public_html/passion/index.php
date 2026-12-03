<?php
/* Заключен канал за двама: скрита страница, вход с парола и криптиране от край до край.

   Съобщенията се заключват и отключват в браузъра с тайна фраза, която НИКОГА не се праща
   към сървъра. В базата стои само неразбираем текст. Сървърът пази кой на кого е писал,
   кога, дали е доставено и дали е прочетено – това е неизбежно, за да работят отметките.

   Триене: съобщение се трие само след като е прочетено, CHAT_KEEP секунди по-късно.
   Непрочетените стоят, докато не бъдат прочетени. */
declare(strict_types=1);
require __DIR__ . '/../api/lib.php';

const CHAT_CT_MAX = 8000;        // знака шифрован текст (≈2000 знака обикновен)
const CHAT_PLAIN_MAX = 1500;     // колкото позволяваме в полето за писане
const CHAT_IMG_MAX = 4200000;    // знака шифрована снимка (≈3 MB)
const CHAT_MIME = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
const CHAT_ONLINE = 25;          // секунди без заявка → „не е на линия“
const CHAT_TYPING = 7;           // секунди живот на „пише…“
const CHAT_IDLE_LOGOUT = 900;    // 15 минути без пипане → изход
const CHAT_TOKEN = 'SMETKO-ZAKLYUCHEN-KANAL-v1';
const CHAT_SCHEMA = '4';

/* Колко се пази съобщението СЛЕД като е прочетено. */
const CHAT_KEEP_OPTS = [
    0 => 'веднага след прочитане',
    60 => '1 минута след прочитане',
    300 => '5 минути след прочитане',
    3600 => '1 час след прочитане',
    10800 => '3 часа след прочитане',
];
const CHAT_EMOJI = ['🦉', '🐱', '🐶', '🦊', '🐻', '🐼', '🐸', '🦄', '🌟', '🚀', '🎨', '⚽'];
const CHAT_REACT = ['👍', '❤️', '😂', '🔥', '🎉', '👀'];

session_name('smetko_passion');
session_set_cookie_params(['lifetime' => 0, 'path' => '/passion/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Strict']);
session_start();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');
/* img-src blob: – снимките се разшифроват в браузъра и се показват като blob, никога по мрежата в явен вид */
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; img-src blob:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$pdo = db();
if (setting('chat_schema') !== CHAT_SCHEMA) {
    $pdo->exec('DROP TABLE IF EXISTS chat_messages');
    $pdo->exec('DROP TABLE IF EXISTS chat_reactions');
    $pdo->exec("CREATE TABLE chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, who TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'text',
                ct TEXT NOT NULL, iv TEXT NOT NULL, fileid TEXT, fiv TEXT, mime TEXT, burn INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL, delivered_at TEXT, read_at TEXT)");
    $pdo->exec('CREATE TABLE chat_reactions (msg_id INTEGER NOT NULL, who TEXT NOT NULL, emoji TEXT NOT NULL, PRIMARY KEY(msg_id, who, emoji))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS chat_presence (role TEXT PRIMARY KEY, last_seen TEXT, typing_until INTEGER DEFAULT 0)');
    set_setting('chat_schema', CHAT_SCHEMA);
}
/* Добавено по-късно – с ALTER, за да не се трият съобщенията при обновяване. */
if (!in_array('reply_to', array_column($pdo->query('PRAGMA table_info(chat_messages)')->fetchAll(), 'name'), true)) {
    $pdo->exec('ALTER TABLE chat_messages ADD COLUMN reply_to INTEGER');
}

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

function reply(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
/* Една обща парола за двамата. Докато не е зададена, се влиза с админската парола на сайта,
   за да има откъде да се зададе. Сесията умира, щом паролата се смени. */
/* Една обща парола за двамата и нищо друго. Пази се само отпечатъкът ѝ, в базата на
   сървъра – никога в кода, защото хранилището е публично. */
function chat_pass(): string { return (string)setting('chat_pass_hash', ''); }
function chat_login_ok(string $pw): bool {
    $p = chat_pass();
    return $p !== '' && password_verify($pw, $p);
}
/* Подписът пада при смяна на паролата – тогава всички сесии излизат. */
function chat_sig(): string { return hash('sha256', chat_pass()); }
function chat_authed(): bool {
    return chat_pass() !== '' && hash_equals((string)($_SESSION['sig'] ?? ''), chat_sig());
}
/* След паролата всеки казва кой от двамата е – иначе съобщенията не могат да се подредят. */
function chat_role(): ?string {
    if (!chat_authed()) return null;
    $r = (string)($_SESSION['role'] ?? '');
    return ($r === 'admin' || $r === 'guest') ? $r : null;
}
function chat_other(string $role): string { return $role === 'admin' ? 'guest' : 'admin'; }
function chat_keep(): int {
    $k = (int)setting('chat_keep', '3600');
    return array_key_exists($k, CHAT_KEEP_OPTS) ? $k : 3600;
}
function chat_profile(string $role): array {
    $name = trim((string)setting('chat_name_' . $role, ''));
    $emoji = (string)setting('chat_emoji_' . $role, '');
    return [
        'name' => $name !== '' ? $name : ($role === 'admin' ? 'Агент 1' : 'Агент 2'),
        'emoji' => in_array($emoji, CHAT_EMOJI, true) ? $emoji : ($role === 'admin' ? '🦉' : '🦊'),
    ];
}
function chat_lock(): ?array {
    $raw = (string)setting('chat_lock', '');
    if ($raw === '') return null;
    $j = json_decode($raw, true);
    return is_array($j) && isset($j['salt'], $j['iv'], $j['ct']) ? $j : null;
}
function b64ok(string $s, int $max): bool {
    return $s !== '' && strlen($s) <= $max && (bool)preg_match('~^[A-Za-z0-9+/]+={0,2}$~', $s);
}
/* Снимките не стоят в базата, а в папка извън сайта – там, където е и базата. */
function chat_dir(): string {
    $d = __DIR__ . '/../api/data/passion';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    if (!file_exists($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
    return $d;
}
/* Трие съобщения заедно с файловете и реакциите им. */
function chat_drop(PDO $pdo, string $where = '1', array $args = []): void {
    $st = $pdo->prepare('SELECT fileid FROM chat_messages WHERE fileid IS NOT NULL AND (' . $where . ')');
    $st->execute($args);
    foreach ($st as $r) {
        $f = chat_dir() . '/' . preg_replace('~[^a-f0-9]~', '', (string)$r['fileid']) . '.bin';
        if (is_file($f)) @unlink($f);
    }
    $pdo->prepare('DELETE FROM chat_reactions WHERE msg_id IN (SELECT id FROM chat_messages WHERE ' . $where . ')')->execute($args);
    $pdo->prepare('DELETE FROM chat_messages WHERE ' . $where)->execute($args);
}
/* Трием прочетените (веднага, ако са „изгори след прочитане“). Непрочетените остават. */
function chat_purge(PDO $pdo): void {
    chat_drop($pdo, 'read_at IS NOT NULL AND (burn = 1 OR read_at <= ?)', [gmdate('Y-m-d H:i:s', time() - chat_keep())]);
    $pdo->exec('DELETE FROM chat_reactions WHERE msg_id NOT IN (SELECT id FROM chat_messages)');
    if (random_int(1, 30) === 1) { // от време на време: файлове без съобщение
        $live = array_column($pdo->query('SELECT fileid FROM chat_messages WHERE fileid IS NOT NULL')->fetchAll(), 'fileid');
        foreach (glob(chat_dir() . '/*.bin') ?: [] as $f) {
            if (!in_array(basename($f, '.bin'), $live, true)) @unlink($f);
        }
    }
}
function chat_touch(PDO $pdo, string $role): void {
    $pdo->prepare('INSERT INTO chat_presence(role, last_seen, typing_until) VALUES(?, ?, 0)
                   ON CONFLICT(role) DO UPDATE SET last_seen = excluded.last_seen')
        ->execute([$role, gmdate('Y-m-d H:i:s')]);
}

chat_purge($pdo);
$role = chat_role();

/* ---------------------------------------------------------------- действия */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    /* Ако PHP е отрязал заявката заради размер, $_POST е празен – иначе излиза подвеждащо „сесията изтече“. */
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        reply(['ok' => false, 'msg' => 'Снимката е твърде голяма за сървъра. Опитайте по-малка.'], 413);
    }
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        reply(['ok' => false, 'msg' => 'Сесията изтече. Презаредете страницата.'], 403);
    }
    $action = (string)($_POST['action'] ?? '');

    /* Първо отваряне: няма парола, значи този, който е отворил, я задава. Работи само веднъж. */
    if ($action === 'firstpass') {
        if (chat_pass() !== '') reply(['ok' => false, 'msg' => 'Парола вече е зададена.'], 409);
        if (too_many('chat_first', 5, 900)) reply(['ok' => false, 'msg' => 'Твърде много опити. Изчакайте 15 минути.'], 429);
        note_attempt('chat_first');
        $p = (string)($_POST['password'] ?? '');
        if (mb_strlen($p) < 8) reply(['ok' => false, 'msg' => 'Паролата трябва да е поне 8 знака.'], 400);
        if ($p !== (string)($_POST['password2'] ?? '')) reply(['ok' => false, 'msg' => 'Двете полета не съвпадат.'], 400);
        set_setting('chat_pass_hash', password_hash($p, PASSWORD_DEFAULT));
        set_setting('chat_guest_hash', '');
        session_regenerate_id(true);
        $_SESSION['sig'] = chat_sig();
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        reply(['ok' => true]);
    }

    if ($action === 'login') {
        if (too_many('chat_login', 8, 900)) reply(['ok' => false, 'msg' => 'Твърде много опити. Изчакайте 15 минути.'], 429);
        if (!chat_login_ok((string)($_POST['password'] ?? ''))) {
            note_attempt('chat_login');
            reply(['ok' => false, 'msg' => 'Грешна парола.'], 401);
        }
        session_regenerate_id(true);
        $_SESSION['sig'] = chat_sig();
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        $who = (string)($_POST['who'] ?? '');
        if ($who === 'admin' || $who === 'guest') $_SESSION['role'] = $who;   // запомнен избор от този браузър
        reply(['ok' => true]);
    }

    if (!chat_authed()) reply(['ok' => false, 'msg' => 'Влезте първо.'], 401);

    if ($action === 'setrole') {
        $who = (string)($_POST['who'] ?? '');
        if ($who !== 'admin' && $who !== 'guest') reply(['ok' => false, 'msg' => 'Изберете кой сте.'], 400);
        $_SESSION['role'] = $who;
        reply(['ok' => true]);
    }

    if ($role === null) reply(['ok' => false, 'msg' => 'Изберете кой сте.'], 409);
    $other = chat_other($role);

    if ($action === 'send') {
        if (too_many('chat_send', 90, 60)) reply(['ok' => false, 'msg' => 'Твърде бързо. Изчакайте малко.'], 429);
        $ct = (string)($_POST['ct'] ?? ''); $iv = (string)($_POST['iv'] ?? '');
        if (!b64ok($ct, CHAT_CT_MAX) || !b64ok($iv, 32)) reply(['ok' => false, 'msg' => 'Съобщението не можа да се заключи.'], 400);
        $burn = !empty($_POST['burn']) ? 1 : 0;
        $kind = ($_POST['kind'] ?? '') === 'img' ? 'img' : 'text';
        $fileid = $fiv = $mime = null;

        $reply = (int)($_POST['reply_to'] ?? 0);
        if ($reply > 0) {
            $st = $pdo->prepare('SELECT 1 FROM chat_messages WHERE id = ?');
            $st->execute([$reply]);
            if (!$st->fetchColumn()) $reply = 0;   // цитираното вече е изтрито
        }

        if ($kind === 'img') {
            $data = (string)($_POST['data'] ?? '');
            $fiv = (string)($_POST['fiv'] ?? '');
            $mime = (string)($_POST['mime'] ?? '');
            if (!b64ok($data, CHAT_IMG_MAX) || !b64ok($fiv, 32) || !in_array($mime, CHAT_MIME, true)) {
                reply(['ok' => false, 'msg' => 'Снимката не можа да се заключи.'], 400);
            }
            $fileid = bin2hex(random_bytes(16));
            if (@file_put_contents(chat_dir() . '/' . $fileid . '.bin', $data, LOCK_EX) === false) {
                reply(['ok' => false, 'msg' => 'Снимката не можа да се запише на сървъра.'], 500);
            }
        }
        note_attempt('chat_send');
        $pdo->prepare('INSERT INTO chat_messages(who, kind, ct, iv, fileid, fiv, mime, burn, reply_to, created_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$role, $kind, $ct, $iv, $fileid, $fiv, $mime, $burn, $reply ?: null, gmdate('Y-m-d H:i:s')]);
        chat_touch($pdo, $role);
        reply(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }

    if ($action === 'read') {
        /* Прочетено: само за чуждите съобщения и само докато екранът е отворен. */
        $upto = (int)($_POST['upto'] ?? 0);
        if ($upto > 0) {
            $pdo->prepare('UPDATE chat_messages SET read_at = ?, delivered_at = COALESCE(delivered_at, ?)
                           WHERE who = ? AND id <= ? AND read_at IS NULL')
                ->execute([gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $other, $upto]);
        }
        chat_touch($pdo, $role);
        reply(['ok' => true]);
    }

    if ($action === 'typing') {
        $pdo->prepare('INSERT INTO chat_presence(role, last_seen, typing_until) VALUES(?, ?, ?)
                       ON CONFLICT(role) DO UPDATE SET last_seen = excluded.last_seen, typing_until = excluded.typing_until')
            ->execute([$role, gmdate('Y-m-d H:i:s'), time() + CHAT_TYPING]);
        reply(['ok' => true]);
    }

    if ($action === 'react') {
        $id = (int)($_POST['id'] ?? 0); $e = (string)($_POST['emoji'] ?? '');
        if (!in_array($e, CHAT_REACT, true)) reply(['ok' => false, 'msg' => 'Непозната реакция.'], 400);
        $st = $pdo->prepare('SELECT 1 FROM chat_reactions WHERE msg_id = ? AND who = ? AND emoji = ?');
        $st->execute([$id, $role, $e]);
        if ($st->fetchColumn()) {
            $pdo->prepare('DELETE FROM chat_reactions WHERE msg_id = ? AND who = ? AND emoji = ?')->execute([$id, $role, $e]);
        } else {
            $pdo->prepare('INSERT OR IGNORE INTO chat_reactions(msg_id, who, emoji)
                           SELECT ?, ?, ? WHERE EXISTS(SELECT 1 FROM chat_messages WHERE id = ?)')
                ->execute([$id, $role, $e, $id]);
        }
        reply(['ok' => true]);
    }

    if ($action === 'del') {
        chat_drop($pdo, 'id = ? AND who = ?', [(int)($_POST['id'] ?? 0), $role]);
        reply(['ok' => true]);
    }

    /* Паникбутонът е и за двамата: изтрива всичко веднага. */
    if ($action === 'panic') {
        chat_drop($pdo);
        reply(['ok' => true, 'msg' => 'Каналът е изчистен.']);
    }

    if ($action === 'profile') {
        $name = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($_POST['name'] ?? '')));
        $emoji = (string)($_POST['emoji'] ?? '');
        if ($name === '' || mb_strlen($name) > 30) reply(['ok' => false, 'msg' => 'Името трябва да е между 1 и 30 знака.'], 400);
        if (!in_array($emoji, CHAT_EMOJI, true)) reply(['ok' => false, 'msg' => 'Изберете картинка от списъка.'], 400);
        set_setting('chat_name_' . $role, $name);
        set_setting('chat_emoji_' . $role, $emoji);
        reply(['ok' => true, 'msg' => 'Профилът е записан.']);
    }

    /* Паролата е обща, значи и двамата са равни – всеки може да променя настройките на канала. */
    if ($action === 'setpass') {
        $p = (string)($_POST['password'] ?? '');
        if (mb_strlen($p) < 8) reply(['ok' => false, 'msg' => 'Паролата трябва да е поне 8 знака.'], 400);
        set_setting('chat_pass_hash', password_hash($p, PASSWORD_DEFAULT));
        set_setting('chat_guest_hash', '');     // старата отделна парола отпада
        $_SESSION['sig'] = chat_sig();          // моята сесия остава, другите падат
        reply(['ok' => true, 'msg' => 'Общата парола е записана. Кажете я лично.']);
    }

    if ($action === 'setlock') {
        $salt = (string)($_POST['salt'] ?? ''); $iv = (string)($_POST['iv'] ?? ''); $ct = (string)($_POST['ct'] ?? '');
        if (!b64ok($salt, 64) || !b64ok($iv, 32) || !b64ok($ct, 512)) reply(['ok' => false, 'msg' => 'Ключът не можа да се запише.'], 400);
        set_setting('chat_lock', json_encode(['salt' => $salt, 'iv' => $iv, 'ct' => $ct]));
        /* Старите съобщения са заключени със стария ключ – никой не може да ги чете. */
        chat_drop($pdo);
        reply(['ok' => true, 'msg' => 'Тайната фраза е зададена. Кажете я на другия лично, не тук.']);
    }
    if ($action === 'keep') {
        $k = (int)($_POST['keep'] ?? -1);
        if (!array_key_exists($k, CHAT_KEEP_OPTS)) reply(['ok' => false, 'msg' => 'Непознат избор.'], 400);
        set_setting('chat_keep', (string)$k);
        reply(['ok' => true, 'msg' => 'Записано: ' . CHAT_KEEP_OPTS[$k] . '.']);
    }
    reply(['ok' => false, 'msg' => 'Непознато действие.'], 400);
}

if (isset($_GET['logout'])) {
    if ($role !== null) $pdo->prepare('UPDATE chat_presence SET typing_until = 0 WHERE role = ?')->execute([$role]);
    $_SESSION = [];
    session_destroy();
    header('Location: ./');
    exit;
}

/* Шифрованата снимка – само на влязъл човек и само ако има съобщение за нея. */
if (isset($_GET['file'])) {
    if ($role === null) { http_response_code(401); exit; }
    $id = (string)preg_replace('~[^a-f0-9]~', '', (string)$_GET['file']);
    $st = $pdo->prepare('SELECT 1 FROM chat_messages WHERE fileid = ?');
    $st->execute([$id]);
    $f = chat_dir() . '/' . $id . '.bin';
    if (strlen($id) !== 32 || !$st->fetchColumn() || !is_file($f)) { http_response_code(404); exit; }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

/* ---------------------------------------------------------------- потокът */
if (isset($_GET['feed'])) {
    if ($role === null) reply(['ok' => false, 'msg' => 'Влезте първо.'], 401);
    $other = chat_other($role);
    chat_touch($pdo, $role);
    /* Щом съм ги изтеглил, чуждите съобщения са доставени. */
    $pdo->prepare('UPDATE chat_messages SET delivered_at = ? WHERE who = ? AND delivered_at IS NULL')
        ->execute([gmdate('Y-m-d H:i:s'), $other]);

    $rows = array_reverse($pdo->query('SELECT id, who, kind, ct, iv, fileid, fiv, mime, burn, reply_to, created_at, delivered_at, read_at
                                       FROM chat_messages ORDER BY id DESC LIMIT 400')->fetchAll());
    $react = [];
    foreach ($pdo->query('SELECT msg_id, who, emoji FROM chat_reactions') as $r) {
        $react[(int)$r['msg_id']][$r['emoji']][] = $r['who'];
    }
    $st = $pdo->prepare('SELECT last_seen, typing_until FROM chat_presence WHERE role = ?');
    $st->execute([$other]);
    $p = $st->fetch() ?: ['last_seen' => null, 'typing_until' => 0];
    $seen = $p['last_seen'] ? strtotime($p['last_seen'] . ' UTC') : 0;

    reply([
        'ok' => true, 'role' => $role, 'profiles' => ['admin' => chat_profile('admin'), 'guest' => chat_profile('guest')],
        'keep' => chat_keep(), 'now' => time(),
        'other' => ['online' => $seen > 0 && time() - $seen <= CHAT_ONLINE, 'last' => $p['last_seen'],
                    'typing' => (int)$p['typing_until'] > time()],
        'msgs' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'who' => $r['who'], 'kind' => $r['kind'], 'ct' => $r['ct'], 'iv' => $r['iv'],
            'file' => $r['fileid'], 'fiv' => $r['fiv'], 'mime' => $r['mime'], 'burn' => (int)$r['burn'],
            'reply' => $r['reply_to'] !== null ? (int)$r['reply_to'] : null,
            'at' => $r['created_at'], 'deliv' => $r['delivered_at'], 'read' => $r['read_at'],
            'react' => $react[(int)$r['id']] ?? new stdClass(),
        ], $rows),
    ]);
}

header('Content-Type: text/html; charset=utf-8');
$lock = chat_lock();
$me = $role !== null ? chat_profile($role) : null;
$authed = chat_authed();
$ownPass = setting('chat_pass_hash', '') !== '';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="bg">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Канал</title>
<style>
  :root {
    --ink: #0C121D; --panel: #141D2D; --panel2: #1B2639; --line: #27344C;
    --text: #E7EDF8; --muted: #8DA0C0; --amber: #F2A63E; --mine: #1E3C70; --danger: #E2503F; --ok: #3FBF7F;
    color-scheme: dark;
  }
  * { box-sizing: border-box; }
  html, body { height: 100%; }
  body { margin: 0; background: var(--ink); color: var(--text); display: flex; flex-direction: column;
         font: 16px/1.5 system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }

  header { display: flex; align-items: center; gap: 10px; padding: 10px 14px; background: var(--panel);
           border-bottom: 1px solid var(--line); flex-wrap: wrap; }
  .who { font-weight: 800; letter-spacing: .04em; }
  .dot { width: 9px; height: 9px; border-radius: 50%; background: #49597A; display: inline-block; }
  .dot.on { background: var(--ok); box-shadow: 0 0 0 3px rgba(63,191,127,.18); }
  .state { color: var(--muted); font-size: .85rem; flex: 1; min-width: 120px; }
  .state b { color: var(--text); font-weight: 600; }
  header .acts { display: flex; gap: 6px; align-items: center; }
  .chip { font-size: .75rem; padding: 3px 9px; border-radius: 999px; border: 1px solid var(--line);
          color: var(--muted); background: var(--panel2); }
  .chip.lk { color: var(--amber); border-color: rgba(242,166,62,.4); }

  button, .lnk { font: inherit; font-weight: 700; cursor: pointer; border-radius: 10px; border: 1px solid transparent; }
  button { padding: 9px 14px; background: var(--amber); color: #20160A; }
  button.ghost { background: transparent; color: var(--text); border-color: var(--line); }
  button.sm { padding: 5px 10px; font-size: .82rem; }
  button.danger { background: var(--danger); color: #fff; }
  .lnk { background: none; border: 0; color: var(--muted); text-decoration: underline; padding: 4px; }

  details.pane { background: var(--panel); border-bottom: 1px solid var(--line); }
  details.pane > summary { padding: 9px 14px; cursor: pointer; color: var(--muted); font-size: .88rem; }
  details.pane .inner { padding: 4px 14px 14px; display: grid; gap: 10px; max-width: 460px; }
  label { display: grid; gap: 4px; font-size: .85rem; color: var(--muted); }
  input, textarea, select { font: inherit; color: var(--text); background: var(--panel2);
    border: 1px solid var(--line); border-radius: 10px; padding: 10px; width: 100%; }
  textarea { resize: none; }
  .row { display: flex; gap: 8px; flex-wrap: wrap; }

  main#log { flex: 1; overflow-y: auto; padding: 16px 14px 8px; display: flex; flex-direction: column; gap: 4px; }
  .msg { max-width: 76%; align-self: flex-start; }
  .msg.me { align-self: flex-end; }
  .bub { background: var(--panel); border: 1px solid var(--line); border-radius: 4px 16px 16px 16px;
         padding: 9px 13px; white-space: pre-wrap; overflow-wrap: anywhere; }
  .msg.me .bub { background: var(--mine); border-color: #2A4D86; border-radius: 16px 4px 16px 16px; }
  .bub.bad { color: var(--danger); font-style: italic; }
  .meta { display: flex; gap: 6px; align-items: center; font-size: .72rem; color: var(--muted);
          margin: 3px 4px 10px; flex-wrap: wrap; }
  .msg.me .meta { justify-content: flex-end; }
  .tick { font-weight: 700; }
  .tick.read { color: var(--ok); }
  .rs { display: flex; gap: 4px; flex-wrap: wrap; }
  .rs button { background: var(--panel2); border: 1px solid var(--line); color: var(--text);
               padding: 1px 7px; font-size: .78rem; border-radius: 999px; font-weight: 600; }
  .rs button.on { border-color: var(--amber); }
  .rs button.add { color: var(--muted); }
  .empty { margin: auto; color: var(--muted); text-align: center; }

  form#send { display: flex; gap: 8px; padding: 10px 14px; background: var(--panel); border-top: 1px solid var(--line); align-items: flex-end; }
  form#send textarea { flex: 1; }
  .tools { display: flex; gap: 4px; }
  .tool { background: var(--panel2); color: var(--text); border: 1px solid var(--line); padding: 8px 10px; font-size: 1.1rem; line-height: 1; }
  .tool.on { border-color: var(--amber); background: rgba(242,166,62,.16); }

  #picker { display: grid; grid-template-columns: repeat(auto-fill, minmax(42px, 1fr)); gap: 2px;
            max-height: 190px; overflow-y: auto; padding: 8px 14px; background: var(--panel2);
            border-top: 1px solid var(--line); }
  #picker[hidden] { display: none; }
  #picker button { background: none; border: 0; font-size: 1.4rem; padding: 6px 0; border-radius: 8px; }
  #picker button:hover { background: var(--panel); }

  #replybar { display: flex; gap: 10px; align-items: center; padding: 8px 14px; background: var(--panel2);
              border-top: 1px solid var(--line); border-left: 3px solid var(--amber); font-size: .84rem; color: var(--muted); }
  #replybar[hidden] { display: none; }
  #replytext { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  #replybar button { background: none; border: 0; color: var(--muted); padding: 2px 6px; font-size: 1rem; }

  .quote { border-left: 3px solid var(--amber); padding: 2px 0 2px 8px; margin-bottom: 6px;
           font-size: .82rem; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; cursor: pointer; }
  .msg.me .quote { color: #BBD0F0; }
  .pickme { width: 100%; font-size: 1.05rem; padding: 14px; }

  .ph { display: block; max-width: min(280px, 100%); border-radius: 12px; cursor: zoom-in; background: var(--panel2); }
  .ph.bad { padding: 14px; font-size: .85rem; }
  .cap { margin-top: 6px; white-space: pre-wrap; overflow-wrap: anywhere; }
  .bub.img { padding: 6px; }
  .burn { color: var(--amber); }

  #drop { position: fixed; inset: 0; z-index: 8; display: none; place-items: center;
          background: rgba(12,18,29,.88); color: var(--amber); font-weight: 800; font-size: 1.2rem;
          border: 3px dashed var(--amber); }
  #drop.on { display: grid; }

  .vwrap { display: grid; gap: 12px; justify-items: center; max-width: 100%; }
  #vimg { max-width: min(92vw, 1100px); max-height: 80vh; border-radius: 12px; }
  .vbar { display: flex; gap: 10px; align-items: center; }
  .vbar a { color: var(--amber); font-weight: 700; }
  .note { margin: 0; padding: 7px 14px 10px; font-size: .74rem; color: var(--muted); background: var(--panel);
          display: flex; gap: 10px; justify-content: space-between; flex-wrap: wrap; }
  #status { min-height: 1.2em; margin: 0; padding: 0 14px 6px; font-size: .82rem; color: var(--amber); background: var(--panel); }

  .cover { position: fixed; inset: 0; background: var(--ink); display: grid; place-items: center; padding: 20px; z-index: 9; }
  /* иначе display:grid побеждава атрибута hidden и екранът остава върху всичко */
  .cover[hidden], form[hidden] { display: none; }
  .card { width: 100%; max-width: 380px; background: var(--panel); border: 1px solid var(--line);
          border-radius: 18px; padding: 24px; display: grid; gap: 12px; }
  .card h1 { margin: 0; font-size: 1.25rem; letter-spacing: .01em; }
  .card p { margin: 0; color: var(--muted); font-size: .85rem; }
  .err { color: var(--danger); font-size: .85rem; min-height: 1.1em; margin: 0; }
  .emojis { display: flex; flex-wrap: wrap; gap: 6px; }
  .em input { position: absolute; opacity: 0; width: 1px; height: 1px; }
  .em span { display: inline-block; font-size: 1.45rem; padding: 3px 7px; border-radius: 10px;
             border: 2px solid transparent; cursor: pointer; }
  .em input:checked + span { border-color: var(--amber); background: var(--panel2); }
  .em input:focus-visible + span { outline: 2px solid var(--amber); }
  @media (max-width: 520px) {
    .msg { max-width: 90%; }
    /* на тесен екран полето е на свой ред, инак остава тясно между бутоните */
    form#send { flex-wrap: wrap; }
    form#send textarea { order: -1; flex: 1 1 100%; }
    form#send .tools { flex: 1; }
  }
</style>
</head>
<body>
<?php if (!$ownPass): ?>
  <div class="cover">
    <form class="card" id="first">
      <h1>Задайте паролата</h1>
      <p>Каналът е нов и още няма парола. Изберете една обща парола за двама ви и я кажете лично на другия.</p>
      <input type="password" name="password" placeholder="Парола (мин. 8 знака)" minlength="8" required autocomplete="new-password" autofocus>
      <input type="password" name="password2" placeholder="Повторете паролата" minlength="8" required autocomplete="new-password">
      <button>Запази и влез</button>
      <p class="err" id="err"></p>
    </form>
  </div>
<?php elseif (!$authed): ?>
  <div class="cover">
    <form class="card" id="login">
      <h1>Заключен канал</h1>
      <p>Въведете общата парола.</p>
      <input type="password" name="password" placeholder="Парола" required autocomplete="current-password" autofocus>
      <button>Влез</button>
      <p class="err" id="err"></p>
    </form>
  </div>
<?php elseif ($role === null): $pa = chat_profile('admin'); $pb = chat_profile('guest'); ?>
  <div class="cover">
    <div class="card">
      <h1>Кой сте вие?</h1>
      <p>Паролата е обща, затова кажете кой от двамата сте. Браузърът ще го запомни.</p>
      <button type="button" class="pickme" data-who="admin"><?= $pa['emoji'] ?> <?= $h($pa['name']) ?></button>
      <button type="button" class="pickme ghost" data-who="guest"><?= $pb['emoji'] ?> <?= $h($pb['name']) ?></button>
      <button class="lnk" type="button" id="coverout2" style="justify-self:center">Изход</button>
    </div>
  </div>
<?php else: ?>
  <header>
    <span class="dot" id="dot"></span>
    <span class="who" id="othername">…</span>
    <span class="state" id="state"></span>
    <span class="acts">
      <span class="chip lk" id="lockchip">🔒</span>
      <button class="ghost sm" type="button" id="lockbtn" title="Забрави тайната фраза в този браузър">Заключи</button>
      <button class="danger sm" type="button" id="panic" title="Изтрива всички съобщения веднага – и за двамата">Изтрий</button>
      <a class="lnk" href="./?logout=1">Изход</a>
    </span>
  </header>

  <details class="pane">
    <summary>Моят профил · <?= $me['emoji'] ?> <?= $h($me['name']) ?></summary>
    <div class="inner">
      <form id="profform">
        <label>Как ме вижда другият
          <input name="name" maxlength="30" required value="<?= $h($me['name']) ?>">
        </label>
        <div class="emojis">
          <?php foreach (CHAT_EMOJI as $e): ?>
          <label class="em"><input type="radio" name="emoji" value="<?= $e ?>"<?= $e === $me['emoji'] ? ' checked' : '' ?>><span><?= $e ?></span></label>
          <?php endforeach; ?>
        </div>
        <button>Запиши профила</button>
      </form>
      <div class="row">
        <button class="lnk" type="button" id="notme">Аз съм другият човек</button>
      </div>
    </div>
  </details>

  <details class="pane">
    <summary>Управление на канала</summary>
    <div class="inner">
      <form id="passform">
        <label>Обща парола за двамата (мин. 8 знака)
          <input type="password" name="password" minlength="8" required autocomplete="new-password">
        </label>
        <button class="ghost">Запиши общата парола</button>
      </form>
      <form id="lockform">
        <label>Тайна фраза за криптиране (мин. 12 знака)
          <input type="password" name="pass" minlength="12" required autocomplete="new-password" placeholder="<?= $lock ? 'нова фраза – старите съобщения се трият' : 'напр. четири несвързани думи' ?>">
        </label>
        <label>Повтори
          <input type="password" name="pass2" minlength="12" required autocomplete="new-password">
        </label>
        <button><?= $lock ? 'Смени тайната фраза' : 'Заключи канала' ?></button>
      </form>
      <form id="keepform">
        <label>Прочетените съобщения се трият
          <select name="keep">
            <?php foreach (CHAT_KEEP_OPTS as $sec => $txt): ?>
            <option value="<?= $sec ?>"<?= $sec === chat_keep() ? ' selected' : '' ?>><?= $txt ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button class="ghost">Запиши</button>
      </form>
    </div>
  </details>

  <main id="log" aria-live="polite"></main>
  <div id="drop">Пуснете снимката тук</div>
  <p id="status" role="status"></p>
  <div id="picker" hidden></div>
  <div id="replybar" hidden>
    <span id="replytext"></span>
    <button type="button" id="replycancel" title="Откажи отговора">✕</button>
  </div>
  <form id="send">
    <div class="tools">
      <button type="button" class="tool" id="emojibtn" title="Емотиконки" aria-expanded="false">🙂</button>
      <button type="button" class="tool" id="filebtn" title="Снимка">📎</button>
      <button type="button" class="tool" id="burnbtn" title="Изгори веднага след прочитане" aria-pressed="false">🔥</button>
    </div>
    <textarea name="body" rows="2" maxlength="<?= CHAT_PLAIN_MAX ?>" placeholder="Съобщение…"></textarea>
    <button id="sendbtn">Изпрати</button>
    <input type="file" id="file" accept="image/*" hidden>
  </form>
  <p class="note">
    <span>🔒 Съобщенията и снимките се заключват в браузъра. Сървърът пази само неразбираем текст.</span>
    <span id="keepnote"></span>
  </p>

  <div class="cover" id="viewer" hidden>
    <div class="vwrap">
      <img id="vimg" alt="">
      <div class="vbar">
        <a id="vsave" download="snimka.jpg">Запази</a>
        <button type="button" class="ghost sm" id="vclose">Затвори</button>
      </div>
    </div>
  </div>

  <div class="cover" id="unlock" hidden>
    <div class="card">
      <h1 id="covertitle">Тайна фраза</h1>
      <p id="covertext">Въведете фразата, с която е заключен каналът. Тя не се праща към сървъра.</p>

      <form id="unlockform" hidden style="display:grid;gap:12px">
        <input type="password" name="pass" required autocomplete="off">
        <button>Отключи</button>
      </form>

      <form id="setupform" hidden style="display:grid;gap:12px">
        <input type="password" name="pass" minlength="12" required autocomplete="new-password" placeholder="Тайна фраза (мин. 12 знака)">
        <input type="password" name="pass2" minlength="12" required autocomplete="new-password" placeholder="Повтори фразата">
        <button>Заключи канала</button>
      </form>

      <p class="err" id="coveerr"></p>
      <button class="lnk" type="button" id="coverout" style="justify-self:center">Изход</button>
    </div>
  </div>
<?php endif; ?>

<script>
const CFG = <?= json_encode([
    'role' => $role, 'csrf' => (string)$_SESSION['csrf'], 'lock' => $lock,
    'token' => CHAT_TOKEN, 'keep' => chat_keep(), 'keepText' => CHAT_KEEP_OPTS[chat_keep()],
    'react' => CHAT_REACT, 'idle' => CHAT_IDLE_LOGOUT, 'max' => CHAT_PLAIN_MAX,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const $ = (s) => document.querySelector(s);
const te = new TextEncoder(), td = new TextDecoder();
/* Потвържденията стоят 8 секунди; само съобщенията за връзка се чистят при успешна заявка. */
let sayTimer = null;
function say(t, kind) {
  const s = $('#status'); if (!s) return;
  s.textContent = t || ''; s.dataset.kind = t ? (kind || 'msg') : '';
  if (sayTimer) clearTimeout(sayTimer);
  if (t && kind !== 'net') sayTimer = setTimeout(() => { if (s.dataset.kind === 'msg') say(''); }, 8000);
}

async function post(action, fields) {
  const fd = new FormData();
  fd.append('csrf', CFG.csrf); fd.append('action', action);
  for (const k in fields) fd.append(k, fields[k]);
  try {
    const r = await fetch('./index.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    return await r.json();
  } catch (e) { return { ok: false, msg: 'Няма връзка.' }; }
}

/* ---------- вход ---------- */
const WHO = 'passion.who';
const lg = $('#login');
if (lg) lg.addEventListener('submit', async (e) => {
  e.preventDefault();
  let who = '';
  try { who = localStorage.getItem(WHO) || ''; } catch (x) {}
  const r = await post('login', { password: lg.password.value, who });
  if (r.ok) location.reload(); else $('#err').textContent = r.msg;
});

/* Избор кой от двамата съм – паролата е обща, затова се пита веднъж на браузър. */
document.querySelectorAll('.pickme').forEach((b) => b.addEventListener('click', async () => {
  const who = b.getAttribute('data-who');
  const r = await post('setrole', { who });
  if (!r.ok) { $('#status').textContent = r.msg; return; }
  try { localStorage.setItem(WHO, who); } catch (x) {}
  location.reload();
}));
const ff = $('#first');
if (ff) ff.addEventListener('submit', async (e) => {
  e.preventDefault();
  if (ff.password.value !== ff.password2.value) { $('#err').textContent = 'Двете полета не съвпадат.'; return; }
  const r = await post('firstpass', { password: ff.password.value, password2: ff.password2.value });
  if (r.ok) location.reload(); else $('#err').textContent = r.msg;
});

const co2 = $('#coverout2');
if (co2) co2.addEventListener('click', () => { location.href = './?logout=1'; });

/* ---------- ключът ---------- */
const b64 = (b) => { let s = ''; const u = new Uint8Array(b); for (let i = 0; i < u.length; i++) s += String.fromCharCode(u[i]); return btoa(s); };
const unb64 = (s) => Uint8Array.from(atob(s), (c) => c.charCodeAt(0));

async function derive(pass, saltB64) {
  const base = await crypto.subtle.importKey('raw', te.encode(pass), 'PBKDF2', false, ['deriveKey']);
  return crypto.subtle.deriveKey({ name: 'PBKDF2', salt: unb64(saltB64), iterations: 250000, hash: 'SHA-256' },
    base, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}
async function seal(key, text) {
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, te.encode(text));
  return { iv: b64(iv), ct: b64(ct) };
}
async function open_(key, ivB64, ctB64) {
  const pt = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(ivB64) }, key, unb64(ctB64));
  return td.decode(pt);
}

let KEY = null;
const KEEP = 'passion.pass';

async function tryUnlock(pass) {
  if (!CFG.lock) return false;
  try {
    const k = await derive(pass, CFG.lock.salt);
    if (await open_(k, CFG.lock.iv, CFG.lock.ct) !== CFG.token) return false;
    KEY = k; return true;
  } catch (e) { return false; }
}

/* Задава нов ключ: прави сол, проверъчния блок и заключва канала. */
async function applyLock(p, p2) {
  if (p !== p2) return 'Двете фрази не съвпадат.';
  if (p.length < 12) return 'Фразата трябва да е поне 12 знака.';
  if (CFG.lock && !confirm('Новата фраза изтрива всички досегашни съобщения. Да продължа?')) return '';
  const saltB64 = b64(crypto.getRandomValues(new Uint8Array(16)));
  const key = await derive(p, saltB64);
  const { iv, ct } = await seal(key, CFG.token);
  const r = await post('setlock', { salt: saltB64, iv, ct });
  if (!r.ok) return r.msg;
  KEY = key; CFG.lock = { salt: saltB64, iv, ct };
  try { sessionStorage.setItem(KEEP, p); } catch (x) {}
  plain.clear(); lastSig = '';
  $('#unlock').hidden = true;
  say(r.msg); start();
  return '';
}

async function bootKey() {
  if (!CFG.role) return;
  const cover = $('#unlock');
  if (!CFG.lock) {
    $('#covertitle').textContent = 'Заключи канала';
    $('#covertext').textContent = 'Още няма тайна фраза. Ако другият вече е задал такава, презаредете страницата. Ако не – изберете я сега и му я кажете лично, не тук.';
    $('#setupform').hidden = false;
    $('#setupform').querySelector('input').focus();
    cover.hidden = false;
    return;
  }
  const saved = sessionStorage.getItem(KEEP);
  if (saved && await tryUnlock(saved)) { cover.hidden = true; start(); return; }
  sessionStorage.removeItem(KEEP);
  $('#unlockform').hidden = false;
  $('#unlockform').querySelector('input').focus();
  cover.hidden = false;
}

if (CFG.role) {
  $('#unlockform').addEventListener('submit', async (e) => {
    e.preventDefault();
    const inp = e.target.querySelector('input');
    $('#coveerr').textContent = 'Проверяваме…';
    if (await tryUnlock(inp.value)) {
      try { sessionStorage.setItem(KEEP, inp.value); } catch (x) {}
      inp.value = ''; $('#coveerr').textContent = ''; $('#unlock').hidden = true; start();
    } else $('#coveerr').textContent = 'Тази фраза не отключва канала.';
  });
  $('#setupform').addEventListener('submit', async (e) => {
    e.preventDefault();
    $('#coveerr').textContent = 'Правим ключа…';
    const err = await applyLock(e.target.pass.value, e.target.pass2.value);
    $('#coveerr').textContent = err;
    if (!err) e.target.reset();
  });
  $('#coverout').addEventListener('click', () => { location.href = './?logout=1'; });
  $('#lockbtn').addEventListener('click', () => {
    sessionStorage.removeItem(KEEP); KEY = null; location.reload();
  });
}

/* ---------- рисуване ---------- */
const plain = new Map();   // id → разчетен текст
let profiles = {}, lastSig = '', maxSeen = 0, unread = 0, booted = false;

const hhmm = (at) => new Date(at.replace(' ', 'T') + 'Z').toLocaleTimeString('bg-BG', { hour: '2-digit', minute: '2-digit' });

function ago(at) {
  if (!at) return 'не е влизал';
  const s = Math.max(0, (Date.now() - new Date(at.replace(' ', 'T') + 'Z')) / 1000);
  if (s < 60) return 'преди малко';
  if (s < 3600) return 'преди ' + Math.round(s / 60) + ' мин';
  if (s < 86400) return 'преди ' + Math.round(s / 3600) + ' ч';
  return 'преди ' + Math.round(s / 86400) + ' дни';
}

/* ---------- отговор на съобщение ---------- */
let replyTo = 0;
function snippet(m) {
  if (!m) return 'изтрито съобщение';
  const t = plain.get(m.id);
  if (m.kind === 'img') return '📷 снимка' + (t ? ' · ' + t : '');
  return t === undefined ? '🔒 нечетимо' : t;
}
function setReply(m) {
  replyTo = m ? m.id : 0;
  const bar = $('#replybar');
  if (!m) { bar.hidden = true; return; }
  const pr = profiles[m.who] || { name: '' };
  $('#replytext').textContent = 'Отговор на ' + pr.name + ': ' + snippet(m).slice(0, 90);
  bar.hidden = false;
  $('#send textarea').focus();
}

function reactRow(m, mine) {
  const wrap = document.createElement('div'); wrap.className = 'rs';
  const counts = m.react || {};
  for (const e of CFG.react) {
    const who = counts[e] || [];
    if (!who.length) continue;
    const b = document.createElement('button'); b.type = 'button';
    b.className = 'on'; b.textContent = e + (who.length > 1 ? ' ' + who.length : '');
    b.title = who.includes(CFG.role) ? 'Махни реакцията' : 'Реагирай';
    b.addEventListener('click', async () => { await post('react', { id: m.id, emoji: e }); lastSig = ''; tick(); });
    wrap.appendChild(b);
  }
  const add = document.createElement('button'); add.type = 'button'; add.className = 'add'; add.textContent = '+';
  add.title = 'Реакция';
  add.addEventListener('click', () => {
    const pick = document.createElement('div'); pick.className = 'rs';
    for (const e of CFG.react) {
      const b = document.createElement('button'); b.type = 'button'; b.textContent = e;
      b.addEventListener('click', async () => { await post('react', { id: m.id, emoji: e }); lastSig = ''; tick(); });
      pick.appendChild(b);
    }
    add.replaceWith(pick);
  });
  wrap.appendChild(add);
  return wrap;
}

function render(msgs) {
  const log = $('#log');
  const bottom = log.scrollHeight - log.scrollTop - log.clientHeight < 90;
  log.textContent = '';
  if (!msgs.length) {
    const p = document.createElement('p'); p.className = 'empty';
    p.textContent = 'Каналът е чист. Няма съобщения.';
    log.appendChild(p); return;
  }
  for (const m of msgs) {
    const mine = m.who === CFG.role;
    const pr = profiles[m.who] || { name: '', emoji: '' };
    const d = document.createElement('div'); d.className = 'msg' + (mine ? ' me' : ''); d.id = 'm' + m.id;
    const b = document.createElement('div'); b.className = 'bub';
    const txt = plain.get(m.id);

    if (m.reply) {
      const src = msgs.find((x) => x.id === m.reply);
      const q = document.createElement('div'); q.className = 'quote';
      const pq = src ? (profiles[src.who] || { name: '' }).name + ': ' : '';
      q.textContent = '↩ ' + pq + snippet(src).slice(0, 80);
      if (src) q.addEventListener('click', () => {
        const el = document.getElementById('m' + src.id);
        if (el) { el.scrollIntoView({ block: 'center' }); el.animate([{ opacity: .4 }, { opacity: 1 }], 500); }
      });
      b.appendChild(q);
    }

    if (m.kind === 'img') {
      b.classList.add('img');
      const img = document.createElement('img'); img.className = 'ph'; img.alt = 'снимка';
      img.addEventListener('click', () => { if (img.src) viewer(img.src); });
      b.appendChild(img);
      loadPhoto(m, img);
      if (txt) { const c = document.createElement('div'); c.className = 'cap'; c.textContent = txt; b.appendChild(c); }
    } else {
      /* в отделен възел, иначе textContent би изтрил цитата отгоре */
      const t = document.createElement('div');
      if (txt === undefined) { b.classList.add('bad'); t.textContent = '🔒 не може да се разчете с тази фраза'; }
      else t.textContent = txt;
      b.appendChild(t);
    }
    d.appendChild(b);

    const meta = document.createElement('div'); meta.className = 'meta';
    const who = document.createElement('span');
    who.textContent = (mine ? '' : pr.emoji + ' ' + pr.name + ' · ') + hhmm(m.at);
    meta.appendChild(who);
    if (m.burn) {
      const f = document.createElement('span'); f.className = 'burn'; f.textContent = '🔥';
      f.title = 'Изгаря веднага щом бъде прочетено'; meta.appendChild(f);
    }
    const rp = document.createElement('button');
    rp.type = 'button'; rp.className = 'lnk'; rp.textContent = 'отговори';
    rp.addEventListener('click', () => setReply(m));
    meta.appendChild(rp);
    if (mine) {
      const t = document.createElement('span'); t.className = 'tick' + (m.read ? ' read' : '');
      t.textContent = m.read ? '✓✓' : (m.deliv ? '✓' : '·');
      t.title = m.read ? 'Прочетено ' + hhmm(m.read) : (m.deliv ? 'Доставено ' + hhmm(m.deliv) : 'Изпратено');
      meta.appendChild(t);
      const x = document.createElement('button'); x.type = 'button'; x.className = 'lnk'; x.textContent = 'изтрий';
      x.addEventListener('click', async () => { await post('del', { id: m.id }); lastSig = ''; tick(); });
      meta.appendChild(x);
    }
    meta.appendChild(reactRow(m, mine));
    d.appendChild(meta);
    log.appendChild(d);
  }
  if (bottom) log.scrollTop = log.scrollHeight;
}

function title() { document.title = unread > 0 ? '(' + unread + ') Канал' : 'Канал'; }

/* ---------- снимки ---------- */
const photos = new Map();   // fileid → адрес на разшифрованата снимка в браузъра

async function shrink(file) {
  const bmp = await createImageBitmap(file);
  const max = 1600, s = Math.min(1, max / Math.max(bmp.width, bmp.height));
  const w = Math.max(1, Math.round(bmp.width * s)), h = Math.max(1, Math.round(bmp.height * s));
  const c = document.createElement('canvas'); c.width = w; c.height = h;
  const x = c.getContext('2d');
  x.fillStyle = '#fff'; x.fillRect(0, 0, w, h);   // инак прозрачното става черно
  x.drawImage(bmp, 0, 0, w, h); bmp.close();
  return new Promise((res, rej) => c.toBlob((b) => b ? res(b) : rej(new Error('canvas')), 'image/jpeg', .82));
}

async function loadPhoto(m, img) {
  if (photos.has(m.file)) { img.src = photos.get(m.file); return; }
  try {
    const r = await fetch('./index.php?file=' + encodeURIComponent(m.file), { credentials: 'same-origin', cache: 'no-store' });
    if (!r.ok) throw new Error('404');
    const buf = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(m.fiv) }, KEY, unb64(await r.text()));
    const url = URL.createObjectURL(new Blob([buf], { type: m.mime || 'image/jpeg' }));
    /* снимката идва след рисуването и избутва съдържанието – ако сме долу, оставаме долу */
    img.addEventListener('load', () => {
      const log = $('#log');
      if (log.scrollHeight - log.scrollTop - log.clientHeight < 420) log.scrollTop = log.scrollHeight;
    });
    photos.set(m.file, url); img.src = url;
  } catch (e) {
    img.replaceWith(Object.assign(document.createElement('div'),
      { className: 'ph bad', textContent: '🔒 снимката не може да се разчете' }));
  }
}

async function sendPhoto(file) {
  if (!KEY || !file) return;
  if (!/^image\//.test(file.type)) { say('Това не е снимка.'); return; }
  say('Заключваме снимката…');
  try {
    const buf = await (await shrink(file)).arrayBuffer();
    const fiv = crypto.getRandomValues(new Uint8Array(12));
    const data = b64(await crypto.subtle.encrypt({ name: 'AES-GCM', iv: fiv }, KEY, buf));
    if (data.length > <?= CHAT_IMG_MAX ?>) { say('Снимката е твърде голяма дори след смаляване.'); return; }
    const ta = $('#send textarea');
    const cap = await seal(KEY, ta.value.trim());
    const r = await post('send', { kind: 'img', ct: cap.ct, iv: cap.iv, data, fiv: b64(fiv),
                                   mime: 'image/jpeg', burn: burnOn ? '1' : '', reply_to: replyTo || '' });
    if (!r.ok) { say(r.msg); return; }
    ta.value = ''; setBurn(false); setReply(null); say(''); lastSig = ''; await tick();
  } catch (e) { say('Снимката не можа да се изпрати.'); }
}

function viewer(url) {
  $('#vimg').src = url; $('#vsave').href = url; $('#viewer').hidden = false;
}

/* ---------- потокът ---------- */
async function tick() {
  if (!KEY) return;
  let j;
  try {
    const r = await fetch('./index.php?feed=1', { credentials: 'same-origin', cache: 'no-store' });
    j = await r.json();
  } catch (e) { say('Няма връзка. Опитваме пак…', 'net'); return; }
  if (!j.ok) { say(j.msg || 'Сесията изтече.', 'net'); return; }
  if ($('#status').dataset.kind === 'net') say('');
  profiles = j.profiles;

  const other = j.role === 'admin' ? 'guest' : 'admin';
  $('#othername').textContent = profiles[other].emoji + ' ' + profiles[other].name;
  $('#dot').className = 'dot' + (j.other.online ? ' on' : '');
  $('#state').innerHTML = j.other.typing ? '<b>пише…</b>' : (j.other.online ? '<b>в чата</b>' : 'последно ' + ago(j.other.last));
  $('#keepnote').textContent = 'Трие се: ' + CFG.keepText + '. Непрочетените остават.';

  /* разчитаме новите */
  let fresh = 0;
  for (const m of j.msgs) {
    if (plain.has(m.id)) continue;
    try { plain.set(m.id, await open_(KEY, m.iv, m.ct)); } catch (e) { /* чужд ключ */ }
    if (m.who !== j.role && m.id > maxSeen) fresh++;
  }
  for (const id of [...plain.keys()]) if (!j.msgs.some((m) => m.id === id)) plain.delete(id);
  /* изтритите снимки ги пускаме и от паметта на браузъра */
  for (const f of [...photos.keys()]) {
    if (!j.msgs.some((m) => m.file === f)) { URL.revokeObjectURL(photos.get(f)); photos.delete(f); }
  }

  const sig = JSON.stringify([j.msgs.map((m) => [m.id, m.deliv, m.read, m.react]), j.profiles, j.other]);
  if (sig !== lastSig) { lastSig = sig; render(j.msgs); }

  const top = j.msgs.length ? Math.max(...j.msgs.map((m) => m.id)) : 0;
  const incoming = j.msgs.filter((m) => m.who !== j.role).map((m) => m.id);
  const topIn = incoming.length ? Math.max(...incoming) : 0;

  if (booted && fresh > 0 && document.hidden) { unread += fresh; title(); }
  booted = true;

  /* „прочетено“ – само когато екранът е отворен */
  if (!document.hidden && topIn > maxSeen) {
    maxSeen = topIn; unread = 0; title();
    await post('read', { upto: topIn });
    lastSig = '';
  } else if (topIn > maxSeen && !document.hidden) maxSeen = topIn;
}

/* ---------- писане и изход след бездействие ---------- */
let idleAt = Date.now(), typedAt = 0, timer = null;
function bump() { idleAt = Date.now(); }

function start() {
  title();
  tick();
  if (timer) clearInterval(timer);
  timer = setInterval(() => {
    if (Date.now() - idleAt > CFG.idle * 1000) { sessionStorage.removeItem(KEEP); location.href = './?logout=1'; return; }
    tick();
  }, 3000);

  const sf = $('#send');
  sf.addEventListener('submit', async (e) => {
    e.preventDefault();
    const ta = sf.body, text = ta.value.trim();
    if (!text || !KEY) return;
    const btn = sf.querySelector('button'); btn.disabled = true;
    try {
      const { iv, ct } = await seal(KEY, text);
      const r = await post('send', { ct, iv, burn: burnOn ? '1' : '', reply_to: replyTo || '' });
      if (r.ok) { ta.value = ''; setBurn(false); setReply(null); lastSig = ''; await tick(); } else say(r.msg);
    } catch (x) { say('Съобщението не можа да се заключи.'); }
    btn.disabled = false; ta.focus();
  });
  sf.body.addEventListener('keydown', (e) => {
    bump();
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sf.requestSubmit(); }
  });
  sf.body.addEventListener('input', () => {
    if (Date.now() - typedAt > 3000) { typedAt = Date.now(); post('typing', {}); }
  });
  /* снимка с Ctrl+V */
  sf.body.addEventListener('paste', (e) => {
    const it = [...((e.clipboardData && e.clipboardData.items) || [])].find((i) => /^image\//.test(i.type));
    if (it) { e.preventDefault(); sendPhoto(it.getAsFile()); }
  });
  /* снимка с влачене */
  const zone = $('#drop');
  const hasFiles = (e) => e.dataTransfer && [...e.dataTransfer.types].includes('Files');
  document.addEventListener('dragover', (e) => { if (hasFiles(e)) { e.preventDefault(); zone.classList.add('on'); } });
  document.addEventListener('dragleave', (e) => { if (!e.relatedTarget) zone.classList.remove('on'); });
  document.addEventListener('drop', (e) => {
    if (!hasFiles(e)) return;
    e.preventDefault(); zone.classList.remove('on');
    const f = e.dataTransfer.files && e.dataTransfer.files[0];
    if (f) sendPhoto(f);
  });

  document.addEventListener('visibilitychange', () => { if (!document.hidden) { bump(); unread = 0; title(); tick(); } });
  ['click', 'keydown', 'touchstart'].forEach((ev) => document.addEventListener(ev, bump, { passive: true }));
}

/* ---------- емотиконки, снимки, изгаряне ---------- */
const EMO = ('😀 😃 😄 😁 😅 😂 🤣 🙂 🙃 😉 😊 😇 🥰 😍 🤩 😘 😗 😚 😙 🥲 😋 😛 😜 🤪 😝 🤗 🤭 🤫 🤔 🤐 '
  + '😐 😑 😶 😏 😒 🙄 😬 😮‍💨 😌 😔 😪 🤤 😴 🥵 🥶 🥴 😵 🤯 🥳 😎 🤓 🧐 😕 😟 🙁 😮 😯 😲 😳 🥺 '
  + '😦 😧 😨 😰 😥 😢 😭 😱 😖 😣 😞 😓 😩 😫 🥱 😤 😡 🤬 😈 💀 💩 👻 👽 🤖 🎃 😺 😻 🙀 😿 '
  + '👍 👎 👌 ✌️ 🤞 🤟 🤘 👏 🙌 🤝 🙏 💪 👋 🤲 ✍️ 💅 👀 🫶 '
  + '❤️ 🧡 💛 💚 💙 💜 🖤 🤍 💔 ❣️ 💕 💞 💓 💗 💖 💘 💝 💌 💋 🔥 ✨ 🌟 ⭐ 💫 💥 💢 💤 '
  + '🌹 🌸 🌺 🌻 🌷 🍀 🌙 ☀️ ⛅ 🌧️ ❄️ ⛄ 🌈 🎄 🎁 🎉 🎊 🥂 🍾 ☕ 🍷 🍺 🍕 🍔 🍫 🍰 🎂 '
  + '🏠 🚗 ✈️ 🚂 ⌚ 📱 💻 📷 🔑 🔒 🔓 📎 ✂️ 📌 💡 🕯️ 🎵 🎧 ⚽ 🏀 🎯 🎲 🃏 '
  + '✅ ❌ ❗ ❓ ⚠️ 🔴 🟠 🟡 🟢 🔵 🟣 ⚫ ⚪ ➕ ➖ ✔️ 💯 🆗 🔝 ♾️').split(' ');

let burnOn = false;
function setBurn(v) {
  burnOn = v;
  const b = $('#burnbtn');
  b.classList.toggle('on', v); b.setAttribute('aria-pressed', v ? 'true' : 'false');
}

function insertText(t) {
  const ta = $('#send textarea');
  const a = ta.selectionStart ?? ta.value.length, z = ta.selectionEnd ?? ta.value.length;
  ta.value = ta.value.slice(0, a) + t + ta.value.slice(z);
  ta.selectionStart = ta.selectionEnd = a + t.length;
  ta.focus();
}

if (CFG.role) {
  const pick = $('#picker');
  for (const e of EMO) {
    const b = document.createElement('button'); b.type = 'button'; b.textContent = e;
    b.addEventListener('click', () => insertText(e));
    pick.appendChild(b);
  }
  $('#emojibtn').addEventListener('click', () => {
    pick.hidden = !pick.hidden;
    $('#emojibtn').setAttribute('aria-expanded', pick.hidden ? 'false' : 'true');
    $('#emojibtn').classList.toggle('on', !pick.hidden);
  });
  $('#burnbtn').addEventListener('click', () => {
    setBurn(!burnOn);
    say(burnOn ? 'Следващото съобщение изгаря веднага щом бъде прочетено.' : '');
  });
  $('#filebtn').addEventListener('click', () => $('#file').click());
  $('#file').addEventListener('change', (e) => {
    const f = e.target.files && e.target.files[0];
    e.target.value = '';
    if (f) sendPhoto(f);
  });
  $('#vclose').addEventListener('click', () => { $('#viewer').hidden = true; $('#vimg').removeAttribute('src'); });
  $('#replycancel').addEventListener('click', () => setReply(null));
  $('#notme').addEventListener('click', () => {
    try { localStorage.removeItem(WHO); } catch (x) {}
    location.href = './?logout=1';
  });
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (!$('#viewer').hidden) { $('#viewer').hidden = true; $('#vimg').removeAttribute('src'); }
    else if (!$('#picker').hidden) $('#emojibtn').click();
    else if (replyTo) setReply(null);
  });
  $('#passform').addEventListener('submit', async (e) => {
    e.preventDefault();
    const r = await post('setpass', { password: e.target.password.value });
    say(r.msg || ''); if (r.ok) e.target.reset();
  });

  $('#panic').addEventListener('click', async () => {
    if (!confirm('Да изтрия всички съобщения и снимки веднага – и за двамата?')) return;
    const r = await post('panic', {});
    plain.clear();
    for (const [f, u] of photos) { URL.revokeObjectURL(u); photos.delete(f); }
    lastSig = ''; say(r.msg || ''); tick();
  });
  const pf = $('#profform');
  pf.addEventListener('submit', async (e) => {
    e.preventDefault();
    const picked = pf.querySelector('input[name=emoji]:checked');
    const r = await post('profile', { name: pf.querySelector('input[name=name]').value.trim(), emoji: picked ? picked.value : '' });
    say(r.msg || ''); if (r.ok) { lastSig = ''; tick(); }
  });

  const lf = $('#lockform');
  lf.addEventListener('submit', async (e) => {
    e.preventDefault();
    say('Правим ключа…');
    const err = await applyLock(lf.pass.value, lf.pass2.value);
    if (err) say(err); else lf.reset();
  });
  $('#keepform').addEventListener('submit', async (e) => {
    e.preventDefault();
    const r = await post('keep', { keep: e.target.keep.value });
    say(r.msg || ''); if (r.ok) { CFG.keepText = e.target.keep.selectedOptions[0].textContent; lastSig = ''; tick(); }
  });
  bootKey();
}
</script>
</body>
</html>
