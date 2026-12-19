<?php

declare(strict_types=1);

namespace LynxChan;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Unmodified frontend HTML template loader & DOM manipulator.
 * Reads frontend/templateSettings.json (including LynxChan 2.x "optional" partials)
 * and mirrors src/be/engine/domManipulator/ + src/be/engine/templateHandler.js.
 */
final class DomManipulator
{
    /** @var array<string, mixed> */
    private array $templateMap = [];
    /** @var array<string, string> */
    private array $optionalContent = [];
    private string $templatesRoot;
    private string $frontendDir;

    public function __construct(string $frontendDir)
    {
        $this->frontendDir = rtrim($frontendDir, '/');
        $this->templatesRoot = $this->frontendDir . '/templates';
        $settingsFile = $this->frontendDir . '/templateSettings.json';

        if (!is_file($settingsFile)) {
            throw new \RuntimeException('Missing frontend/templateSettings.json at ' . $settingsFile);
        }

        $decoded = json_decode((string) file_get_contents($settingsFile), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Invalid JSON in frontend/templateSettings.json');
        }
        $this->templateMap = $decoded;

        // Auto-load standard LynxChan 2.x content partials (Penumbra, etc.) when present
        $defaultPartials = [
            'dynamicHeader' => 'content/header.html',
            'postingTable' => 'content/postingForm.html',
            'actionsForm' => 'content/actionsForm.html',
            'footer' => 'content/footer.html',
        ];
        foreach ($defaultPartials as $elementId => $relPath) {
            $fullPath = $this->templatesRoot . '/' . $relPath;
            if (is_file($fullPath)) {
                $this->optionalContent[$elementId] = (string) file_get_contents($fullPath);
            }
        }

        // Preload LynxChan 2.x "optional" partials (e.g. dynamicHeader, postingTable, actionsForm, footer)
        if (isset($decoded['optional']) && is_array($decoded['optional'])) {
            foreach ($decoded['optional'] as $elementId => $relPath) {
                if (!is_string($elementId) || !is_string($relPath)) {
                    continue;
                }
                $cleanRel = ltrim($relPath, '/');
                $candidates = [
                    $this->templatesRoot . '/' . $cleanRel,
                    $this->frontendDir . '/' . $cleanRel,
                ];
                foreach ($candidates as $fullPath) {
                    if (is_file($fullPath)) {
                        $this->optionalContent[$elementId] = (string) file_get_contents($fullPath);
                        break;
                    }
                }
            }
        }
    }

    public function getTemplatePath(string $key): string
    {
        if (!isset($this->templateMap[$key]) || !is_string($this->templateMap[$key])) {
            throw new \RuntimeException('Template key not found in templateSettings.json: ' . $key);
        }
        return $this->templatesRoot . '/' . ltrim($this->templateMap[$key], '/');
    }

    public function loadPage(string $key): DOMDocument
    {
        $path = $this->getTemplatePath($key);
        if (!is_file($path)) {
            throw new \RuntimeException('Template file missing: ' . $path);
        }
        $html = (string) file_get_contents($path);
        $dom = $this->parseHtmlDocument($html);

        // Inject templateSettings.json "optional" partials into matching #id elements (up to 2 passes for nested partials)
        $injectedIds = [];
        for ($pass = 0; $pass < 2 && $this->optionalContent !== []; $pass++) {
            $injectedAny = false;
            foreach ($this->optionalContent as $elementId => $partialHtml) {
                if (isset($injectedIds[$elementId])) {
                    continue;
                }
                $target = $this->byId($dom, $elementId);
                if ($target !== null) {
                    $this->setHtml($target, $partialHtml);
                    $injectedIds[$elementId] = true;
                    $injectedAny = true;
                }
            }
            if (!$injectedAny) {
                break;
            }
        }

        return $dom;
    }

    public function loadCellHtml(string $key): string
    {
        $path = $this->getTemplatePath($key);
        if (!is_file($path)) {
            throw new \RuntimeException('Cell template file missing: ' . $path);
        }
        $html = (string) file_get_contents($path);
        // Normalize malformed self-closing div tags present in Placeholder templates (e.g. <div class="divMessage" /></div>)
        return preg_replace('/<div([^>]*?)\s*\/>\s*<\/div>/i', '<div$1></div>', $html) ?? $html;
    }

    public function parseHtmlDocument(string $html): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $dom;
    }

    public function savePage(DOMDocument $dom): string
    {
        // Remove the UTF-8 XML processing instruction injected during parse
        foreach ($dom->childNodes as $child) {
            if ($child->nodeType === XML_PI_NODE) {
                $dom->removeChild($child);
                break;
            }
        }
        $html = (string) $dom->saveHTML();
        if (!str_starts_with(ltrim($html), '<!DOCTYPE')) {
            $html = "<!DOCTYPE html>\n" . $html;
        }
        return $html;
    }

    public function setTitle(DOMDocument $dom, string $title): void
    {
        $head = $dom->getElementsByTagName('head')->item(0);
        if (!$head instanceof DOMElement) {
            return;
        }
        $existing = $head->getElementsByTagName('title')->item(0);
        if ($existing instanceof DOMElement) {
            $existing->textContent = $title;
        } else {
            $el = $dom->createElement('title');
            $el->textContent = $title;
            $head->appendChild($el);
        }
    }

    public function byId(DOMDocument $dom, string $id): ?DOMElement
    {
        $el = $dom->getElementById($id);
        if ($el instanceof DOMElement) {
            return $el;
        }
        $xp = new DOMXPath($dom);
        $node = $xp->query('//*[@id="' . $id . '"]')->item(0);
        return $node instanceof DOMElement ? $node : null;
    }

    public function firstByClass(DOMNode $context, string $className): ?DOMElement
    {
        $doc = $context instanceof DOMDocument ? $context : $context->ownerDocument;
        if (!$doc instanceof DOMDocument) {
            return null;
        }
        $xp = new DOMXPath($doc);
        $query = './/*[contains(concat(" ", normalize-space(@class), " "), " ' . $className . ' ")]';
        $node = $xp->query($query, $context)->item(0);
        return $node instanceof DOMElement ? $node : null;
    }

    public function setText(?DOMElement $el, string $text): void
    {
        if ($el === null) {
            return;
        }
        $el->textContent = $text;
    }

    public function setHtml(?DOMElement $el, string $html): void
    {
        if ($el === null || !$el->ownerDocument instanceof DOMDocument) {
            return;
        }
        while ($el->firstChild !== null) {
            $el->removeChild($el->firstChild);
        }
        if ($html === '') {
            return;
        }

        // Preserve table row/cell structure when injecting into <table>, <tbody>, <thead>, <tr>
        $tag = strtolower($el->tagName);
        $wrapStart = '<div id="__frag__">';
        $wrapEnd = '</div>';
        if ($tag === 'table') {
            $wrapStart = '<table id="__frag__">';
            $wrapEnd = '</table>';
        } elseif ($tag === 'tbody' || $tag === 'thead' || $tag === 'tfoot') {
            $wrapStart = '<table><' . $tag . ' id="__frag__">';
            $wrapEnd = '</' . $tag . '></table>';
        } elseif ($tag === 'tr') {
            $wrapStart = '<table><tr id="__frag__">';
            $wrapEnd = '</tr></table>';
        }

        $tmp = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $tmp->loadHTML('<?xml encoding="UTF-8">' . $wrapStart . $html . $wrapEnd, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $xp = new DOMXPath($tmp);
        $wrapper = $xp->query('//*[@id="__frag__"]')->item(0) ?? $tmp->documentElement;
        if ($wrapper !== null) {
            foreach (iterator_to_array($wrapper->childNodes) as $child) {
                $el->appendChild($el->ownerDocument->importNode($child, true));
            }
        }
    }

    public function setAttr(?DOMElement $el, string $name, string $value): void
    {
        if ($el === null) {
            return;
        }
        $el->setAttribute($name, $value);
    }

    public function remove(?DOMNode $node): void
    {
        if ($node !== null && $node->parentNode !== null) {
            $node->parentNode->removeChild($node);
        }
    }

    public function createCellElement(DOMDocument $dom, string $cellKey, string $tag = 'div', string $className = ''): DOMElement
    {
        $el = $dom->createElement($tag);
        if ($className !== '') {
            $el->setAttribute('class', $className);
        }
        $this->setHtml($el, $this->loadCellHtml($cellKey));
        return $el;
    }

    public static function formatDate(string $sqlUtcDatetime): string
    {
        $ts = strtotime($sqlUtcDatetime . ' UTC');
        if ($ts === false) {
            return $sqlUtcDatetime;
        }
        return gmdate('m/d/Y (D) H:i:s', $ts);
    }

    public static function formatFileSize(int $bytes): string
    {
        $orders = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $idx = 0;
        while ($idx < count($orders) - 1 && $size > 1024.0) {
            $size /= 1024.0;
            $idx++;
        }
        return number_format($size, 2, '.', '') . ' ' . $orders[$idx];
    }

    /**
     * Populates a single uploadCell element with file metadata and thumbnail.
     *
     * @param array<string, mixed> $file
     */
    public function populateUploadCell(DOMDocument $dom, array $file): DOMElement
    {
        $cell = $this->createCellElement($dom, 'uploadCell', 'div', 'uploadCell');

        $nameLink = $this->firstByClass($cell, 'nameLink');
        $this->setAttr($nameLink, 'href', (string) $file['path']);

        $sizeLabel = $this->firstByClass($cell, 'sizeLabel');
        $this->setText($sizeLabel, self::formatFileSize((int) $file['size']));

        $dimLabel = $this->firstByClass($cell, 'dimensionLabel');
        if (!empty($file['width']) && !empty($file['height'])) {
            $this->setText($dimLabel, $file['width'] . 'x' . $file['height']);
        } else {
            $this->remove($dimLabel);
        }

        $origLink = $this->firstByClass($cell, 'originalNameLink');
        $this->setText($origLink, (string) $file['originalName']);
        $this->setAttr($origLink, 'href', (string) $file['path']);
        $this->setAttr($origLink, 'download', (string) $file['originalName']);

        $divHash = $this->firstByClass($cell, 'divHash');
        $labelHash = $this->firstByClass($cell, 'labelHash');
        if (!empty($file['md5']) && $labelHash !== null) {
            $this->setText($labelHash, (string) $file['md5']);
        } else {
            $this->remove($divHash);
        }

        $imgLink = $this->firstByClass($cell, 'imgLink');
        if ($imgLink !== null) {
            $imgLink->setAttribute('href', (string) $file['path']);
            $imgLink->setAttribute('data-filemime', (string) $file['mime']);
            $img = $dom->createElement('img');
            $img->setAttribute('src', (string) $file['thumb']);
            $imgLink->appendChild($img);
        }

        return $cell;
    }

    /**
     * Populates shared fields on an .opCell or .postCell element.
     *
     * @param array<string, mixed> $posting
     * @param list<array<string, mixed>> $files
     */
    public function populatePostingCommon(
        DOMDocument $dom,
        DOMElement $cell,
        array $posting,
        string $boardUri,
        int $threadId,
        int $postId,
        array $files,
        bool $isOp,
        bool $isModView = false
    ): void {
        $cell->setAttribute('id', (string) $postId);
        $cell->setAttribute('data-boarduri', $boardUri);
        if (count($files) > 1) {
            $cell->setAttribute('class', trim($cell->getAttribute('class') . ' multipleUploads'));
        }

        // Deletion checkbox: board-thread (OP) or board-thread-post (reply)
        $checkbox = $this->firstByClass($cell, 'deletionCheckBox');
        $cbName = $isOp ? ($boardUri . '-' . $threadId) : ($boardUri . '-' . $threadId . '-' . $postId);
        $this->setAttr($checkbox, 'name', $cbName);

        // Subject
        $labelSubject = $this->firstByClass($cell, 'labelSubject');
        if (!empty($posting['subject'])) {
            $this->setText($labelSubject, (string) $posting['subject']);
        } else {
            $this->remove($labelSubject);
        }

        // Author name (supports both .linkName and .labelName)
        $nameEl = $this->firstByClass($cell, 'linkName') ?? $this->firstByClass($cell, 'labelName');
        if ($nameEl !== null) {
            $this->setText($nameEl, (string) ($posting['name'] ?? 'Anonymous'));
            if (!empty($posting['email'])) {
                $nameEl->setAttribute('href', 'mailto:' . (string) $posting['email']);
            } else {
                $nameEl->setAttribute('class', trim($nameEl->getAttribute('class') . ' noEmailName'));
            }
        }

        // Flag
        $imgFlag = $this->firstByClass($cell, 'imgFlag');
        if (!empty($posting['flag']) && $imgFlag !== null) {
            $imgFlag->setAttribute('src', (string) $posting['flag']);
            if (!empty($posting['flag_name'])) {
                $imgFlag->setAttribute('title', (string) $posting['flag_name']);
            }
        } else {
            $this->remove($imgFlag);
        }

        // Role signature
        $labelRole = $this->firstByClass($cell, 'labelRole');
        if (!empty($posting['signed_role'])) {
            $this->setText($labelRole, (string) $posting['signed_role']);
        } else {
            $this->remove($labelRole);
        }

        // Created timestamp
        $labelCreated = $this->firstByClass($cell, 'labelCreated');
        $this->setText($labelCreated, self::formatDate((string) $posting['created_at']));

        // Thread-wise poster ID
        $spanId = $this->firstByClass($cell, 'spanId');
        $labelId = $this->firstByClass($cell, 'labelId');
        if (!empty($posting['poster_id']) && $labelId !== null) {
            $pid = (string) $posting['poster_id'];
            $labelId->setAttribute('style', 'background-color: #' . $pid);
            $this->setText($labelId, $pid);
        } else {
            $this->remove($spanId);
        }

        // Self & quote links
        $baseUrl = '/' . $boardUri . '/res/' . $threadId . '.html#';
        $linkSelf = $this->firstByClass($cell, 'linkSelf');
        $this->setAttr($linkSelf, 'href', $baseUrl . $postId);

        $linkQuote = $this->firstByClass($cell, 'linkQuote');
        $this->setAttr($linkQuote, 'href', $baseUrl . 'q' . $postId);
        $this->setText($linkQuote, (string) $postId);

        // Edit & mod-only links (LynxChan 2.x / Penumbra cells)
        $linkEdit = $this->firstByClass($cell, 'linkEdit');
        if (!$isModView) {
            $this->remove($linkEdit);
            $this->remove($this->firstByClass($cell, 'trashIndicator'));
            $this->remove($this->firstByClass($cell, 'linkHistory'));
            $this->remove($this->firstByClass($cell, 'linkFileHistory'));
            $this->remove($this->firstByClass($cell, 'linkOffenseRecord'));
            $this->remove($this->firstByClass($cell, 'panelASN'));
            $this->remove($this->firstByClass($cell, 'panelBypassId'));
            $this->remove($this->firstByClass($cell, 'panelIpContainer'));
            $this->remove($this->firstByClass($cell, 'linkLast'));
        } else {
            $this->setAttr($linkEdit, 'href', '/edit.js?boardUri=' . urlencode($boardUri) . '&' . ($isOp ? 'threadId=' . $threadId : 'postId=' . $postId));
            $this->remove($this->firstByClass($cell, 'trashIndicator'));
            $this->remove($this->firstByClass($cell, 'panelASN'));
            $this->remove($this->firstByClass($cell, 'panelBypassId'));
        }

        // IP panel (staff only)
        $panelIp = $this->firstByClass($cell, 'panelIp');
        if ($isModView && !empty($posting['ip'])) {
            $this->setText($this->firstByClass($cell, 'labelIp'), (string) $posting['ip']);
            $this->remove($this->firstByClass($cell, 'panelRange'));
        } else {
            $this->remove($panelIp);
        }

        // Uploads
        $panelUploads = $this->firstByClass($cell, 'panelUploads');
        if ($files === []) {
            $this->remove($panelUploads);
        } elseif ($panelUploads !== null) {
            foreach ($files as $file) {
                $panelUploads->appendChild($this->populateUploadCell($dom, $file));
            }
        }

        // Rendered markdown message
        $divMessage = $this->firstByClass($cell, 'divMessage');
        $this->setHtml($divMessage, (string) ($posting['markdown'] ?? ''));

        // Content omission indicator (only for truncated board view if needed)
        $this->remove($this->firstByClass($cell, 'contentOmissionIndicator'));

        // Ban message
        $divBan = $this->firstByClass($cell, 'divBanMessage');
        if (!empty($posting['ban_message'])) {
            $this->setText($divBan, (string) $posting['ban_message']);
        } else {
            $this->remove($divBan);
        }

        // Last edit
        $labelLastEdit = $this->firstByClass($cell, 'labelLastEdit');
        if (!empty($posting['last_edit_time'])) {
            $editText = 'Edited last time by ' . ($posting['last_edit_login'] ?? 'staff')
                . ' on ' . self::formatDate((string) $posting['last_edit_time']) . '.';
            $this->setText($labelLastEdit, $editText);
        } else {
            $this->remove($labelLastEdit);
        }
    }
}
