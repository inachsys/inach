<?php

declare(strict_types=1);

/* Front-page layouts + public pages for the themes addon. */

const FP_PAGES = ['bans' => '/bans.html', 'recent' => '/recent.html', 'sitemap' => '/sitemap.xml'];

function fp_root(): string { return dirname(__DIR__, 2); }
function fp_h(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function fp_dir(): string
{
    $d = fp_root() . '/storage/layouts';
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    return $d;
}

/** Settings: layout, pages on/off, announcement. */
function fp_conf(): array
{
    $c = json_decode((string) @file_get_contents(fp_dir() . '/_config.json'), true);
    $c = is_array($c) ? $c : [];
    return [
        'layout' => (string) ($c['layout'] ?? 'default'),
        'pages' => array_merge(['bans' => false, 'recent' => false, 'sitemap' => false], (array) ($c['pages'] ?? [])),
        'announcement' => (string) ($c['announcement'] ?? ''),
    ];
}

function fp_save_conf(array $c): void
{
    file_put_contents(fp_dir() . '/_config.json', json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** @return array<string, array{name:string, file:string, builtin:bool}> */
function fp_layouts(): array
{
    $out = [];
    foreach ([[__DIR__ . '/layouts', true], [fp_dir(), false]] as [$dir, $builtin]) {
        foreach (glob($dir . '/*.html') ?: [] as $f) {
            $id = basename($f, '.html');
            if (!preg_match('/^[a-z0-9_-]{1,40}$/', $id)) { continue; }
            $head = (string) @file_get_contents($f, false, null, 0, 400);
            $name = preg_match('/<!--\s*Layout:\s*([^\r\n]{1,60}?)\s*-->/i', $head, $m) ? $m[1] : ucfirst($id);
            $out[$id] = ['name' => $name, 'file' => $f, 'builtin' => $builtin];
        }
    }
    ksort($out);
    return $out;
}

function fp_config(): array
{
    static $c = null;
    return $c ??= require fp_root() . '/config.php';
}

function fp_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = fp_config()['db'];
        $pdo = new PDO((string) $c['dsn'], (string) $c['user'], (string) $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function fp_q(string $sql, array $args = []): array
{
    $st = fp_db()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/** Boards that are listed publicly (not unindexed / inactive). */
function fp_boards(): array
{
    static $b = null;
    if ($b !== null) { return $b; }
    $b = [];
    foreach (fp_q('SELECT board_uri, board_name, board_description, post_count, posts_per_hour, unique_ips, is_sfw, tags_json, settings_json FROM boards WHERE is_inactive = 0 ORDER BY post_count DESC, board_uri') as $r) {
        $s = json_decode((string) $r['settings_json'], true);
        if (is_array($s) && in_array('unindex', $s, true)) { continue; }
        $b[$r['board_uri']] = $r;
    }
    return $b;
}

function fp_in_boards(): string
{
    $uris = array_keys(fp_boards());
    return $uris === [] ? "''" : implode(',', array_map(static fn ($u) => fp_db()->quote((string) $u), $uris));
}

/** Escaped preview text, with :emotes: shown if the extras addon is on. */
function fp_preview(string $text, int $len = 140): string
{
    $t = fp_h(fp_snip($text, $len));
    return function_exists('extras_format_part') ? extras_format_part($t) : $t;
}

function fp_snip(string $text, int $len = 140): string
{
    $t = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('#\[/?[a-z]+(=[^\]]*)?\]#i', '', $text)));
    return mb_strlen($t) > $len ? mb_substr($t, 0, $len) . '…' : $t;
}

function fp_ago(string $dt): string
{
    $s = max(0, time() - (int) strtotime($dt . ' UTC'));
    foreach ([86400 => 'd', 3600 => 'h', 60 => 'm'] as $n => $u) {
        if ($s >= $n) { return intdiv($s, $n) . $u . ' ago'; }
    }
    return 'just now';
}

/* ---------- placeholder blocks ---------- */

function fp_block_boards(int $n): string
{
    $html = '<ul class="fpBoards">';
    foreach (array_slice(fp_boards(), 0, $n ?: 1000) as $u => $b) {
        $html .= '<li>' . fp_icon($u) . '<a href="/' . fp_h($u) . '/">/' . fp_h($u) . '/ - ' . fp_h($b['board_name']) . '</a></li>';
    }
    return $html . '</ul>';
}

function fp_block_board_links(int $n): string
{
    $l = [];
    foreach (array_slice(fp_boards(), 0, $n ?: 1000) as $u => $b) {
        $l[] = '<a href="/' . fp_h($u) . '/" title="' . fp_h($b['board_name']) . '">' . fp_h($u) . '</a>';
    }
    return $l === [] ? '' : '[ ' . implode(' / ', $l) . ' ]';
}

function fp_block_boards_table(int $n): string
{
    $html = '<table class="fpTable"><tr><th>Board</th><th>Title</th><th>PPH</th><th>Posts</th></tr>';
    foreach (array_slice(fp_boards(), 0, $n ?: 1000) as $u => $b) {
        $html .= '<tr><td><a href="/' . fp_h($u) . '/">/' . fp_h($u) . '/</a></td><td>' . fp_h($b['board_name'])
            . '<br><small>' . fp_h($b['board_description']) . '</small></td><td>' . (int) $b['posts_per_hour']
            . '</td><td>' . (int) $b['post_count'] . '</td></tr>';
    }
    return $html . '</table>';
}

function fp_recent_posts(int $n): array
{
    $in = fp_in_boards();
    return fp_q("SELECT * FROM (
        SELECT board_uri, thread_id, thread_id AS post_id, subject, name, message, created_at FROM threads WHERE trash = 0 AND board_uri IN ($in)
        UNION ALL
        SELECT board_uri, thread_id, post_id, subject, name, message, created_at FROM posts WHERE trash = 0 AND board_uri IN ($in)
    ) x ORDER BY created_at DESC, post_id DESC LIMIT " . max(1, min($n, 500)));
}

function fp_block_recent_posts(int $n): string
{
    $html = '<ul class="fpPosts">';
    foreach (fp_recent_posts($n ?: 10) as $p) {
        $url = '/' . $p['board_uri'] . '/res/' . $p['thread_id'] . '.html#' . $p['post_id'];
        $html .= '<li>' . fp_icon((string) $p['board_uri']) . '<a href="' . fp_h($url) . '">/' . fp_h($p['board_uri']) . '/ #' . (int) $p['post_id'] . '</a> '
            . '<small>' . fp_h(fp_ago((string) $p['created_at'])) . '</small><br>' . fp_preview((string) $p['message']) . '</li>';
    }
    return $html . '</ul>';
}

function fp_block_recent_images(int $n): string
{
    $in = fp_in_boards();
    $rows = fp_q("SELECT pf.board_uri, pf.thread_id, pf.post_id, pf.spoiler, f.thumb_path FROM post_files pf
        JOIN files f ON f.sha256 = pf.sha256
        JOIN threads t ON t.board_uri = pf.board_uri AND t.thread_id = pf.thread_id AND t.trash = 0
        WHERE f.mime LIKE 'image/%' AND pf.board_uri IN ($in) ORDER BY pf.id DESC LIMIT " . max(1, min($n ?: 12, 100)));
    $html = '<div class="fpImages">';
    foreach ($rows as $r) {
        $src = (int) $r['spoiler'] === 1 ? '/spoiler.png' : (string) $r['thumb_path'];
        $html .= '<a href="/' . fp_h($r['board_uri']) . '/res/' . (int) $r['thread_id'] . '.html#' . (int) $r['post_id'] . '">'
            . '<img src="' . fp_h($src) . '" loading="lazy" alt=""></a>';
    }
    return $html . '</div>';
}

function fp_block_recent_threads(int $n): string
{
    $in = fp_in_boards();
    $rows = fp_q("SELECT t.board_uri, t.thread_id, t.subject, t.message, t.post_count, t.file_count,
            (SELECT f.thumb_path FROM post_files pf JOIN files f ON f.sha256 = pf.sha256
             WHERE pf.board_uri = t.board_uri AND pf.post_id = t.thread_id ORDER BY pf.sort_order LIMIT 1) AS thumb
        FROM threads t WHERE t.trash = 0 AND t.board_uri IN ($in) ORDER BY t.last_bump DESC LIMIT " . max(1, min($n ?: 24, 200)));
    $html = '<div class="fpThreads">';
    foreach ($rows as $t) {
        $url = '/' . $t['board_uri'] . '/res/' . $t['thread_id'] . '.html';
        $html .= '<div class="fpThread"><a href="' . fp_h($url) . '">'
            . ($t['thumb'] ? '<img src="' . fp_h((string) $t['thumb']) . '" loading="lazy" alt="">' : '<div class="fpNoImg">no image</div>')
            . '</a><div><small>/' . fp_h($t['board_uri']) . '/ · R: ' . (int) $t['post_count'] . ' / F: ' . (int) $t['file_count'] . '</small></div>'
            . ($t['subject'] ? '<b>' . fp_h((string) $t['subject']) . '</b> ' : '') . fp_preview((string) $t['message'], 90) . '</div>';
    }
    return $html . '</div>';
}

function fp_block_stats(): string
{
    $b = fp_boards();
    $posts = array_sum(array_map(static fn ($x) => (int) $x['post_count'], $b));
    $pph = array_sum(array_map(static fn ($x) => (int) $x['posts_per_hour'], $b));
    $f = fp_q('SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM files')[0];
    return '<div class="fpStats">' . count($b) . ' boards · ' . $posts . ' posts · ' . $pph . ' posts in the last hour · '
        . (int) $f['c'] . ' files (' . number_format(((int) $f['s']) / 1048576, 1) . ' MB)</div>';
}

function fp_nav(): string
{
    $c = fp_conf();
    $l = ['/' => 'navLinkHome', '/boards.js' => 'navBoardList', '/overboard/' => 'navOverboard'];
    if ($c['pages']['recent']) { $l['/recent.html'] = 'navRecent'; }
    if ($c['pages']['bans']) { $l['/bans.html'] = 'navBans'; }
    $l['/.static/pages/posting.html'] = 'navPosting';
    $l['/account.js'] = 'linkAccount';
    $a = [];
    foreach ($l as $u => $id) { $a[] = '<a href="' . $u . '" class="coloredIcon" id="' . $id . '"></a>'; }
    return '<nav id="dynamicHeader"><span id="navLinkSpan"><span>[</span> ' . implode(' <span>/</span> ', $a)
        . ' <span>]</span></span><span id="navBoardsSpan"> </span><span id="navOptionsSpan"> </span></nav>';
}

function fp_footer(): string
{
    return '<div class="fpFooter"><a href="/.static/pages/globalRules.html">Rules</a> · <a href="/.static/pages/posting.html">Formatting help</a>'
        . ' · <a href="/addon.js?addon=extras&amp;action=emotes">Emotes</a> · <a href="/.static/pages/about.html">About</a></div>';
}

function fp_head(string $title): string
{
    $css = <<<'CSS'
<style>
body{padding-top:26px}
#navRecent:before{content:"\e03b"}#navRecent::after{content:'recent'}
#navBans:before{content:"\e017"}#navBans::after{content:'bans'}
#linkAccount:before{content:"\e0a5"}
.fpBox.innerPost{display:block;max-width:none;margin:0 0 1em;padding:.6em .8em;box-sizing:border-box}
.fpHead{font-size:1em;margin:0 0 .5em;padding:0 0 .3em;border-bottom:1px solid;border-bottom-color:inherit}
.fpBoards,.fpPosts{list-style:none;margin:0;padding:0}.fpBoards li{padding:2px 0}
.fpPosts{border-color:inherit}.fpPosts li{padding:.35em 0;border-bottom:1px solid;border-bottom-color:inherit;word-wrap:break-word}
.fpPosts li:last-child{border-bottom:none}
.fpImages{display:flex;flex-wrap:wrap;gap:6px}.fpImages img{width:120px;height:120px;object-fit:cover}
.fpThreads{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px}
.fpThread{text-align:center;font-size:.85em;word-wrap:break-word}.fpThread img{max-width:150px;max-height:150px}
.fpNoImg{height:80px;line-height:80px;opacity:.6}
.fpTable,.fpTable tbody,.fpTable tr{border-color:inherit}
.fpTable{border-collapse:collapse;width:100%}.fpTable td,.fpTable th{border:1px solid;border-color:inherit;padding:4px 8px;text-align:left}
.fpFooter,.fpStats{text-align:center;font-size:.85em;margin:1em 0}
.fpLogo{max-height:180px;max-width:90%}
.fpBox:empty{display:none}
.xEmote{height:28px;max-width:84px;vertical-align:middle}
.fpBIcon{width:20px;height:20px;vertical-align:middle;margin-right:.35em;border-radius:3px}
.fpDir{text-align:left}.fpDir .boardsCell:first-of-type hr{margin-top:.2em}
.fpDirMore{text-align:right;font-size:.85em;margin-top:.4em}
.fpDir{container-type:inline-size}@container (max-width:460px){.fpDir #divBoardsLegend,.fpDir .boardsCellStats{display:none}.fpDir .boardsCellHeader{flex:1 1 100%}}
.fpDir #legend,.fpDir .boardsCellStats{width:9.6em;white-space:nowrap}.fpDir .boardsCell{display:flex;flex-wrap:wrap;align-items:flex-start}.fpDir .boardsCell hr{flex:0 0 100%}.fpDir .boardsCellHeader{flex:1 1 0;min-width:0;width:auto;overflow-wrap:anywhere}.fpDir .boardsCellStats{flex:0 0 9.6em}.fpDir .cellComponent{display:inline-block;width:3.2em}
</style>
CSS;
    $out = '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . fp_h($title) . '</title><link rel="icon" href="/favicon.ico">'
        . '<link href="/.static/css/global.css" rel="stylesheet"><link href="/.static/css/index.css" rel="stylesheet">'
        . '<link href="/.static/css/watcher.css" rel="stylesheet"><link href="/.static/css/posting.css" rel="stylesheet"><link href="/.static/css/boards.css" rel="stylesheet">' . $css;
    return $out . (function_exists('themes_head_snippet') ? themes_head_snippet() : '');
}

/** Fills {{name}} / {{name:count}} placeholders in a layout. */
function fp_fill(string $tpl, array $extra = []): string
{
    $title = (string) (fp_config()['site_title'] ?? 'inach');
    $tpl = fp_featured_prune($tpl);
    // Hide boxes that only hold an empty announcement.
    if (trim(fp_conf()['announcement']) === '') { $tpl = (string) preg_replace('#<div class="fpBox"[^>]*>\s*(<h2>[^<]*</h2>)?\s*\{\{announcement\}\}\s*</div>#', '', $tpl); }
    // Boxes use the theme's post colors; box titles use its subject color.
    $tpl = (string) preg_replace('/class="fpBox(?=[\s"])/', 'class="fpBox innerPost', $tpl);
    $tpl = (string) preg_replace('#(<div class="fpBox innerPost"[^>]*>)\s*<h2>#', '$1<h2 class="fpHead labelSubject">', $tpl);
    $tpl = str_replace('{{nav}}', '<script src="/.static/js/themeLoader.js"></script>{{nav}}', $tpl);
    $tpl = (string) preg_replace('#</body>#i', '<script src="/.static/js/api.js"></script><script src="/.static/js/themes.js"></script>'
        . '<script src="/.static/js/draggable.js"></script><script src="/.static/js/watcher.js"></script>'
        . '<script src="/.static/js/favouriteBoards.js"></script></body>', $tpl, 1);
    return (string) preg_replace_callback('/\{\{\s*([a-z_]+)(?::(\d+))?\s*\}\}/', static function (array $m) use ($title, $extra): string {
        $n = isset($m[2]) ? (int) $m[2] : 0;
        if (array_key_exists($m[1], $extra)) { return (string) $extra[$m[1]]; }
        try {
            return match ($m[1]) {
                'head' => fp_head($title),
                'site_title' => fp_h($title),
                'logo' => '<img class="fpLogo logoImg" src="/.static/logo.png" alt="' . fp_h($title) . '">',
                'nav' => fp_nav(),
                'footer' => fp_footer(),
                'announcement' => fp_conf()['announcement'],
                'boards' => fp_block_boards_dir($n), 'boards_compact' => fp_block_boards($n),
                'board_links' => fp_block_board_links($n),
                'boards_table' => fp_block_boards_dir($n),
                'recent_posts' => fp_block_recent_posts($n),
                'recent_images' => fp_block_recent_images($n),
                'recent_threads' => fp_block_recent_threads($n),
                'stats' => fp_block_stats(),
                'featured' => fp_block_featured($n),
                default => $m[0],
            };
        } catch (Throwable $e) {
            return '<!-- ' . fp_h($m[1]) . ' failed -->';
        }
    }, $tpl);
}

function fp_render_layout(string $id): ?string
{
    $l = fp_layouts()[$id] ?? null;
    return $l === null ? null : fp_fill((string) file_get_contents($l['file']));
}

/** Wraps page content (bans, recent) in a simple themed page. */
function fp_page(string $title, string $body): string
{
    return '<!DOCTYPE html><html><head>{{head}}</head><body>{{nav}}<div style="width:90%;max-width:1100px;margin:1em auto">'
        . '<div style="text-align:center"><a href="/"><img class="fpLogo" style="max-height:90px" src="/.static/logo.png" alt=""></a>'
        . '<h1>' . fp_h($title) . '</h1></div>' . $body . '{{footer}}</div></body></html>';
}

function fp_page_bans(int $page): string
{
    $per = 100;
    $total = (int) fp_q('SELECT COUNT(*) c FROM bans WHERE expires_at > UTC_TIMESTAMP()')[0]['c'];
    $rows = fp_q('SELECT board_uri, reason, warning, appealed, denied, range_type, created_at, expires_at FROM bans
        WHERE expires_at > UTC_TIMESTAMP() ORDER BY created_at DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
    $body = '<div class="fpBox"><p>' . $total . ' active ban(s). IP addresses are never shown.</p>'
        . '<table class="fpTable"><tr><th>Board</th><th>Reason</th><th>Type</th><th>Issued</th><th>Expires</th><th>Appeal</th></tr>';
    foreach ($rows as $r) {
        $type = (int) $r['warning'] === 1 ? 'Warning' : ['Ban', 'Range ban (broad)', 'Range ban (narrow)'][(int) $r['range_type']] ?? 'Ban';
        $appeal = (int) $r['denied'] === 1 ? 'Denied' : ((int) $r['appealed'] === 1 ? 'Pending' : '-');
        $body .= '<tr><td>' . ($r['board_uri'] ? '/' . fp_h($r['board_uri']) . '/' : 'All boards') . '</td>'
            . '<td>' . ($r['reason'] !== '' ? fp_h($r['reason']) : '<i>no reason given</i>') . '</td><td>' . $type . '</td>'
            . '<td>' . fp_h($r['created_at']) . ' UTC</td><td>' . ((int) substr((string) $r['expires_at'], 0, 4) >= 2100 ? 'Never' : fp_h($r['expires_at']) . ' UTC') . '</td>'
            . '<td>' . $appeal . '</td></tr>';
    }
    if ($rows === []) { $body .= '<tr><td colspan="6">No active bans.</td></tr>'; }
    $body .= '</table>';
    $pages = max(1, (int) ceil($total / $per));
    if ($pages > 1) {
        $body .= '<p>Page: ';
        for ($i = 1; $i <= $pages; $i++) { $body .= $i === $page ? "<b>[$i]</b> " : '<a href="/bans.html?page=' . $i . '">[' . $i . ']</a> '; }
        $body .= '</p>';
    }
    return fp_fill(fp_page('Public ban list', $body . '</div>'));
}

function fp_page_recent(): string
{
    $body = '<div class="fpBox"><h2>Recent images</h2>{{recent_images:30}}</div><div class="fpBox"><h2>Recent posts</h2>{{recent_posts:50}}</div>';
    return fp_fill(fp_page('Recent activity', $body));
}

function fp_page_sitemap(): string
{
    $base = rtrim((string) (fp_config()['site_url'] ?? ''), '/');
    $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $x .= '<url><loc>' . fp_h($base . '/') . '</loc></url>' . "\n";
    foreach (fp_boards() as $u => $b) {
        $x .= '<url><loc>' . fp_h($base . '/' . $u . '/') . '</loc><changefreq>hourly</changefreq></url>' . "\n";
    }
    foreach (fp_q('SELECT board_uri, thread_id, last_bump FROM threads WHERE trash = 0 AND board_uri IN (' . fp_in_boards() . ') ORDER BY last_bump DESC LIMIT 5000') as $t) {
        $x .= '<url><loc>' . fp_h($base . '/' . $t['board_uri'] . '/res/' . $t['thread_id'] . '.html') . '</loc><lastmod>'
            . gmdate('Y-m-d', (int) strtotime($t['last_bump'] . ' UTC')) . '</lastmod></url>' . "\n";
    }
    return $x . '</urlset>';
}

/* ---------- admin section on the manage page ---------- */

function fp_manage_section(): string
{
    $c = fp_conf();
    $act = '/addon.js?addon=themes&amp;action=';
    $h = '<hr><h1>Front page</h1><h2>Layout</h2><form method="post" action="' . $act . 'front_save"><table>'
        . '<tr><th></th><th>Layout</th><th>Type</th><th></th></tr>'
        . '<tr><td><input type="radio" name="layout" value="default"' . ($c['layout'] === 'default' ? ' checked' : '') . '></td>'
        . '<td>Original</td><td>built-in</td><td>the stock front page</td></tr>';
    foreach (fp_layouts() as $id => $l) {
        $hid = fp_h($id);
        $h .= '<tr><td><input type="radio" name="layout" value="' . $hid . '"' . ($c['layout'] === $id ? ' checked' : '') . '></td>'
            . '<td>' . fp_h($l['name']) . ' <code>' . $hid . '</code></td><td>' . ($l['builtin'] ? 'built-in' : 'installed') . '</td><td>'
            . '<a href="' . $act . 'preview&amp;layout=' . $hid . '" target="_blank">preview</a> · '
            . '<a href="' . $act . 'layout_source&amp;layout=' . $hid . '">download</a></td></tr>';
    }
    $h .= '</table><h2>Announcement / news</h2><p><small>Shown where a layout has <code>{{announcement}}</code>. HTML is allowed.</small></p>'
        . '<textarea name="announcement" rows="5" cols="80">' . fp_h($c['announcement']) . '</textarea>'
        . '<h2>Extra pages</h2>';
    $desc = ['bans' => 'public ban list (no IPs shown)', 'recent' => 'recent posts and images from all boards', 'sitemap' => 'for search engines'];
    foreach (FP_PAGES as $name => $path) {
        $h .= '<label><input type="checkbox" name="pages[]" value="' . $name . '"' . (!empty($c['pages'][$name]) ? ' checked' : '') . '> '
            . '<a href="' . $path . '" target="_blank">' . $path . '</a> - ' . $desc[$name] . '</label><br>';
    }
    $h .= '<p><button type="submit">Save front page settings</button></p></form>';

    $h .= '<h2>Install a layout</h2><form method="post" enctype="multipart/form-data" action="' . $act . 'layout_upload">'
        . '<input type="file" name="file" accept=".html,text/html" required> ID (optional): <input name="id" pattern="[a-z0-9_-]{1,40}"> '
        . '<button type="submit">Install</button></form>';
    $installed = array_filter(fp_layouts(), static fn ($l) => !$l['builtin']);
    if ($installed !== []) {
        $h .= '<p>Installed layouts: ';
        foreach ($installed as $id => $l) {
            $h .= '<form class="inline" method="post" action="' . $act . 'layout_delete" onsubmit="return confirm(\'Delete layout ' . fp_h($id) . '?\')">'
                . '<input type="hidden" name="id" value="' . fp_h($id) . '"><button type="submit">Delete ' . fp_h($id) . '</button></form> ';
        }
        $h .= '</p>';
    }
    $h .= '<p><small>A layout is an .html file (max 256 KB). Start from a built-in one with "download". Put <code>&lt;!-- Layout: Name --&gt;</code> on the first line. '
        . 'Placeholders: <code>{{head}}</code> (required, inside &lt;head&gt;), <code>{{nav}}</code>, <code>{{logo}}</code>, <code>{{site_title}}</code>, '
        . '<code>{{announcement}}</code>, <code>{{boards}}</code>, <code>{{board_links}}</code>, <code>{{boards_table}}</code>, '
        . '<code>{{recent_posts:15}}</code>, <code>{{recent_images:12}}</code>, <code>{{recent_threads:24}}</code>, <code>{{featured:3}}</code> (threads stickied by admins), <code>{{stats}}</code>, <code>{{footer}}</code>. '
        . 'The number after <code>:</code> is how many items to show. Boxes: <code>&lt;div class="fpBox"&gt;&lt;h2&gt;Title&lt;/h2&gt;...&lt;/div&gt;</code>.</small></p>';
    return $h;
}

function fp_admin_routes(): array
{
    $guard = static fn (array $r): bool => themes_is_admin($r['user'] ?? null) && ($r['method'] ?? '') === 'POST';
    $deny = static fn (): array => themes_page('Not allowed', '<p>Only admins can do this. <a href="/login.html">Log in</a></p>');
    $html = static fn (string $b, int $s = 200): array => ['status' => $s, 'contentType' => 'text/html; charset=UTF-8', 'body' => $b];

    return [
        'front' => static function (array $r) use ($html): array {
            $out = fp_render_layout(fp_conf()['layout']);
            return $out === null ? $html('<p>Layout missing. <a href="/addon.js?addon=themes&amp;action=manage">Fix it</a></p>', 500) : $html($out);
        },
        'page' => static function (array $r) use ($html): array {
            $name = (string) ($r['get']['name'] ?? '');
            if (empty(fp_conf()['pages'][$name])) { return $html('Not found', 404); }
            if ($name === 'sitemap') { return ['status' => 200, 'contentType' => 'application/xml; charset=UTF-8', 'body' => fp_page_sitemap()]; }
            return $html($name === 'bans' ? fp_page_bans(max(1, (int) ($r['get']['page'] ?? 1))) : fp_page_recent());
        },
        'preview' => static function (array $r) use ($html, $deny): array {
            if (!themes_is_admin($r['user'] ?? null)) { return $deny(); }
            return $html(fp_render_layout((string) ($r['get']['layout'] ?? '')) ?? 'No such layout');
        },
        'layout_source' => static function (array $r) use ($deny): array {
            if (!themes_is_admin($r['user'] ?? null)) { return $deny(); }
            $id = (string) ($r['get']['layout'] ?? '');
            $l = fp_layouts()[$id] ?? null;
            if ($l === null) { return ['status' => 404, 'contentType' => 'text/plain', 'body' => 'Not found']; }
            header('Content-Disposition: attachment; filename="' . $id . '.html"');
            return ['status' => 200, 'contentType' => 'text/plain; charset=UTF-8', 'body' => (string) file_get_contents($l['file'])];
        },
        'front_save' => static function (array $r) use ($guard, $deny): array {
            if (!$guard($r)) { return $deny(); }
            $layout = (string) ($r['post']['layout'] ?? 'default');
            if ($layout !== 'default' && !isset(fp_layouts()[$layout])) { $layout = 'default'; }
            $pages = array_fill_keys(array_keys(FP_PAGES), false);
            foreach ((array) ($r['post']['pages'] ?? []) as $p) { if (isset($pages[$p])) { $pages[$p] = true; } }
            fp_save_conf(['layout' => $layout, 'pages' => $pages, 'announcement' => substr((string) ($r['post']['announcement'] ?? ''), 0, 20000)]);
            return themes_redirect('Front page settings saved.');
        },
        'layout_upload' => static function (array $r) use ($guard, $deny): array {
            if (!$guard($r)) { return $deny(); }
            $f = $_FILES['file'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name']) || (int) $f['size'] > 262144) {
                return themes_redirect('Layout upload failed (max 256 KB).');
            }
            $tpl = (string) file_get_contents((string) $f['tmp_name']);
            if (!mb_check_encoding($tpl, 'UTF-8') || !str_contains($tpl, '{{head}}')) {
                return themes_redirect('Not a valid layout: it must be UTF-8 HTML containing {{head}}.');
            }
            $id = strtolower(trim((string) ($r['post']['id'] ?? '')));
            if ($id === '') { $id = trim(substr(strtolower((string) preg_replace('/[^a-z0-9_-]+/i', '-', pathinfo((string) $f['name'], PATHINFO_FILENAME))), 0, 40), '-'); }
            if (!preg_match('/^[a-z0-9_-]{1,40}$/', $id) || $id === 'default') { return themes_redirect('Invalid layout ID.'); }
            file_put_contents(fp_dir() . '/' . $id . '.html', $tpl);
            return themes_redirect('Installed layout "' . $id . '". Select it under Front page > Layout and save.');
        },
        'layout_delete' => static function (array $r) use ($guard, $deny): array {
            if (!$guard($r)) { return $deny(); }
            $id = (string) ($r['post']['id'] ?? '');
            if (preg_match('/^[a-z0-9_-]{1,40}$/', $id)) {
                @unlink(fp_dir() . '/' . $id . '.html');
                $c = fp_conf();
                if ($c['layout'] === $id && !isset(fp_layouts()[$id])) { $c['layout'] = 'default'; fp_save_conf($c); }
            }
            return themes_redirect('Deleted layout "' . $id . '".');
        },
        'js' => static function (array $r): array {
            header('Cache-Control: no-cache');
            return ['status' => 200, 'contentType' => 'application/javascript; charset=UTF-8',
                'body' => 'document.write(' . json_encode(themes_head_snippet(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ');'];
        },
    ];
}

/** Adds addon links to /globalManagement.js for admins. */
function fp_admin_links(string $html): string
{
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($path !== '/globalManagement.js' || !str_contains($html, 'id="globalSettingsLink"') || str_contains($html, 'id="addonThemesLink"')) {
        return $html;
    }
    $links = '<a id="addonThemesLink" href="/addon.js?addon=themes&amp;action=manage">Themes &amp; front page layouts</a><br>';
    if (function_exists('extras_emotes')) {
        $links .= '<a id="addonEmotesLink" href="/addon.js?addon=extras&amp;action=emotes">Emotes</a><br>';
    }
    $pos = strpos($html, '<a href="/mediaManagement.js"');
    return $pos === false ? $html : substr($html, 0, $pos) . $links . substr($html, $pos);
}

/** Board list in the same markup as /boards.js (uses boards.css). */
function fp_block_boards_dir(int $n): string
{
    $html = '<div class="fpDir"><span id="divBoardsLegend"><span id="legend"><span id="labelPPH" class="cellComponent">PPH</span>'
        . '<span id="labelPosts" class="cellComponent">Posts</span><span id="labelUsers" class="cellComponent">Users</span></span></span>';
    foreach (array_slice(fp_boards(), 0, $n ?: 1000) as $u => $b) {
        $tags = json_decode((string) ($b['tags_json'] ?? ''), true);
        $tags = is_array($tags) ? implode(', ', array_map('strval', $tags)) : '';
        $html .= '<div class="boardsCell"><hr><span class="boardsCellHeader">' . fp_icon($u) . '<a class="linkBoard" href="/' . fp_h($u) . '/">/' . fp_h($u) . '/ - '
            . fp_h($b['board_name']) . '</a>' . ((int) $b['is_sfw'] === 1 ? ' <span class="indicatorSfw">*SFW*</span>' : '')
            . '<span class="divDescription">' . fp_h($b['board_description']) . '</span>'
            . '<span class="boardsCellTags">' . ($tags !== '' ? '<span class="labelTags">' . fp_h($tags) . '</span>' : '') . '</span></span>'
            . '<span class="boardsCellStats"><span class="labelPostsPerHour cellComponent">' . (int) $b['posts_per_hour'] . '</span>'
            . '<span class="labelPostCount cellComponent">' . (int) $b['post_count'] . '</span>'
            . '<span class="labelUniqueIps cellComponent">' . (int) $b['unique_ips'] . '</span></span></div>';
    }
    return $html . '</div><div class="fpDirMore"><a href="/boards.js">All boards &raquo;</a></div>';
}

/* ---------- featured posts: threads stickied by site admins ---------- */

/** Pinned threads whose latest pin was made by a site admin (newest first). */
function fp_featured_rows(int $n): array
{
    static $all = null;
    if ($all === null) {
        $in = fp_in_boards();
        $all = fp_q("SELECT t.board_uri, t.thread_id, t.subject, t.name, t.markdown, t.created_at, t.post_count, t.file_count,
                (SELECT f.thumb_path FROM post_files pf JOIN files f ON f.sha256 = pf.sha256
                 WHERE pf.board_uri = t.board_uri AND pf.post_id = t.thread_id ORDER BY pf.sort_order LIMIT 1) AS thumb,
                l.log_time AS featured_at
            FROM threads t
            JOIN staff_logs l ON l.id = (SELECT l2.id FROM staff_logs l2 WHERE l2.type = 'threadSettings' AND l2.board_uri = t.board_uri
                 AND l2.description LIKE CONCAT('% /', t.board_uri, '/', t.thread_id, ' settings (pin=1%') ORDER BY l2.id DESC LIMIT 1)
            JOIN users u ON u.login = l.user_login AND u.global_role <= 1
            WHERE t.pinned = 1 AND t.trash = 0 AND t.archived = 0 AND t.board_uri IN ($in)
            ORDER BY l.log_time DESC, l.id DESC LIMIT 50");
    }
    return array_slice($all, 0, max(1, $n));
}

/** Drops Featured boxes from a layout when nothing is featured. */
function fp_featured_prune(string $tpl): string
{
    if (!str_contains($tpl, '{{featured')) { return $tpl; }
    try { $none = fp_featured_rows(1) === []; } catch (Throwable $e) { $none = true; }
    return $none ? (string) preg_replace('#<div class="fpBox"[^>]*>\s*(<h2>[^<]*</h2>)?\s*\{\{featured(:\d+)?\}\}\s*</div>#', '', $tpl) : $tpl;
}

function fp_block_featured(int $n): string
{
    $rows = fp_featured_rows($n ?: 3);
    if ($rows === []) { return ''; }
    $boards = fp_boards();
    $html = '<style>.fpFeat{overflow:hidden;padding:.4em 0}.fpFeat+.fpFeat{border-top:1px solid;border-top-color:inherit}'
        . '.fpFeatOn{font-size:.85em;margin-bottom:.3em}.fpPin:after{font-family:Icons;content:"\e0a8";color:#A00}'
        . '.fpFeatImg{float:left;margin:0 .8em .4em 0}.fpFeatImg img{max-width:160px;max-height:160px}'
        . '.fpFeat .divMessage{max-height:18em;overflow:hidden;margin-top:.4em;word-wrap:break-word}'
        . '.fpFeatFoot{clear:both;font-size:.85em;padding-top:.3em}'
        . '.xRainbow{background:linear-gradient(90deg,#f00,#f80,#fd0,#0c0,#09f,#60f,#c0f);-webkit-background-clip:text;background-clip:text;color:transparent;font-weight:bold}'
        . '.xGlow{text-shadow:0 0 4px #0ff,0 0 8px #0ff,0 0 12px #0ff}</style>';
    foreach ($rows as $t) {
        $u = (string) $t['board_uri'];
        $url = '/' . $u . '/res/' . (int) $t['thread_id'] . '.html';
        $msg = (string) $t['markdown'];
        if (function_exists('extras_format_message')) { $msg = extras_format_message($msg); }
        $html .= '<div class="fpFeat"><div class="fpFeatOn"><span class="fpPin" title="Pinned"></span> ' . fp_icon($u) . '<a href="/' . fp_h($u) . '/">/' . fp_h($u) . '/ - '
            . fp_h((string) ($boards[$u]['board_name'] ?? '')) . '</a></div>'
            . ($t['thumb'] ? '<a class="fpFeatImg" href="' . fp_h($url) . '"><img src="' . fp_h((string) $t['thumb']) . '" alt=""></a>' : '')
            . '<div class="postInfo title">' . ($t['subject'] ? '<span class="labelSubject">' . fp_h((string) $t['subject']) . '</span> ' : '')
            . '<a class="linkName noEmailName">' . fp_h((string) $t['name']) . '</a> '
            . '<span class="labelCreated">' . fp_h(gmdate('m/d/Y (D) H:i:s', (int) strtotime($t['created_at'] . ' UTC'))) . '</span> '
            . '<a class="linkSelf" href="' . fp_h($url) . '">No.</a><a class="linkQuote" href="' . fp_h($url) . '">' . (int) $t['thread_id'] . '</a></div>'
            . '<div class="divMessage">' . $msg . '</div>'
            . '<div class="fpFeatFoot">R: ' . (int) $t['post_count'] . ' / F: ' . (int) $t['file_count']
            . ' &middot; <a href="' . fp_h($url) . '">Open thread &raquo;</a></div></div>';
    }
    return $html;
}

/* ---------- board icons (like Infinity Next's board_icon) ---------- */

function fp_icon_dir(): string
{
    $d = fp_root() . '/storage/board_icons';
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    return $d;
}

/** <img> for a board's icon, or '' when it has none. */
function fp_icon(string $uri): string
{
    $f = fp_icon_dir() . '/' . $uri . '.png';
    if (!preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $uri) || !is_file($f)) { return ''; }
    return '<img class="fpBIcon" src="/addon.js?addon=themes&amp;action=board_icon_img&amp;b=' . rawurlencode($uri) . '&amp;v=' . filemtime($f) . '" alt="">';
}

/** Adds the "Board icon" box to /boardManagement.js. */
function fp_icon_form(string $html): string
{
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $uri = (string) ($_GET['boardUri'] ?? '');
    if ($path !== '/boardManagement.js' || !preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $uri) || str_contains($html, 'id="boardIconForm"')) {
        return $html;
    }
    $pos = strpos($html, '<h3>Custom CSS</h3>');
    if ($pos === false) { return $html; }
    $msg = substr((string) ($_GET['iconMsg'] ?? ''), 0, 120);
    $cur = fp_icon($uri);
    $act = '/addon.js?addon=themes&amp;action=board_icon';
    $box = '<h3>Board icon</h3><p>Shown next to your board on the front page. Any PNG, GIF, JPG or WEBP up to 512 KB; it is cropped to a 64x64 square.</p>'
        . ($msg !== '' ? '<p><b>' . fp_h($msg) . '</b></p>' : '')
        . ($cur !== '' ? '<p>Current icon: ' . str_replace('class="fpBIcon"', 'style="width:64px;height:64px;vertical-align:middle"', $cur) . '</p>' : '<p>No icon yet.</p>')
        . '<form id="boardIconForm" action="' . $act . '" method="post" enctype="multipart/form-data">'
        . '<input type="hidden" name="boardUri" value="' . fp_h($uri) . '">'
        . '<label><input type="file" name="icon" accept="image/png,image/gif,image/jpeg,image/webp"></label> '
        . '<button type="submit">Upload icon</button></form>'
        . ($cur !== '' ? '<form action="' . $act . '" method="post"><input type="hidden" name="boardUri" value="' . fp_h($uri) . '">'
            . '<input type="hidden" name="delete" value="1"><button type="submit">Remove icon</button></form>' : '')
        . '<hr />';
    return substr($html, 0, $pos) . $box . substr($html, $pos);
}

function fp_icon_routes(): array
{
    $back = static function (string $uri, string $msg): array {
        header('Location: /boardManagement.js?boardUri=' . rawurlencode($uri) . '&iconMsg=' . rawurlencode($msg), true, 303);
        return ['status' => 303, 'contentType' => 'text/plain', 'body' => $msg];
    };
    return [
        'board_icon_img' => static function (array $r): array {
            $uri = (string) ($r['get']['b'] ?? '');
            $f = fp_icon_dir() . '/' . $uri . '.png';
            if (!preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $uri) || !is_file($f)) { return ['status' => 404, 'contentType' => 'text/plain', 'body' => 'Not found']; }
            header('Cache-Control: public, max-age=86400');
            header('X-Content-Type-Options: nosniff');
            return ['status' => 200, 'contentType' => 'image/png', 'body' => (string) file_get_contents($f)];
        },
        'board_icon' => static function (array $r) use ($back): array {
            $user = $r['user'] ?? null;
            $uri = (string) ($r['post']['boardUri'] ?? '');
            if (($r['method'] ?? '') !== 'POST' || $user === null || !preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $uri)) {
                return themes_page('Not allowed', '<p>Log in as the board owner. <a href="/login.html">Log in</a></p>');
            }
            $board = fp_q('SELECT owner FROM boards WHERE board_uri = ?', [$uri])[0] ?? null;
            if ($board === null) { return themes_page('Not found', '<p>No such board.</p>'); }
            if ((string) $board['owner'] !== (string) ($user['login'] ?? '') && !themes_is_admin($user)) {
                return $back($uri, 'Only the board owner or a site admin can change the icon.');
            }
            $dest = fp_icon_dir() . '/' . $uri . '.png';
            if (!empty($r['post']['delete'])) { @unlink($dest); return $back($uri, 'Icon removed.'); }
            $f = $_FILES['icon'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) { return $back($uri, 'Choose an image to upload.'); }
            if ((int) $f['size'] > 524288) { return $back($uri, 'Image too big (max 512 KB).'); }
            $info = @getimagesize((string) $f['tmp_name']);
            if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || $info[0] > 4096 || $info[1] > 4096) {
                return $back($uri, 'Not a PNG, GIF, JPG or WEBP image.');
            }
            $src = @imagecreatefromstring((string) file_get_contents((string) $f['tmp_name']));
            if (!$src) { return $back($uri, 'Could not read that image.'); }
            $side = min(imagesx($src), imagesy($src));
            $out = imagecreatetruecolor(64, 64);
            imagealphablending($out, false); imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            imagecopyresampled($out, $src, 0, 0, (int) ((imagesx($src) - $side) / 2), (int) ((imagesy($src) - $side) / 2), 64, 64, $side, $side);
            imagepng($out, $dest);
            return $back($uri, 'Icon saved.');
        },
    ];
}
