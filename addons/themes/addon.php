<?php

declare(strict_types=1);

/**
 * "themes" addon: installable site themes (like vichan stylesheets).
 *
 *  - Themes are CSS files in storage/themes/<id>.css
 *    First line may name it:  /* Theme: My Theme Name *\/
 *  - Admins install / delete / pick the site default at
 *      /addon.js?addon=themes&action=manage
 *  - Every visitor gets a "Theme" dropdown; their choice is saved in their browser.
 */

require_once __DIR__ . '/lib.php';

const THEMES_MAX_BYTES = 262144; // 256 KB per theme
const THEMES_BUILTIN = ['clear' => 'Clear (built-in)', 'cyber' => 'Cyberpunk (built-in)'];

function themes_dir(): string
{
    $dir = dirname(__DIR__, 2) . '/storage/themes';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/** @return array<string, string> id => label */
function themes_list(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    foreach (glob(themes_dir() . '/*.css') ?: [] as $path) {
        $id = basename($path, '.css');
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $id)) {
            continue;
        }
        $head = (string) @file_get_contents($path, false, null, 0, 300);
        $label = preg_match('#/\*\s*Theme:\s*([^*\r\n]{1,60})#i', $head, $m) ? trim($m[1]) : ucfirst($id);
        $cache[$id] = $label;
    }
    asort($cache, SORT_NATURAL | SORT_FLAG_CASE);
    return $cache;
}

/** Site default: '' (original look), 'b:<builtin>' or 'c:<installed id>'. */
function themes_default(): string
{
    $v = trim((string) @file_get_contents(themes_dir() . '/_default.txt'));
    if (str_starts_with($v, 'c:') && isset(themes_list()[substr($v, 2)])) {
        return $v;
    }
    if (str_starts_with($v, 'b:') && isset(THEMES_BUILTIN[substr($v, 2)])) {
        return $v;
    }
    return '';
}

function themes_css_url(string $id): string
{
    $path = themes_dir() . '/' . $id . '.css';
    $ver = is_file($path) ? (string) filemtime($path) : '0';
    return '/addon.js?addon=themes&action=css&id=' . rawurlencode($id) . '&v=' . $ver;
}

function themes_is_admin(?array $user): bool
{
    return $user !== null && (int) ($user['global_role'] ?? 99) <= 1;
}

function themes_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function themes_head_snippet(): string
{
    $opts = [['v' => '', 'l' => 'Site default'], ['v' => 'none', 'l' => 'Original']];
    foreach (THEMES_BUILTIN as $id => $label) {
        $opts[] = ['v' => 'b:' . $id, 'l' => $label];
    }
    $urls = [];
    foreach (themes_list() as $id => $label) {
        if ('c:' . $id !== themes_default()) { $opts[] = ['v' => 'c:' . $id, 'l' => $label]; }
        $urls['c:' . $id] = themes_css_url($id);
    }
    $def = themes_default();
    $defHref = isset($urls[$def]) ? ' href="' . themes_h($urls[$def]) . '"' : '';
    $flags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $jOpts = json_encode($opts, $flags);
    $jUrls = json_encode((object) $urls, $flags);
    $jDef = json_encode($def, $flags);

    return <<<HTML
<link id="xThemeCss" rel="stylesheet" type="text/css"{$defHref}>
<style>
#xThemeBox{position:fixed;right:8px;bottom:8px;z-index:9999;font-size:12px;padding:4px 6px;border-radius:4px;background:rgba(127,127,127,.25)}
#xThemeBox select,#xThemePick{font-size:12px}
</style>
<script>
(function(){
var O={$jOpts},U={$jUrls},D={$jDef};
function eff(c){return c===''?D:(c==='none'?'':c);}
function apply(c){
 var e=eff(c),l=document.getElementById('xThemeCss');
 try{
  if(e.indexOf('b:')===0){localStorage.selectedTheme=e.slice(2);delete localStorage.manualDefault;}
  else{delete localStorage.selectedTheme;}
 }catch(x){}
 if(l){if(U[e])l.href=U[e];else l.removeAttribute('href');}
 if(window.themeLoader&&document.body)themeLoader.load();
}
var cur='';try{cur=localStorage.xTheme||'';}catch(x){}
apply(cur);
function ui(){
 var s=document.createElement('select');s.id='xThemePick';s.title='Theme';
 O.forEach(function(o){var op=document.createElement('option');op.value=o.v;op.textContent=o.l;if(o.v===cur)op.selected=true;s.appendChild(op);});
 s.onchange=function(){cur=s.value;try{if(cur)localStorage.xTheme=cur;else delete localStorage.xTheme;}catch(x){}apply(cur);};
 var old=document.getElementById('themeSelector');
 if(old&&old.parentNode){old.parentNode.replaceChild(s,old);}
 else{var b=document.createElement('div');b.id='xThemeBox';b.appendChild(document.createTextNode('Theme: '));b.appendChild(s);document.body.appendChild(b);}
 apply(cur);
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',ui);else ui();
})();
</script>
HTML;
}

function themes_page(string $title, string $body): array
{
    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . themes_h($title) . '</title>'
        . '<style>body{font-family:sans-serif;margin:20px;max-width:900px}table{border-collapse:collapse}'
        . 'td,th{border:1px solid #8886;padding:6px 10px;text-align:left}.msg{padding:8px;margin:10px 0;border:1px solid #8886}'
        . 'form.inline{display:inline;margin:0}</style>'
        . '</head><body><p><a href="/">&larr; Home</a></p><h1>' . themes_h($title) . '</h1>' . $body . '</body></html>';
    return ['status' => 200, 'contentType' => 'text/html; charset=UTF-8', 'body' => $html];
}

function themes_manage_page(?array $user, string $message = ''): array
{
    if (!themes_is_admin($user)) {
        return themes_page('Themes', '<p>Only admins can manage themes. <a href="/login.html">Log in</a></p>');
    }
    $def = themes_default();
    $act = '/addon.js?addon=themes&amp;action=';
    $body = $message !== '' ? '<div class="msg">' . themes_h($message) . '</div>' : '';

    $body .= '<h2>Install a theme</h2>'
        . '<form method="post" enctype="multipart/form-data" action="' . $act . 'upload">'
        . '<input type="file" name="file" accept=".css,text/css" required> '
        . 'ID (optional): <input name="id" pattern="[a-z0-9_-]{1,40}" placeholder="from file name"> '
        . '<button type="submit">Install</button></form>'
        . '<p><small>A .css file up to 256 KB. Put <code>/* Theme: Display Name */</code> on the first line to name it. '
        . 'Installing with an existing ID replaces that theme. Use absolute URLs (starting with <code>/</code> or <code>https://</code>) for images and fonts.</small></p>';

    $body .= '<h2>Site default</h2><form method="post" action="' . $act . 'default">'
        . '<select name="theme"><option value="">Original</option>';
    foreach (THEMES_BUILTIN as $id => $label) {
        $v = 'b:' . $id;
        $body .= '<option value="' . $v . '"' . ($v === $def ? ' selected' : '') . '>' . themes_h($label) . '</option>';
    }
    foreach (themes_list() as $id => $label) {
        $v = 'c:' . $id;
        $body .= '<option value="' . themes_h($v) . '"' . ($v === $def ? ' selected' : '') . '>' . themes_h($label) . '</option>';
    }
    $body .= '</select> <button type="submit">Save</button></form>'
        . '<p><small>Visitors who haven\'t picked a theme see this one.</small></p>';

    $body .= '<h2>Installed themes</h2>';
    $list = themes_list();
    if ($list === []) {
        $body .= '<p>None installed yet.</p>';
    } else {
        $body .= '<table><tr><th>Name</th><th>ID</th><th>Size</th><th></th></tr>';
        foreach ($list as $id => $label) {
            $size = (int) @filesize(themes_dir() . '/' . $id . '.css');
            $hid = themes_h($id);
            $body .= '<tr><td>' . themes_h($label) . ('c:' . $id === $def ? ' <b>(default)</b>' : '') . '</td>'
                . '<td><code>' . $hid . '</code></td><td>' . number_format($size / 1024, 1) . ' KB</td><td>'
                . '<a href="' . themes_h(themes_css_url($id)) . '" target="_blank">view CSS</a> '
                . '<form class="inline" method="post" action="' . $act . 'delete" onsubmit="return confirm(\'Delete theme ' . $hid . '?\')">'
                . '<input type="hidden" name="id" value="' . $hid . '"><button type="submit">Delete</button></form>'
                . '</td></tr>';
        }
        $body .= '</table>';
    }
    return themes_page('Themes & front page', $body . fp_manage_section());
}

function themes_redirect(string $msg): array
{
    header('Location: /addon.js?addon=themes&action=manage&msg=' . rawurlencode($msg), true, 303);
    return ['status' => 303, 'contentType' => 'text/plain', 'body' => $msg];
}

return [
    'name' => 'themes',
    'version' => '1.0.0',

    'beforeRender' => static function (string $pageKey, string $html): string {
        $html = fp_admin_links($html);
        $html = fp_icon_form($html);
        $pos = stripos($html, '</head>');
        if ($pos === false) {
            return $html;
        }
        // Go before a board's own custom.css so board owners can still override the theme.
        if (preg_match('#<link\b[^>]*href="/[^"]*/custom\.css"[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $pos) {
            $pos = (int) $m[0][1];
        }
        return substr($html, 0, $pos) . themes_head_snippet() . substr($html, $pos);
    },

    'registerRoutes' => static function (array $config): array {
        return fp_icon_routes() + fp_admin_routes() + [
            'manage' => static function (array $r): array {
                $msg = substr((string) ($r['get']['msg'] ?? ''), 0, 200);
                return themes_manage_page($r['user'] ?? null, $msg);
            },

            'css' => static function (array $r): array {
                $id = (string) ($r['get']['id'] ?? '');
                if (!isset(themes_list()[$id])) {
                    return ['status' => 404, 'contentType' => 'text/css', 'body' => '/* theme not found */'];
                }
                header('Cache-Control: public, max-age=604800');
                header('X-Content-Type-Options: nosniff');
                return ['status' => 200, 'contentType' => 'text/css; charset=UTF-8', 'body' => (string) file_get_contents(themes_dir() . '/' . $id . '.css')];
            },

            'list' => static function (array $r): array {
                return ['status' => 200, 'contentType' => 'application/json', 'body' => (string) json_encode(['default' => themes_default(), 'themes' => themes_list()])];
            },

            'upload' => static function (array $r): array {
                $user = $r['user'] ?? null;
                if (!themes_is_admin($user) || ($r['method'] ?? '') !== 'POST') {
                    return themes_manage_page($user);
                }
                $f = $_FILES['file'] ?? null;
                if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                    return themes_manage_page($user, 'Upload failed.');
                }
                if ((int) $f['size'] > THEMES_MAX_BYTES) {
                    return themes_manage_page($user, 'File too big (max 256 KB).');
                }
                $css = (string) file_get_contents((string) $f['tmp_name']);
                if (!mb_check_encoding($css, 'UTF-8') || str_contains($css, "\0") || preg_match('#</?\s*(style|script)#i', $css)) {
                    return themes_manage_page($user, 'That does not look like a plain CSS file.');
                }
                $id = strtolower(trim((string) ($r['post']['id'] ?? '')));
                if ($id === '') {
                    $id = strtolower((string) preg_replace('/[^a-z0-9_-]+/i', '-', pathinfo((string) $f['name'], PATHINFO_FILENAME)));
                    $id = trim(substr($id, 0, 40), '-');
                }
                if (!preg_match('/^[a-z0-9_-]{1,40}$/', $id)) {
                    return themes_manage_page($user, 'Invalid ID. Use 1-40 lowercase letters, numbers, - or _.');
                }
                if (file_put_contents(themes_dir() . '/' . $id . '.css', $css) === false) {
                    return themes_manage_page($user, 'Could not save. Check that storage/themes is writable.');
                }
                return themes_redirect('Installed theme "' . $id . '".');
            },

            'delete' => static function (array $r): array {
                $user = $r['user'] ?? null;
                if (!themes_is_admin($user) || ($r['method'] ?? '') !== 'POST') {
                    return themes_manage_page($user);
                }
                $id = (string) ($r['post']['id'] ?? '');
                if (preg_match('/^[a-z0-9_-]{1,40}$/', $id)) {
                    @unlink(themes_dir() . '/' . $id . '.css');
                }
                return themes_redirect('Deleted theme "' . $id . '".');
            },

            'default' => static function (array $r): array {
                $user = $r['user'] ?? null;
                if (!themes_is_admin($user) || ($r['method'] ?? '') !== 'POST') {
                    return themes_manage_page($user);
                }
                $v = (string) ($r['post']['theme'] ?? '');
                $ok = $v === ''
                    || (str_starts_with($v, 'b:') && isset(THEMES_BUILTIN[substr($v, 2)]))
                    || (str_starts_with($v, 'c:') && isset(themes_list()[substr($v, 2)]));
                if (!$ok) {
                    return themes_manage_page($user, 'Unknown theme.');
                }
                file_put_contents(themes_dir() . '/_default.txt', $v);
                return themes_redirect('Site default saved.');
            },
        ];
    },
];
