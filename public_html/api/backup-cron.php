<?php
/* Нощно копие на базата ИЗВЪН public_html.

   Качването на сайта не стига до папката, в която пише този скрипт, затова копията
   преживяват всяко качване – включително изтриване на файлове от хранилището.

   Слага се веднъж в cPanel → Cron Jobs, един път на ден:
       /usr/local/bin/php /home/ПОТРЕБИТЕЛ/public_html/api/backup-cron.php

   Копията отиват в /home/ПОТРЕБИТЕЛ/smetko-backups/ и се пазят последните 30 дни.
   Скриптът работи само от командния ред – през браузър отговаря 404.
*/
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const KEEP_DAYS = 30;

$db = __DIR__ . '/data/smetko.sqlite';
/* ../../ от api/ е папката над public_html – там качването не влиза. */
$out = dirname(__DIR__, 2) . '/smetko-backups';

function say(string $s): void { fwrite(STDOUT, date('Y-m-d H:i:s') . '  ' . $s . PHP_EOL); }
function die_with(string $s): never { fwrite(STDERR, date('Y-m-d H:i:s') . '  ГРЕШКА: ' . $s . PHP_EOL); exit(1); }

if (!is_file($db)) die_with('няма база на ' . $db);
if (!is_dir($out) && !@mkdir($out, 0700, true)) die_with('не мога да създам ' . $out);
if (!is_writable($out)) die_with('няма право за писане в ' . $out);

$target = $out . '/smetko-' . date('Y-m-d') . '.sqlite';
if (is_file($target)) { say('днешното копие вече съществува, нищо за правене'); exit(0); }

$tmp = $target . '.part';
@unlink($tmp);

/* VACUUM INTO прави цялостно копие дори докато сайтът пише в базата (WAL). */
try {
    $pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->setAttribute(PDO::ATTR_TIMEOUT, 20);
    $pdo->exec('PRAGMA busy_timeout=20000');
    $pdo->exec("VACUUM INTO '" . str_replace("'", "''", $tmp) . "'");
    $pdo = null;
} catch (Throwable $e) {
    @unlink($tmp);
    die_with('копирането не стана: ' . $e->getMessage());
}

/* Проверяваме, че копието наистина е база на Сметко, преди да го приемем. */
try {
    $t = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tables = $t->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    $t = null;
    foreach (['settings', 'codes', 'redemptions'] as $need) {
        if (!in_array($need, $tables, true)) throw new RuntimeException('липсва таблица ' . $need);
    }
} catch (Throwable $e) {
    @unlink($tmp);
    die_with('копието не е редовна база: ' . $e->getMessage());
}

if (!@rename($tmp, $target)) { @unlink($tmp); die_with('не мога да преименувам готовото копие'); }
@chmod($target, 0600);
say('готово копие: ' . $target . ' (' . round(filesize($target) / 1024) . ' KB)');

/* Пазим последните KEEP_DAYS копия. */
$all = glob($out . '/smetko-*.sqlite') ?: [];
sort($all);
while (count($all) > KEEP_DAYS) {
    $old = array_shift($all);
    if (@unlink($old)) say('изтрито старо копие: ' . basename($old));
}
say('копия в папката: ' . count(glob($out . '/smetko-*.sqlite') ?: []));
