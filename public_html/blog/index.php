<?php
/* Блог на Сметко: списък със статии (/blog/) и отделна статия (/blog/<адрес>). Шаблонът е blog/_layout.html (генерира се от tools/build.py). */
declare(strict_types=1);
require __DIR__ . '/../api/lib.php';
require __DIR__ . '/../api/blog_seed.php';
$pdo = db();
blog_seed($pdo);
blog_seed2($pdo);
blog_seed3($pdo);

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function bdate(?string $d): string {
    if (!$d) return '';
    $m = ['', 'януари', 'февруари', 'март', 'април', 'май', 'юни', 'юли', 'август', 'септември', 'октомври', 'ноември', 'декември'];
    $t = strtotime($d); return (int)date('j', $t) . ' ' . $m[(int)date('n', $t)] . ' ' . date('Y', $t);
}
function render(string $title, string $desc, string $canon, string $body, string $headExtra = '', int $status = 200,
                string $ogType = 'website', string $ogImg = ''): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    $tpl = (string)@file_get_contents(__DIR__ . '/_layout.html');
    echo strtr($tpl, ['{{TITLE}}' => e($title), '{{DESC}}' => e($desc), '{{CANON}}' => e($canon),
        '{{OGTYPE}}' => e($ogType), '{{OGIMG}}' => e($ogImg ?: SITE_URL . '/assets/images/og-image.png'),
        '{{HEAD}}' => $headExtra, '{{BODY}}' => $body]);
    exit;
}
/* Споделяне – само връзки, без чужди скриптове: нито Фейсбук, нито някой друг
   получава посетителя, докато той сам не натисне бутона. */
function share_box(string $url, string $title): string {
    $u = rawurlencode($url);
    $t = rawurlencode($title . ' · Сметко');
    return '<div class="bp-share"><b>Хареса ли ви? Споделете я:</b><div class="sh-row">'
        . '<a class="sh fb" href="https://www.facebook.com/sharer/sharer.php?u=' . $u . '" target="_blank" rel="noopener nofollow"'
        . ' onclick="window.open(this.href,\'share\',\'width=640,height=640\');return false" aria-label="Сподели във Facebook">'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12.06C22 6.5 17.52 2 12 2S2 6.5 2 12.06c0 5 3.66 9.15 8.44 9.94v-7.03H7.9v-2.91h2.54V9.85c0-2.52 1.5-3.91 3.77-3.91 1.1 0 2.24.2 2.24.2v2.46h-1.26c-1.24 0-1.63.78-1.63 1.57v1.89h2.78l-.45 2.91h-2.33V22c4.78-.79 8.44-4.94 8.44-9.94Z"/></svg>Facebook</a>'
        . '<a class="sh vb" href="viber://forward?text=' . $t . '%20' . $u . '" rel="nofollow" aria-label="Сподели във Viber">'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 1C7.2 1 3.3 2.6 2.4 6.5c-.5 2.2-.5 5.6 0 7.8.6 2.6 2.6 4.2 4.6 4.7v3.3c0 .6.7.9 1.1.4l2.1-2.5c.6 0 1.2.1 1.8.1 4.8 0 8.7-1.6 9.6-5.5.5-2.2.5-5.6 0-7.8C20.7 2.6 16.8 1 12 1Zm3.6 13.4c-.3.6-1 .9-1.6.7-2.4-.7-4.5-2.5-5.6-4.8-.3-.6 0-1.4.6-1.7l.6-.3c.4-.2.8 0 1 .3l.7 1.2c.2.3.1.7-.2.9l-.4.3c.6 1.1 1.5 2 2.6 2.5l.3-.4c.2-.3.6-.4.9-.2l1.2.7c.3.2.4.6.3 1l-.4.8ZM12 5.6c2.8 0 5 2.2 5 5h-1.3c0-2-1.7-3.7-3.7-3.7V5.6Zm0 2.2c1.6 0 2.8 1.2 2.8 2.8h-1.3c0-.8-.7-1.5-1.5-1.5V7.8Z"/></svg>Viber</a>'
        . '<button class="sh cp" type="button" data-copy="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.6 13.4a4 4 0 0 0 5.7 0l3-3a4 4 0 1 0-5.7-5.7l-1.2 1.2a1 1 0 1 0 1.4 1.4l1.2-1.2a2 2 0 1 1 2.9 2.9l-3 3a2 2 0 0 1-2.9 0 1 1 0 0 0-1.4 1.4Z"/><path d="M13.4 10.6a4 4 0 0 0-5.7 0l-3 3a4 4 0 1 0 5.7 5.7l1.2-1.2a1 1 0 1 0-1.4-1.4l-1.2 1.2a2 2 0 1 1-2.9-2.9l3-3a2 2 0 0 1 2.9 0 1 1 0 0 0 1.4-1.4Z"/></svg><span>Копирай връзката</span></button>'
        . '</div><a class="bp-all" href="blog/">← Всички статии</a></div>';
}

/* Кои статии да предложим в края.

   По-рано тук стояха последните три от същата рубрика, а рубриките са широки –
   „Съвети за родители“ са над двайсет статии и „последните“ рядко са свързаните.
   Сега се мерят общите думи, като думите, които се срещат навсякъде („дете“,
   „математика“, „клас“), тежат малко, а редките – много. Заглавието тежи тройно. */
function words(string $s): array {
    $s = mb_strtolower(strip_tags($s), 'UTF-8');
    $s = preg_replace('~[^\p{L}\p{N}]+~u', ' ', $s);
    $out = [];
    foreach (preg_split('~\s+~u', trim((string)$s)) as $w) {
        if (mb_strlen($w, 'UTF-8') < 4) continue;
        $out[] = mb_substr($w, 0, 6, 'UTF-8');   // отрязваме окончанието: „задачи“ и „задачата“ са едно
    }
    return $out;
}
function related(array $post, array $all, int $n = 3): array {
    $N = max(1, count($all));
    $toks = [];   // по статия: дума => тежест
    $df = [];
    foreach ($all as $p) {
        $t = [];
        foreach (words((string)$p['title']) as $w) $t[$w] = ($t[$w] ?? 0) + 3;
        foreach (words((string)$p['excerpt']) as $w) $t[$w] = ($t[$w] ?? 0) + 1;
        $toks[$p['slug']] = $t;
        foreach (array_keys($t) as $w) $df[$w] = ($df[$w] ?? 0) + 1;
    }
    /* Нормализираме всяка статия по дължината ѝ, инак дългите общи заглавия
       („Какво трябва да знае детето в края на 1., 2., 3. и 4. клас“) излизат навсякъде. */
    $vec = [];
    foreach ($toks as $slug => $t) {
        $v = [];
        $len = 0.0;
        foreach ($t as $w => $wt) {
            $x = $wt * log($N / max(1, $df[$w]));
            $v[$w] = $x;
            $len += $x * $x;
        }
        $len = sqrt($len) ?: 1.0;
        foreach ($v as $w => $x) $v[$w] = $x / $len;
        $vec[$slug] = $v;
    }
    $mine = $vec[$post['slug']] ?? [];
    $scored = [];
    foreach ($all as $p) {
        if ($p['slug'] === $post['slug']) continue;
        $s = 0.0;
        foreach ($vec[$p['slug']] as $w => $x) {
            if (isset($mine[$w])) $s += $x * $mine[$w];
        }
        if ($p['category'] === $post['category']) $s += 0.03;
        $scored[] = ['p' => $p, 's' => $s];
    }
    usort($scored, fn($a, $b) => $b['s'] <=> $a['s']
        ?: strcmp((string)$b['p']['published_at'], (string)$a['p']['published_at']));
    return array_map(fn($x) => $x['p'], array_slice($scored, 0, $n));
}

function hero(string $h1, string $lead, string $crumb): string {
    return '<section class="page-hero"><span class="cloud c1"></span><span class="cloud c2"></span><div class="wrap"><div><div class="breadcrumbs"><a href="/">Начало</a> › ' . $crumb . '</div><h1>' . $h1 . '</h1><p class="lead">' . $lead . '</p></div><div class="owl" data-owl="think"></div></div></section>';
}
function card(array $p): string {
    $img = $p['image'] ? '<img src="' . e($p['image']) . '" alt="" loading="lazy">' : '<span class="bc-emo">' . e($p['emoji'] ?: '🦉') . '</span>';
    return '<a class="blog-card" href="blog/' . e($p['slug']) . '"><div class="bc-cover">' . $img . '</div><div class="bc-body"><span class="bc-cat">' . e($p['category']) . '</span><h3>' . e($p['title']) . '</h3><p>' . e($p['excerpt']) . '</p><span class="bc-date">' . bdate($p['published_at']) . '</span></div></a>';
}

$slug = preg_replace('/[^a-z0-9-]/', '', (string)($_GET['s'] ?? ''));
if ($slug !== '') {
    $st = $pdo->prepare('SELECT * FROM posts WHERE slug = ? AND published = 1 AND published_at <= ?'); $st->execute([$slug, today()]);
    $p = $st->fetch();
    if (!$p) render('Статията не е намерена – Сметко', 'Тази статия не съществува.', SITE_URL . '/blog/', hero('Няма такава статия', 'Може би е преместена. Вижте другите статии в блога.', '<a href="blog/">Блог</a>') . '<section class="section"><div class="wrap" style="text-align:center"><a class="btn" href="blog/">← Към блога</a></div></section>', '<meta name="robots" content="noindex">', 404);
    $pdo->prepare('UPDATE posts SET views = views + 1 WHERE id = ?')->execute([(int)$p['id']]);
    $more = $pdo->prepare('SELECT * FROM posts WHERE published = 1 AND published_at <= ?');
    $more->execute([today()]);
    $rel = implode('', array_map('card', related($p, $more->fetchAll(), 3)));
    $url = SITE_URL . '/blog/' . $p['slug'];
    $shareImg = is_file(__DIR__ . '/../assets/blog/' . $p['slug'] . '.jpg')
        ? SITE_URL . '/assets/blog/' . $p['slug'] . '.jpg'
        : SITE_URL . '/assets/images/og-image.png';
    $html = md_to_html((string)$p['body']);
    $words = count(preg_split('/\s+/u', trim(strip_tags($html))) ?: []);
    $mins = max(1, (int)round($words / 180));
    $upd = substr((string)$p['updated_at'], 0, 10);
    $meta = '<span class="bc-cat">' . e($p['category']) . '</span> · <time datetime="' . e($p['published_at']) . '">' . bdate($p['published_at']) . '</time> · ' . $mins . ' мин. четене'
        . ($upd && strtotime($upd) > strtotime((string)$p['published_at'] . ' +7 days') ? ' · <span class="bp-upd">обновена на ' . bdate($upd) . '</span>' : '');
    // съдържание: от заглавията в статията (само когато са поне три)
    preg_match_all('/<h2 id="([^"]+)">(.*?)<\/h2>/s', $html, $hs, PREG_SET_ORDER);
    $toc = '';
    if (count($hs) >= 3) {
        $li = '';
        // в оформлението има <base href="/">, затова връзката трябва да носи и пътя на статията,
        // иначе „#раздел“ се разрешава спрямо началната страница
        $self = '/blog/' . rawurlencode((string)$p['slug']);
        foreach ($hs as $h) $li .= '<li><a href="' . $self . '#' . $h[1] . '">' . strip_tags($h[2]) . '</a></li>';
        $toc = '<nav class="bp-toc" aria-label="Съдържание на статията"><b>В статията</b><ol>' . $li . '</ol></nav>';
    }
    $ld = ['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => $p['title'], 'description' => $p['excerpt'], 'datePublished' => $p['published_at'], 'dateModified' => $upd ?: $p['published_at'],
        'mainEntityOfPage' => $url, 'wordCount' => $words, 'inLanguage' => 'bg', 'articleSection' => $p['category'],
        'author' => ['@type' => 'Organization', 'name' => 'Сметко', 'url' => SITE_URL], 'publisher' => ['@type' => 'Organization', 'name' => 'Сметко', 'logo' => ['@type' => 'ImageObject', 'url' => SITE_URL . '/assets/icons/icon-512.png']]];
    if ($p['image']) $ld['image'] = (str_starts_with($p['image'], 'http') ? '' : SITE_URL) . $p['image'];
    $crumbLd = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Начало', 'item' => SITE_URL . '/'],
        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Блог', 'item' => SITE_URL . '/blog/'],
        ['@type' => 'ListItem', 'position' => 3, 'name' => $p['title'], 'item' => $url]]];
    $body = '<article class="section"><div class="wrap prose blog-post"><div class="breadcrumbs dark"><a href="/">Начало</a> › <a href="blog/">Блог</a> › ' . e($p['category']) . '</div>' .
        '<p class="bp-meta">' . $meta . '</p><h1>' . ($p['image'] ? '' : '<span class="bp-emo">' . e($p['emoji']) . '</span> ') . e($p['title']) . '</h1>' .
        '<p class="bp-lead">' . e($p['excerpt']) . '</p>' . ($p['image'] ? '<img class="bp-cover" src="' . e($p['image']) . '" alt="">' : '') . $toc . '<div class="bp-body">' . $html . '</div>' .
        '<p class="bp-author">✍️ Написано от екипа на <a href="za-nas.html">Сметко</a> – математика като игра за 1.–4. клас.</p>' .
        '<div class="bp-cta"><div data-owl="cheer" class="bp-owl"></div><div><b>Опитайте Сметко безплатно</b><p>Мисии по учебника на детето, бързо смятане и класации – без реклами.</p><a class="btn btn-green" href="game.html">🎮 Играй сега</a></div></div>' .
        share_box($url, (string)$p['title']) . '</div></article>' .
        ($rel ? '<section class="section soft"><div class="wrap"><div class="section-head"><h2 class="lined">Още по темата</h2><p>Статиите, които най-много си приличат с тази.</p></div><div class="blog-grid">' . $rel . '</div></div></section>' : '');
    render($p['title'] . ' – Блог на Сметко', (string)$p['excerpt'], $url, $body,
        '<meta property="og:image:alt" content="' . e($p['title']) . ' – блогът на Сметко">'
        . '<meta property="article:published_time" content="' . e($p['published_at']) . '">'
        . '<meta property="article:modified_time" content="' . e($upd ?: $p['published_at']) . '">'
        . '<meta property="article:section" content="' . e($p['category']) . '">'
        . (FB_PAGE ? '<meta property="article:publisher" content="' . e(FB_PAGE) . '">' : '')
        . '<script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>'
        . '<script type="application/ld+json">' . json_encode($crumbLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>',
        200, 'article', $shareImg);
}

$cat = (string)($_GET['k'] ?? '');
$args = [today()];
$where = 'published = 1 AND published_at <= ?';
if (in_array($cat, BLOG_CATS, true)) { $where .= ' AND category = ?'; $args[] = $cat; }
$st = $pdo->prepare("SELECT * FROM posts WHERE $where ORDER BY published_at DESC, id DESC LIMIT 60"); $st->execute($args);
$posts = $st->fetchAll();
$used = $pdo->prepare('SELECT DISTINCT category FROM posts WHERE published = 1 AND published_at <= ?'); $used->execute([today()]);
$cats = '<a class="chip' . ($cat === '' ? ' on' : '') . '" href="blog/">Всички</a>';
foreach ($used->fetchAll(PDO::FETCH_COLUMN) as $c) $cats .= '<a class="chip' . ($cat === $c ? ' on' : '') . '" href="blog/?k=' . rawurlencode((string)$c) . '">' . e($c) . '</a>';

$h1 = $cat !== '' ? e($cat) : 'Блог за математиката в началното училище';
$lead = $cat !== '' ? 'Статии в рубриката „' . e($cat) . '“.'
    : 'Какво да правим, когато детето се запъне: обяснения стъпка по стъпка, планове за подготовка и игри с числа у дома. Пишем за 1.–4. клас, по учебната програма на МОН.';
$intro = $cat !== '' ? '' : '<section class="section"><div class="wrap narrow-wrap prose">'
    . '<p class="lead-dark">Всяка статия тук отговаря на въпрос, който сме чували от родител или учител. Ако търсите задачи, а не четиво, вижте <a href="testove-po-matematika.html">тестовете по теми</a>, '
    . '<a href="tablica-za-umnozhenie.html">таблицата за умножение</a> или <a href="nvo-4-klas-matematika.html">подготовката за НВО в 4. клас</a>.</p></div></section>';
$body = hero($h1, $lead, $cat !== '' ? '<a href="blog/">Блог</a> › ' . e($cat) : 'Блог') . $intro .
    '<section class="section"><div class="wrap"><div class="blog-cats">' . $cats . '</div>' .
    ($posts ? '<div class="blog-grid">' . implode('', array_map('card', $posts)) . '</div>' : '<p class="lead-dark" style="text-align:center">Скоро тук ще има статии.</p>') . '</div></section>';

$listLd = ['@context' => 'https://schema.org', '@type' => 'Blog', 'name' => 'Блог на Сметко', 'inLanguage' => 'bg',
    'url' => SITE_URL . '/blog/', 'publisher' => ['@type' => 'Organization', 'name' => 'Сметко', 'url' => SITE_URL],
    'blogPost' => array_map(fn($x) => ['@type' => 'BlogPosting', 'headline' => $x['title'], 'url' => SITE_URL . '/blog/' . $x['slug'],
        'datePublished' => $x['published_at'], 'description' => $x['excerpt']], array_slice($posts, 0, 20))];
$crumb = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => array_values(array_filter([
    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Начало', 'item' => SITE_URL . '/'],
    ['@type' => 'ListItem', 'position' => 2, 'name' => 'Блог', 'item' => SITE_URL . '/blog/'],
    $cat !== '' ? ['@type' => 'ListItem', 'position' => 3, 'name' => $cat, 'item' => SITE_URL . '/blog/?k=' . rawurlencode($cat)] : null]))];
$title = $cat !== '' ? $cat . ' – блог на Сметко' : 'Блог за математиката в 1.–4. клас | Сметко';
$desc = $cat !== '' ? 'Статии в рубриката „' . $cat . '“ от блога на Сметко: математика за 1.–4. клас, съвети за родители и учители.'
    : 'Съвети за родители и учители: как детето да обикне математиката, таблицата за умножение без сълзи, текстовите задачи, подготовката за НВО и игри с числа у дома.';
render($title, $desc, SITE_URL . '/blog/' . ($cat !== '' ? '?k=' . rawurlencode($cat) : ''), $body,
    '<script type="application/ld+json">' . json_encode($listLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>'
    . '<script type="application/ld+json">' . json_encode($crumb, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>');
