<?php

declare(strict_types=1);

/**
 * "extras" addon: custom emotes + extra post formatting.
 *
 * Emotes:  admins upload images at /addon.js?addon=extras&action=emotes
 *          posts show them by typing :name:
 * Format:  [b] [i] [u] [s] [color=red] [big] [small] [center] [rainbow] [glow]
 *          (on top of the built-in '''bold''' ''italic'' ==red== ~~strike~~ etc.)
 */

const EXTRAS_EMOTE_MAX_BYTES = 1048576; // 1 MB
const EXTRAS_EMOTE_MAX_DIM = 512;
const EXTRAS_EMOTE_TYPES = [
    IMAGETYPE_PNG => ['png', 'image/png'],
    IMAGETYPE_GIF => ['gif', 'image/gif'],
    IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
    IMAGETYPE_WEBP => ['webp', 'image/webp'],
];
const EXTRAS_NAMED_COLORS = [
    'red', 'orange', 'yellow', 'green', 'blue', 'purple', 'pink', 'white', 'black',
    'gray', 'grey', 'cyan', 'magenta', 'lime', 'gold', 'brown', 'teal', 'navy', 'maroon',
];

function extras_emote_dir(): string
{
    $dir = dirname(__DIR__, 2) . '/storage/emotes';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/** @return array<string, string> name => file name */
function extras_emotes(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    foreach (glob(extras_emote_dir() . '/*.{png,gif,jpg,webp}', GLOB_BRACE) ?: [] as $path) {
        $file = basename($path);
        $name = pathinfo($file, PATHINFO_FILENAME);
        if (preg_match('/^[a-z0-9_]{2,32}$/', $name)) {
            $cache[$name] = $file;
        }
    }
    ksort($cache);
    return $cache;
}

function extras_emote_url(string $name): string
{
    return '/addon.js?addon=extras&action=img&name=' . rawurlencode($name);
}

function extras_is_admin(?array $user): bool
{
    return $user !== null && (int) ($user['global_role'] ?? 99) <= 1;
}

function extras_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Formats the text parts of an already-escaped post message. */
function extras_format_message(string $html): string
{
    // Keep [code] blocks untouched.
    $parts = preg_split('#(<code>.*?</code>)#s', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
    foreach ($parts as $i => $part) {
        if (str_starts_with($part, '<code>')) {
            continue;
        }
        $parts[$i] = extras_format_part($part);
    }
    return implode('', $parts);
}

function extras_format_part(string $html): string
{
    $simple = [
        'b' => ['<strong>', '</strong>'],
        'i' => ['<em>', '</em>'],
        'u' => ['<u>', '</u>'],
        's' => ['<s>', '</s>'],
        'big' => ['<span style="font-size:1.5em">', '</span>'],
        'small' => ['<span style="font-size:0.8em">', '</span>'],
        'center' => ['<span style="display:block;text-align:center">', '</span>'],
        'rainbow' => ['<span class="xRainbow">', '</span>'],
        'glow' => ['<span class="xGlow">', '</span>'],
    ];
    // Several passes so nested tags like [b][i]x[/i][/b] work.
    for ($pass = 0; $pass < 3; $pass++) {
        foreach ($simple as $tag => [$open, $close]) {
            $html = preg_replace(
                '#\[' . $tag . '\]((?:(?!\[/?' . $tag . '\]).)+?)\[/' . $tag . '\]#is',
                $open . '$1' . $close,
                $html
            ) ?? $html;
        }
        $html = preg_replace_callback(
            '#\[color=(\#[0-9a-fA-F]{3}|\#[0-9a-fA-F]{6}|[a-zA-Z]{3,10})\]((?:(?!\[/?color).)+?)\[/color\]#is',
            static function (array $m): string {
                $c = strtolower($m[1]);
                if ($c[0] !== '#' && !in_array($c, EXTRAS_NAMED_COLORS, true)) {
                    return $m[0];
                }
                return '<span style="color:' . $c . '">' . $m[2] . '</span>';
            },
            $html
        ) ?? $html;
    }

    // Emotes: only in text, never inside tags/attributes.
    $emotes = extras_emotes();
    if ($emotes !== []) {
        $chunks = preg_split('#(<[^>]*>)#', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($chunks as $i => $chunk) {
            if ($chunk === '' || $chunk[0] === '<') {
                continue;
            }
            $chunks[$i] = preg_replace_callback(
                '/:([a-z0-9_]{2,32}):/',
                static function (array $m) use ($emotes): string {
                    if (!isset($emotes[$m[1]])) {
                        return $m[0];
                    }
                    $n = extras_h($m[1]);
                    return '<img class="xEmote" src="' . extras_h(extras_emote_url($m[1]))
                        . '" alt=":' . $n . ':" title=":' . $n . ':">';
                },
                $chunk
            ) ?? $chunk;
        }
        $html = implode('', $chunks);
    }
    return $html;
}

function extras_head_snippet(): string
{
    $map = [];
    foreach (array_keys(extras_emotes()) as $name) {
        $map[$name] = extras_emote_url($name);
    }
    $json = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    return <<<HTML
<style>
.xEmote{height:32px;max-width:96px;vertical-align:middle}
.xRainbow{background:linear-gradient(90deg,#f00,#f80,#fd0,#0c0,#09f,#60f,#c0f);-webkit-background-clip:text;background-clip:text;color:transparent;font-weight:bold}
.xGlow{text-shadow:0 0 4px #0ff,0 0 8px #0ff,0 0 12px #0ff}
</style>
<script>
(function(){
var E={$json};
var C=['red','orange','yellow','green','blue','purple','pink','white','black','gray','grey','cyan','magenta','lime','gold','brown','teal','navy','maroon'];
var S={b:['<strong>','</strong>'],i:['<em>','</em>'],u:['<u>','</u>'],s:['<s>','</s>'],big:['<span style="font-size:1.5em">','</span>'],small:['<span style="font-size:0.8em">','</span>'],center:['<span style="display:block;text-align:center">','</span>'],rainbow:['<span class="xRainbow">','</span>'],glow:['<span class="xGlow">','</span>']};
function part(h){
 for(var p=0;p<3;p++){
  for(var t in S){h=h.replace(new RegExp('\\\\['+t+'\\\\]((?:(?!\\\\[/?'+t+'\\\\])[\\\\s\\\\S])+?)\\\\[/'+t+'\\\\]','gi'),S[t][0]+'$1'+S[t][1]);}
  h=h.replace(/\[color=(#[0-9a-fA-F]{3}|#[0-9a-fA-F]{6}|[a-zA-Z]{3,10})\]((?:(?!\[\/?color)[\s\S])+?)\[\/color\]/gi,function(m,c,x){c=c.toLowerCase();if(c[0]!=='#'&&C.indexOf(c)<0)return m;return '<span style="color:'+c+'">'+x+'</span>';});
 }
 return h.split(/(<[^>]*>)/).map(function(s){
  if(!s||s[0]==='<')return s;
  return s.replace(/:([a-z0-9_]{2,32}):/g,function(m,n){return E.hasOwnProperty(n)?'<img class="xEmote" src="'+E[n]+'" alt=":'+n+':" title=":'+n+':">':m;});
 }).join('');
}
function fmt(el){
 if(el.getAttribute('data-x'))return;
 el.setAttribute('data-x','1');
 var h=el.innerHTML;
 var out=h.split(/(<code>[\s\S]*?<\/code>)/).map(function(s){return s.indexOf('<code>')===0?s:part(s);}).join('');
 if(out!==h)el.innerHTML=out;
}
function scan(root){
 if(!root.querySelectorAll)return;
 if(root.classList&&root.classList.contains('divMessage'))fmt(root);
 var l=root.querySelectorAll('.divMessage');for(var i=0;i<l.length;i++)fmt(l[i]);
}
function start(){
 scan(document);
 new MutationObserver(function(ms){ms.forEach(function(m){m.addedNodes.forEach(scan);});}).observe(document.body,{childList:true,subtree:true});
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
})();
</script>
HTML;
}

function extras_page(string $title, string $body): array
{
    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . extras_h($title) . '</title>'
        . '<link rel="stylesheet" href="/.static/css/global.css">'
        . '<style>body{font-family:sans-serif;margin:20px}.grid{display:flex;flex-wrap:wrap;gap:12px}'
        . '.cell{border:1px solid #8884;padding:8px;text-align:center;min-width:110px}'
        . '.cell img{height:48px;max-width:120px;display:block;margin:0 auto 6px}'
        . 'form.inline{display:inline}.msg{padding:8px;margin:10px 0;border:1px solid #8886}</style>'
        . '</head><body><p><a href="/">&larr; Home</a></p><h1>' . extras_h($title) . '</h1>' . $body . '</body></html>';
    return ['status' => 200, 'contentType' => 'text/html; charset=UTF-8', 'body' => $html];
}

function extras_emotes_page(?array $user, string $message = ''): array
{
    $isAdmin = extras_is_admin($user);
    $body = $message !== '' ? '<div class="msg">' . extras_h($message) . '</div>' : '';

    if ($isAdmin) {
        $body .= '<h2>Upload emote</h2>'
            . '<form method="post" enctype="multipart/form-data" action="/addon.js?addon=extras&amp;action=upload">'
            . 'Name: <input name="name" required pattern="[a-z0-9_]{2,32}" placeholder="e.g. pepe_happy"> '
            . '<input type="file" name="file" accept="image/png,image/gif,image/jpeg,image/webp" required> '
            . '<button type="submit">Upload</button></form>'
            . '<p><small>Name: 2-32 characters, lowercase letters, numbers and _. '
            . 'PNG, GIF, JPG or WEBP, up to 1 MB and ' . EXTRAS_EMOTE_MAX_DIM . 'x' . EXTRAS_EMOTE_MAX_DIM
            . ' px. Uploading an existing name replaces it.</small></p>';
    }

    $emotes = extras_emotes();
    $body .= '<h2>Emotes (' . count($emotes) . ')</h2><p>Type the code in a post, e.g. <code>:name:</code></p><div class="grid">';
    foreach ($emotes as $name => $file) {
        $n = extras_h($name);
        $body .= '<div class="cell"><img src="' . extras_h(extras_emote_url($name)) . '" alt=":' . $n . ':">'
            . '<code>:' . $n . ':</code>';
        if ($isAdmin) {
            $body .= '<br><form class="inline" method="post" action="/addon.js?addon=extras&amp;action=delete"'
                . ' onsubmit="return confirm(\'Delete :' . $n . ':?\')">'
                . '<input type="hidden" name="name" value="' . $n . '"><button type="submit">Delete</button></form>';
        }
        $body .= '</div>';
    }
    if ($emotes === []) {
        $body .= '<p>No emotes yet.</p>';
    }
    $body .= '</div>';

    $body .= '<h2>Formatting</h2><table border="1" cellpadding="4">'
        . '<tr><th>Type</th><th>Result</th></tr>'
        . '<tr><td><code>[b]text[/b]</code> or <code>\'\'\'text\'\'\'</code></td><td>bold</td></tr>'
        . '<tr><td><code>[i]text[/i]</code> or <code>\'\'text\'\'</code></td><td>italic</td></tr>'
        . '<tr><td><code>[u]text[/u]</code> or <code>__text__</code></td><td>underline</td></tr>'
        . '<tr><td><code>[s]text[/s]</code> or <code>~~text~~</code></td><td>strikethrough</td></tr>'
        . '<tr><td><code>[color=blue]text[/color]</code> or <code>[color=#ff8800]text[/color]</code></td><td>colored text</td></tr>'
        . '<tr><td><code>[big]text[/big]</code> / <code>[small]text[/small]</code></td><td>bigger / smaller text</td></tr>'
        . '<tr><td><code>[center]text[/center]</code></td><td>centered</td></tr>'
        . '<tr><td><code>[rainbow]text[/rainbow]</code></td><td>rainbow text</td></tr>'
        . '<tr><td><code>[glow]text[/glow]</code></td><td>glowing text</td></tr>'
        . '<tr><td><code>==text==</code></td><td>red text</td></tr>'
        . '<tr><td><code>&gt;text</code></td><td>greentext</td></tr>'
        . '<tr><td><code>[spoiler]text[/spoiler]</code> or <code>**text**</code></td><td>spoiler</td></tr>'
        . '<tr><td><code>[code]text[/code]</code></td><td>code block</td></tr>'
        . '<tr><td><code>[aa]text[/aa]</code></td><td>ASCII art</td></tr>'
        . '</table>';

    return extras_page('Emotes & formatting', $body);
}

require_once __DIR__ . '/sage.php';

require_once __DIR__ . '/oekaki.php';

return [
    'name' => 'extras',
    'version' => '1.0.0',

    'beforeRender' => static function (string $pageKey, string $html): string {
        $html = extras_oekaki($html);
        $html = extras_sage($html);
        if (!str_contains($html, 'divMessage') || !str_contains($html, '</head>')) {
            return $html;
        }
        $html = preg_replace_callback(
            '#(<div\b[^>]*\bclass="divMessage"[^>]*)(>)(.*?)(</div>)#s',
            static fn (array $m): string => $m[1] . ' data-x="1"' . $m[2] . extras_format_message($m[3]) . $m[4],
            $html
        ) ?? $html;
        $pos = strripos($html, '</head>');
        return substr($html, 0, $pos) . extras_head_snippet() . substr($html, $pos);
    },

    'registerRoutes' => static function (array $config): array {
        return [
            'emotes' => static fn (array $r): array => extras_emotes_page($r['user'] ?? null),

            'img' => static function (array $r): array {
                $name = (string) ($r['get']['name'] ?? '');
                $emotes = extras_emotes();
                if (!isset($emotes[$name])) {
                    return ['status' => 404, 'contentType' => 'text/plain', 'body' => 'Not found'];
                }
                $file = $emotes[$name];
                $ext = pathinfo($file, PATHINFO_EXTENSION);
                $mime = ['png' => 'image/png', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$ext];
                header('Cache-Control: public, max-age=86400');
                header('X-Content-Type-Options: nosniff');
                return ['status' => 200, 'contentType' => $mime, 'body' => (string) file_get_contents(extras_emote_dir() . '/' . $file)];
            },

            'upload' => static function (array $r): array {
                $user = $r['user'] ?? null;
                if (!extras_is_admin($user)) {
                    return extras_page('Not allowed', '<p>Only admins can upload emotes. <a href="/login.html">Log in</a></p>');
                }
                if (($r['method'] ?? '') !== 'POST') {
                    return extras_emotes_page($user);
                }
                $name = strtolower(trim((string) ($r['post']['name'] ?? '')));
                if (!preg_match('/^[a-z0-9_]{2,32}$/', $name)) {
                    return extras_emotes_page($user, 'Invalid name. Use 2-32 lowercase letters, numbers or _.');
                }
                $f = $_FILES['file'] ?? null;
                if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                    return extras_emotes_page($user, 'Upload failed. Check the file size (max 1 MB).');
                }
                if ((int) $f['size'] > EXTRAS_EMOTE_MAX_BYTES) {
                    return extras_emotes_page($user, 'File too big (max 1 MB).');
                }
                $info = @getimagesize((string) $f['tmp_name']);
                if ($info === false || !isset(EXTRAS_EMOTE_TYPES[$info[2]])) {
                    return extras_emotes_page($user, 'Not a PNG, GIF, JPG or WEBP image.');
                }
                if ($info[0] > EXTRAS_EMOTE_MAX_DIM || $info[1] > EXTRAS_EMOTE_MAX_DIM) {
                    return extras_emotes_page($user, 'Image too large (max ' . EXTRAS_EMOTE_MAX_DIM . 'x' . EXTRAS_EMOTE_MAX_DIM . ' px).');
                }
                $dir = extras_emote_dir();
                foreach (glob($dir . '/' . $name . '.*') ?: [] as $old) {
                    @unlink($old);
                }
                $dest = $dir . '/' . $name . '.' . EXTRAS_EMOTE_TYPES[$info[2]][0];
                if (!move_uploaded_file((string) $f['tmp_name'], $dest)) {
                    return extras_emotes_page($user, 'Could not save the file. Check that storage/emotes is writable.');
                }
                @chmod($dest, 0644);
                header('Location: /addon.js?addon=extras&action=emotes&ok=' . rawurlencode($name), true, 303);
                return ['status' => 303, 'contentType' => 'text/plain', 'body' => 'Uploaded'];
            },

            'delete' => static function (array $r): array {
                $user = $r['user'] ?? null;
                if (!extras_is_admin($user) || ($r['method'] ?? '') !== 'POST') {
                    return extras_page('Not allowed', '<p>Only admins can delete emotes.</p>');
                }
                $name = (string) ($r['post']['name'] ?? '');
                if (preg_match('/^[a-z0-9_]{2,32}$/', $name)) {
                    foreach (glob(extras_emote_dir() . '/' . $name . '.*') ?: [] as $old) {
                        @unlink($old);
                    }
                }
                header('Location: /addon.js?addon=extras&action=emotes', true, 303);
                return ['status' => 303, 'contentType' => 'text/plain', 'body' => 'Deleted'];
            },
        ];
    },
];
