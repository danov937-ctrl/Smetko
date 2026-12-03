<?php
/* Скрит чат между админа и още един човек.
   Страницата не е свързана с нищо на сайта, не е в картата на сайта и не се индексира.
   Достъп има само с парола. Съобщенията се трият сами CHAT_TTL секунди след изпращането. */
declare(strict_types=1);
require __DIR__ . '/../api/lib.php';

const CHAT_TTL = 3 * 3600; // три часа
const CHAT_MAX = 1000;     // знака на съобщение

session_name('smetko_chat');
session_set_cookie_params(['lifetime' => 0, 'path' => '/passion/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Strict']);
session_start();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; img-src 'none'; frame-ancestors 'none'");

$pdo = db();
$pdo->exec('CREATE TABLE IF NOT EXISTS chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, who TEXT, body TEXT, created_at TEXT)');
$pdo->prepare('DELETE FROM chat_messages WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - CHAT_TTL)]);

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

/* Ролята важи само докато паролата на съответния човек не е сменена. */
function chat_hash(string $role): string {
    return $role === 'admin' ? setting('admin_hash', '') : setting('chat_guest_hash', '');
}
function chat_role(): ?string {
    $r = $_SESSION['role'] ?? '';
    if ($r !== 'admin' && $r !== 'guest') return null;
    $h = chat_hash($r);
    return $h !== '' && hash_equals((string)($_SESSION['sig'] ?? ''), hash('sha256', $h)) ? $r : null;
}
function reply(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* Профил: име и картинка за всеки от двамата. */
const CHAT_EMOJI = ['🦉', '🐱', '🐶', '🦊', '🐻', '🐼', '🐸', '🦄', '🌟', '🚀', '🎨', '⚽'];
function chat_profile(string $role): array {
    $name = trim((string)setting('chat_name_' . $role, ''));
    $emoji = (string)setting('chat_emoji_' . $role, '');
    return [
        'name' => $name !== '' ? $name : ($role === 'admin' ? 'Админ' : 'Вторият човек'),
        'emoji' => in_array($emoji, CHAT_EMOJI, true) ? $emoji : ($role === 'admin' ? '🦉' : '🐱'),
    ];
}
function chat_profiles(): array {
    return ['admin' => chat_profile('admin'), 'guest' => chat_profile('guest')];
}

$role = chat_role();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        reply(['ok' => false, 'msg' => 'Сесията изтече. Презаредете страницата.'], 403);
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'login') {
        if (too_many('chat_login', 8, 900)) reply(['ok' => false, 'msg' => 'Твърде много опити. Изчакайте 15 минути.'], 429);
        $pw = (string)($_POST['password'] ?? '');
        $who = null;
        if (chat_hash('admin') !== '' && password_verify($pw, chat_hash('admin'))) $who = 'admin';
        elseif (chat_hash('guest') !== '' && password_verify($pw, chat_hash('guest'))) $who = 'guest';
        if ($who === null) { note_attempt('chat_login'); reply(['ok' => false, 'msg' => 'Грешна парола.'], 401); }
        session_regenerate_id(true);
        $_SESSION['role'] = $who;
        $_SESSION['sig'] = hash('sha256', chat_hash($who));
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        reply(['ok' => true]);
    }

    if ($role === null) reply(['ok' => false, 'msg' => 'Влезте първо.'], 401);

    if ($action === 'profile') {
        $name = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($_POST['name'] ?? '')));
        $emoji = (string)($_POST['emoji'] ?? '');
        if ($name === '' || mb_strlen($name) > 30) reply(['ok' => false, 'msg' => 'Името трябва да е между 1 и 30 знака.'], 400);
        if (!in_array($emoji, CHAT_EMOJI, true)) reply(['ok' => false, 'msg' => 'Изберете картинка от списъка.'], 400);
        set_setting('chat_name_' . $role, $name);
        set_setting('chat_emoji_' . $role, $emoji);
        reply(['ok' => true, 'msg' => 'Профилът е записан.']);
    }

    if ($action === 'send') {
        if (too_many('chat_send', 60, 60)) reply(['ok' => false, 'msg' => 'Твърде бързо. Изчакайте малко.'], 429);
        $body = trim((string)($_POST['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > CHAT_MAX) {
            reply(['ok' => false, 'msg' => 'Съобщението трябва да е между 1 и ' . CHAT_MAX . ' знака.'], 400);
        }
        note_attempt('chat_send');
        $pdo->prepare('INSERT INTO chat_messages(who, body, created_at) VALUES(?, ?, ?)')
            ->execute([$role, $body, gmdate('Y-m-d H:i:s')]);
        reply(['ok' => true]);
    }

    if ($role !== 'admin') reply(['ok' => false, 'msg' => 'Само за админа.'], 403);

    if ($action === 'clear') {
        $pdo->exec('DELETE FROM chat_messages');
        reply(['ok' => true, 'msg' => 'Съобщенията са изчистени.']);
    }
    if ($action === 'setguest') {
        $p = (string)($_POST['password'] ?? '');
        if (mb_strlen($p) < 10) reply(['ok' => false, 'msg' => 'Паролата трябва да е поне 10 знака.'], 400);
        set_setting('chat_guest_hash', password_hash($p, PASSWORD_DEFAULT));
        reply(['ok' => true, 'msg' => 'Паролата е записана. Вторият човек трябва да влезе с нея.']);
    }
    if ($action === 'revoke') {
        set_setting('chat_guest_hash', '');
        reply(['ok' => true, 'msg' => 'Достъпът на втория човек е изключен.']);
    }
    reply(['ok' => false, 'msg' => 'Непознато действие.'], 400);
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ./');
    exit;
}

if (isset($_GET['feed'])) {
    if ($role === null) reply(['ok' => false, 'msg' => 'Влезте първо.'], 401);
    $rows = array_reverse($pdo->query('SELECT id, who, body, created_at FROM chat_messages ORDER BY id DESC LIMIT 300')->fetchAll());
    reply(['ok' => true, 'role' => $role, 'profiles' => chat_profiles(), 'msgs' => array_map(fn($r) => [
        'id' => (int)$r['id'], 'who' => $r['who'], 'body' => $r['body'], 'at' => $r['created_at'],
    ], $rows)]);
}

header('Content-Type: text/html; charset=utf-8');
$csrf = (string)$_SESSION['csrf'];
?>
<!doctype html>
<html lang="bg">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Чат</title>
<style>
  :root { color-scheme: light; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; background: #F4F8FF; color: #15306E;
         min-height: 100vh; display: flex; flex-direction: column; }
  header { display: flex; gap: 12px; align-items: center; padding: 12px 16px; background: #1E3A8A; color: #fff; }
  header b { font-size: 1.05rem; }
  header span { flex: 1; opacity: .8; font-size: .9rem; }
  header a { color: #fff; font-size: .9rem; }
  details.admin { background: #fff; padding: 10px 16px; border-bottom: 1px solid #DCE6F5; }
  details.admin form { display: grid; gap: 8px; max-width: 420px; margin: 10px 0; }
  .row { display: flex; gap: 8px; flex-wrap: wrap; }
  main#log { flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 10px; }
  .msg { max-width: 82%; padding: 10px 12px; border-radius: 14px; background: #fff; box-shadow: 0 2px 8px rgba(20,50,110,.08); }
  .msg.me { align-self: flex-end; background: #3299FF; color: #fff; }
  .msg .body { white-space: pre-wrap; word-break: break-word; }
  .msg small { display: block; opacity: .7; font-size: .75rem; margin-top: 4px; }
  .empty { text-align: center; opacity: .6; margin: auto; }
  form#send { display: flex; gap: 8px; padding: 12px; background: #fff; border-top: 1px solid #DCE6F5; }
  textarea, input { font: inherit; padding: 10px; border: 1px solid #C8D6EE; border-radius: 10px; }
  textarea { flex: 1; resize: none; }
  button { font: inherit; font-weight: 700; padding: 10px 16px; border: 0; border-radius: 10px; background: #1E3A8A; color: #fff; cursor: pointer; }
  button.ghost { background: #fff; color: #1E3A8A; border: 1px solid #1E3A8A; }
  .box { max-width: 340px; margin: 14vh auto; padding: 24px; background: #fff; border-radius: 16px; width: calc(100% - 32px); }
  .box form { display: grid; gap: 10px; }
  .note { font-size: .8rem; opacity: .7; text-align: center; margin: 4px; }
  #status { color: #b00020; font-size: .85rem; margin: 4px 16px; min-height: 1em; }
  .emojis { display: flex; flex-wrap: wrap; gap: 6px; margin: 10px 0; }
  .em { position: relative; cursor: pointer; }
  .em input { position: absolute; opacity: 0; width: 1px; height: 1px; }
  .em span { display: inline-block; font-size: 1.5rem; padding: 2px 6px; border-radius: 10px; border: 2px solid transparent; }
  .em input:checked + span { border-color: #1E3A8A; background: #EAF3FF; }
  .em input:focus-visible + span { outline: 2px solid #3299FF; }
  @media (max-width: 480px) { .msg { max-width: 92%; } }
</style>
</head>
<body>
<?php if ($role === null): ?>
  <section class="box">
    <h1 style="font-size:1.3rem;margin:0 0 12px">Вход</h1>
    <form id="login">
      <input type="password" name="password" placeholder="Парола" required autocomplete="current-password" autofocus>
      <button>Влез</button>
      <p id="err" style="color:#b00020;margin:0;font-size:.9rem"></p>
    </form>
  </section>
<?php else: ?>
  <header>
    <b>Чат</b>
    <span><?= $role === 'admin' ? 'Вие сте админ' : 'Влезли сте' ?></span>
    <a href="./?logout=1">Изход</a>
  </header>
  <?php $me = chat_profile($role); ?>
  <details class="admin">
    <summary>Моят профил: <?= $me['emoji'] ?> <?= htmlspecialchars($me['name'], ENT_QUOTES, 'UTF-8') ?></summary>
    <form id="profform">
      <label>Как ви виждат
        <input name="name" maxlength="30" required value="<?= htmlspecialchars($me['name'], ENT_QUOTES, 'UTF-8') ?>" style="width:100%">
      </label>
      <div class="emojis">
        <?php foreach (CHAT_EMOJI as $e): ?>
        <label class="em"><input type="radio" name="emoji" value="<?= $e ?>"<?= $e === $me['emoji'] ? ' checked' : '' ?>><span><?= $e ?></span></label>
        <?php endforeach; ?>
      </div>
      <button>Запиши профила</button>
    </form>
  </details>
  <?php if ($role === 'admin'): ?>
  <details class="admin">
    <summary>Настройки за втория човек</summary>
    <form id="setguest">
      <label>Нова парола за втория човек (мин. 10 знака)
        <input type="password" name="password" minlength="10" required autocomplete="new-password" style="width:100%">
      </label>
      <button>Запиши паролата</button>
    </form>
    <div class="row">
      <button id="revoke" class="ghost" type="button">Изключи достъпа му</button>
      <button id="clear" class="ghost" type="button">Изчисти съобщенията</button>
    </div>
  </details>
  <?php endif; ?>
  <main id="log" aria-live="polite"></main>
  <form id="send">
    <textarea name="body" rows="2" maxlength="1000" placeholder="Напишете съобщение…" required></textarea>
    <button>Изпрати</button>
  </form>
  <p class="note">Съобщенията се трият сами след 3 часа.</p>
<?php endif; ?>
<p id="status" role="status"></p>

<script>
const CSRF = <?= json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const ROLE = <?= json_encode($role, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const $ = (s) => document.querySelector(s);
const status_ = (t) => { const s = $('#status'); if (s) s.textContent = t || ''; };

async function post(action, fields) {
  const fd = new FormData();
  fd.append('csrf', CSRF);
  fd.append('action', action);
  for (const k in fields) fd.append(k, fields[k]);
  try {
    const r = await fetch('./index.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    return await r.json();
  } catch (e) {
    return { ok: false, msg: 'Няма връзка.' };
  }
}

const lg = $('#login');
if (lg) lg.addEventListener('submit', async (e) => {
  e.preventDefault();
  const r = await post('login', { password: lg.password.value });
  if (r.ok) location.reload(); else $('#err').textContent = r.msg;
});

function fmt(at) {
  return new Date(at.replace(' ', 'T') + 'Z').toLocaleTimeString('bg-BG', { hour: '2-digit', minute: '2-digit' });
}
function render(msgs, profiles) {
  const log = $('#log');
  const atBottom = log.scrollHeight - log.scrollTop - log.clientHeight < 80;
  log.textContent = '';
  if (!msgs.length) {
    const p = document.createElement('p'); p.className = 'empty'; p.textContent = 'Още няма съобщения.';
    log.appendChild(p);
  }
  for (const m of msgs) {
    const mine = m.who === ROLE;
    const p = (profiles && profiles[m.who]) || { name: '', emoji: '' };
    const d = document.createElement('div'); d.className = 'msg' + (mine ? ' me' : '');
    const b = document.createElement('div'); b.className = 'body'; b.textContent = m.body;
    const t = document.createElement('small'); t.textContent = p.emoji + ' ' + p.name + ' · ' + fmt(m.at);
    d.append(b, t);
    log.appendChild(d);
  }
  if (atBottom) log.scrollTop = log.scrollHeight;
}

let lastSig = '';
async function feed() {
  try {
    const r = await fetch('./index.php?feed=1', { credentials: 'same-origin', cache: 'no-store' });
    const j = await r.json();
    if (!j.ok) { status_(j.msg); return; }
    const s = JSON.stringify([j.msgs, j.profiles]);
    if (s !== lastSig) { lastSig = s; render(j.msgs, j.profiles); }
    status_('');
  } catch (e) {
    status_('Няма връзка. Опитваме пак…');
  }
}

if (ROLE) {
  feed();
  setInterval(feed, 4000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) feed(); });

  const sf = $('#send');
  sf.addEventListener('submit', async (e) => {
    e.preventDefault();
    const ta = sf.body;
    const text = ta.value.trim();
    if (!text) return;
    const r = await post('send', { body: text });
    if (r.ok) { ta.value = ''; lastSig = ''; feed(); } else status_(r.msg);
  });
  sf.body.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sf.requestSubmit(); }
  });

  const pf = $('#profform');
  pf.addEventListener('submit', async (e) => {
    e.preventDefault();
    const picked = pf.querySelector('input[name=emoji]:checked');
    if (!picked) { status_('Изберете картинка.'); return; }
    const name = pf.querySelector('input[name=name]').value.trim();
    const r = await post('profile', { name, emoji: picked.value });
    status_(r.msg || '');
    if (r.ok) { lastSig = ''; feed(); }
  });

  if (ROLE === 'admin') {
    const sg = $('#setguest');
    sg.addEventListener('submit', async (e) => {
      e.preventDefault();
      const r = await post('setguest', { password: sg.password.value });
      status_(r.msg || '');
      if (r.ok) sg.reset();
    });
    $('#revoke').addEventListener('click', async () => {
      if (!confirm('Да изключа достъпа на втория човек? Ще трябва нова парола, за да влезе отново.')) return;
      const r = await post('revoke', {});
      status_(r.msg || '');
    });
    $('#clear').addEventListener('click', async () => {
      if (!confirm('Да изчистя всички съобщения?')) return;
      const r = await post('clear', {});
      status_(r.msg || '');
      lastSig = ''; feed();
    });
  }
}
</script>
</body>
</html>
