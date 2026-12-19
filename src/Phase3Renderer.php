<?php

declare(strict_types=1);

namespace LynxChan;

use DOMDocument;
use DOMElement;

/**
 * Phase 3 HTML renderer using unmodified LynxChanFront-Placeholder-master templates via DomManipulator.
 * Covers Overboard, Overboard Catalog, Archives, Media Management, Media Details,
 * Custom MIME Thumbs, Offense Records, Posting Graphs Index, No-Cookie Captcha,
 * Languages Management, and Maintenance Mode.
 */
final class Phase3Renderer
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly DomManipulator $dom,
        private readonly array $config
    ) {
    }

    /**
     * Renders /<overboardUri>/ using pages/overboard.html.
     *
     * @param list<array<string, mixed>> $threads
     */
    public function renderOverboardPage(array $threads, string $overboardUri, bool $sfwOnly): string
    {
        $doc = $this->dom->loadPage('overboard');
        $label = $sfwOnly ? '/' . $overboardUri . '/ - SFW Overboard' : '/' . $overboardUri . '/ - Overboard';
        $this->dom->setTitle($doc, $label);

        $bannerImg = $this->dom->byId($doc, 'bannerImage');
        if ($bannerImg !== null) {
            $bannerImg->setAttribute('src', '/randomBanner.js');
        }

        $divThreads = $this->dom->byId($doc, 'divThreads');
        if ($divThreads !== null) {
            foreach ($threads as $thread) {
                $boardUri = (string) $thread['board_uri'];
                $tid = (int) $thread['thread_id'];
                $opFiles = is_array($thread['_files'] ?? null) ? $thread['_files'] : [];
                $replies = is_array($thread['_replies'] ?? null) ? $thread['_replies'] : [];

                $opCell = $this->dom->createCellElement($doc, 'opCell', 'div', 'opCell');
                $opCell->setAttribute('id', (string) $tid);
                $opCell->setAttribute('data-boarduri', $boardUri);

                $this->dom->populatePostingCommon(
                    $doc,
                    $opCell,
                    $thread,
                    $boardUri,
                    $tid,
                    $tid,
                    $opFiles,
                    true,
                    false
                );

                // Ensure link to the thread includes the board URI
                $linkReply = $this->dom->firstByClass($opCell, 'linkReply');
                if ($linkReply !== null) {
                    $linkReply->setAttribute('href', '/' . $boardUri . '/res/' . $tid . '.html');
                    $linkReply->textContent = '[Open /' . $boardUri . '/#' . $tid . ']';
                }

                $linkSelf = $this->dom->firstByClass($opCell, 'linkSelf');
                if ($linkSelf !== null) {
                    $linkSelf->setAttribute('href', '/' . $boardUri . '/res/' . $tid . '.html#' . $tid);
                }
                $linkQuote = $this->dom->firstByClass($opCell, 'linkQuote');
                if ($linkQuote !== null) {
                    $linkQuote->setAttribute('href', '/' . $boardUri . '/res/' . $tid . '.html#q' . $tid);
                }

                $omittedPosts = max(0, (int) ($thread['post_count'] ?? 0) - count($replies));
                $omittedLabel = $this->dom->firstByClass($opCell, 'labelOmission');
                if ($omittedLabel !== null) {
                    if ($omittedPosts > 0) {
                        $this->dom->setText($omittedLabel, $omittedPosts . ' post(s) omitted. Click Open to view.');
                    } else {
                        $this->dom->remove($omittedLabel);
                    }
                }

                $divPosts = $this->dom->firstByClass($opCell, 'divPosts');
                if ($divPosts !== null) {
                    foreach ($replies as $reply) {
                        $pid = (int) $reply['post_id'];
                        $postFiles = is_array($reply['_files'] ?? null) ? $reply['_files'] : [];
                        $postCell = $this->dom->createCellElement($doc, 'postCell', 'div', 'postCell');
                        $postCell->setAttribute('id', (string) $pid);
                        $postCell->setAttribute('data-boarduri', $boardUri);

                        $this->dom->populatePostingCommon(
                            $doc,
                            $postCell,
                            $reply,
                            $boardUri,
                            $tid,
                            $pid,
                            $postFiles,
                            false,
                            false
                        );
                        $divPosts->appendChild($postCell);
                    }
                }

                $divThreads->appendChild($opCell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /<overboardUri>/catalog.html using pages/catalog.html.
     *
     * @param list<array<string, mixed>> $threads
     */
    public function renderOverboardCatalogPage(array $threads, string $overboardUri, bool $sfwOnly): string
    {
        $doc = $this->dom->loadPage('catalogPage');
        $label = $sfwOnly ? '/' . $overboardUri . '/ - SFW Overboard Catalog' : '/' . $overboardUri . '/ - Overboard Catalog';
        $this->dom->setTitle($doc, $label);
        $this->dom->setText($this->dom->byId($doc, 'labelBoard'), $label);

        $this->dom->remove($this->dom->byId($doc, 'postingForm'));

        $divThreads = $this->dom->byId($doc, 'divThreads');
        if ($divThreads !== null) {
            foreach ($threads as $thread) {
                $boardUri = (string) $thread['board_uri'];
                $tid = (int) $thread['thread_id'];
                $opFiles = is_array($thread['_files'] ?? null) ? $thread['_files'] : [];

                $cell = $this->dom->createCellElement($doc, 'catalogCell', 'div', 'catalogCell');

                $linkThumb = $this->dom->firstByClass($cell, 'linkThumb');
                if ($linkThumb !== null) {
                    $linkThumb->setAttribute('href', '/' . $boardUri . '/res/' . $tid . '.html');
                    if ($opFiles !== []) {
                        $img = $doc->createElement('img');
                        $img->setAttribute('src', (string) $opFiles[0]['thumb']);
                        $linkThumb->appendChild($img);
                    } else {
                        $linkThumb->textContent = '/' . $boardUri . '/#' . $tid;
                    }
                }

                $this->dom->setText($this->dom->firstByClass($cell, 'labelReplies'), (string) ($thread['post_count'] ?? 0));
                $this->dom->setText($this->dom->firstByClass($cell, 'labelImages'), (string) ($thread['file_count'] ?? 0));
                $this->dom->setText($this->dom->firstByClass($cell, 'labelPage'), '/' . $boardUri . '/');

                if ((int) ($thread['locked'] ?? 0) !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'lockIndicator'));
                }
                if ((int) ($thread['pinned'] ?? 0) !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'pinIndicator'));
                }
                if ((int) ($thread['cyclic'] ?? 0) !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'cyclicIndicator'));
                }
                if ((int) ($thread['auto_sage'] ?? 0) !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'bumpLockIndicator'));
                }

                $subj = $this->dom->firstByClass($cell, 'labelSubject');
                $subjectText = trim((string) ($thread['subject'] ?? ''));
                if ($subjectText !== '') {
                    $this->dom->setText($subj, '/' . $boardUri . '/ - ' . $subjectText);
                } else {
                    $this->dom->setText($subj, '/' . $boardUri . '/');
                }

                $this->dom->setHtml($this->dom->firstByClass($cell, 'divMessage'), (string) ($thread['markdown'] ?? ''));
                $divThreads->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /archives.js using pages/archivePage.html + cells/archiveCell.html.
     *
     * @param array{threads: list<array<string, mixed>>, page: int, pageCount: int, total: int} $result
     * @param array<string, mixed> $query
     */
    public function renderArchivesPage(array $result, array $query): string
    {
        $doc = $this->dom->loadPage('archivePage');
        $this->dom->setTitle($doc, 'Thread Archives');

        $boardsVal = trim((string) ($query['boards'] ?? ($query['boardUri'] ?? '')));
        $fieldBoards = $this->dom->byId($doc, 'fieldBoards');
        if ($fieldBoards !== null && $boardsVal !== '') {
            $fieldBoards->setAttribute('value', $boardsVal);
        }

        $divThreads = $this->dom->byId($doc, 'divThreads');
        if ($divThreads !== null) {
            foreach ($result['threads'] as $row) {
                $boardUri = (string) $row['board_uri'];
                $tid = (int) $row['thread_id'];
                $cell = $this->dom->createCellElement($doc, 'archiveCell', 'div', 'archiveCell');

                $this->dom->setText($this->dom->firstByClass($cell, 'idLabel'), '/' . $boardUri . '/ #' . $tid);

                $link = $this->dom->firstByClass($cell, 'theadLink');
                if ($link !== null) {
                    $link->setAttribute('href', '/' . $boardUri . '/res/' . $tid . '.html');
                    $subject = trim((string) ($row['subject'] ?? ''));
                    $snippet = $subject !== '' ? $subject : mb_substr(trim((string) ($row['message'] ?? '')), 0, 80, 'UTF-8');
                    $link->textContent = $snippet !== '' ? $snippet : ('Thread #' . $tid);
                }

                $this->dom->setText($this->dom->firstByClass($cell, 'nameLabel'), (string) ($row['name'] ?? 'Anonymous'));
                $this->dom->setText(
                    $this->dom->firstByClass($cell, 'dateLabel'),
                    (string) ($row['archived_at'] ?? $row['created_at'] ?? '')
                );

                $divThreads->appendChild($cell);
            }
        }

        $this->populatePagination(
            $doc,
            $this->dom->byId($doc, 'divPages'),
            '/archives.js',
            $result['page'],
            $result['pageCount'],
            ['boards' => $boardsVal, 'search' => trim((string) ($query['search'] ?? ''))]
        );

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /mediaManagement.js using pages/mediaManagement.html + cells/mediaCell.html.
     *
     * @param array{files: list<array<string, mixed>>, page: int, pageCount: int, total: int} $result
     * @param array<string, mixed> $query
     */
    public function renderMediaManagementPage(array $result, array $query): string
    {
        $doc = $this->dom->loadPage('mediaManagementPage');
        $this->dom->setTitle($doc, 'Media Management');

        $filesDiv = $this->dom->byId($doc, 'filesDiv');
        if ($filesDiv !== null) {
            foreach ($result['files'] as $file) {
                $sha256 = (string) $file['sha256'];
                $cell = $this->dom->createCellElement($doc, 'mediaCell', 'div', 'mediaCell');

                $fileLink = $this->dom->firstByClass($cell, 'fileLink');
                if ($fileLink !== null) {
                    $fileLink->setAttribute('href', (string) $file['path']);
                    $fileLink->textContent = substr($sha256, 0, 16) . '.' . $file['ext'];
                }

                $detailsLink = $this->dom->firstByClass($cell, 'detailsLink');
                if ($detailsLink !== null) {
                    $detailsLink->setAttribute('href', '/mediaDetails.js?identifier=' . rawurlencode($sha256));
                }

                $this->dom->setText($this->dom->firstByClass($cell, 'referencesLabel'), (string) ((int) $file['ref_count']));

                $thumbImg = $this->dom->firstByClass($cell, 'thumbImg');
                if ($thumbImg !== null) {
                    $thumbImg->setAttribute('src', (string) $file['thumb_path']);
                }

                $checkbox = $this->dom->firstByClass($cell, 'identifierCheckbox');
                if ($checkbox !== null) {
                    $checkbox->setAttribute('name', 'identifiers[]');
                    $checkbox->setAttribute('value', $sha256);
                }

                $filesDiv->appendChild($cell);
            }
        }

        $this->populatePagination(
            $doc,
            $this->dom->byId($doc, 'pagesDiv'),
            '/mediaManagement.js',
            $result['page'],
            $result['pageCount'],
            [
                'filter' => trim((string) ($query['filter'] ?? '')),
                'orphaned' => !empty($query['orphaned']) ? '1' : '',
            ]
        );

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /mediaDetails.js using pages/mediaDetailsPage.html.
     *
     * @param array<string, mixed> $details
     */
    public function renderMediaDetailsPage(array $details): string
    {
        $doc = $this->dom->loadPage('mediaDetailsPage');
        $identifier = (string) $details['identifier'];
        $this->dom->setTitle($doc, 'Media Details - ' . substr($identifier, 0, 16));

        $this->dom->setText($this->dom->byId($doc, 'labelIdentifier'), $identifier);
        $this->dom->setText($this->dom->byId($doc, 'labelSize'), $this->formatBytes((int) ($details['size'] ?? 0)));
        $this->dom->setText($this->dom->byId($doc, 'labelUploadDate'), (string) ($details['uploadDate'] ?? ''));

        $panel = $this->dom->byId($doc, 'panelReferences');
        if ($panel !== null) {
            $refs = is_array($details['references'] ?? null) ? $details['references'] : [];
            if ($refs === []) {
                $p = $doc->createElement('p', 'No active post references (orphaned file).');
                $panel->appendChild($p);
            } else {
                foreach ($refs as $ref) {
                    $boardUri = (string) $ref['boardUri'];
                    $threadId = (int) $ref['threadId'];
                    $postId = (int) $ref['postId'];
                    $row = $doc->createElement('div');
                    $a = $doc->createElement('a', '/' . $boardUri . '/res/' . $threadId . '.html#' . $postId);
                    $a->setAttribute('href', '/' . $boardUri . '/res/' . $threadId . '.html#' . $postId);
                    $row->appendChild($a);

                    if (!empty($ref['originalName'])) {
                        $row->appendChild($doc->createTextNode(' (' . (string) $ref['originalName'] . ') '));
                    }
                    $panel->appendChild($row);
                }
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /customThumbs.js inside unmodified messagePage chrome.
     *
     * @param list<array<string, mixed>> $thumbs
     */
    public function renderCustomThumbsPage(array $thumbs): string
    {
        $doc = $this->dom->loadPage('messagePage');
        $this->dom->setTitle($doc, 'Custom MIME Thumbnails');
        $this->dom->setText($this->dom->byId($doc, 'labelMessage'), 'Custom MIME Thumbnails');

        $redirect = $this->dom->byId($doc, 'linkRedirect');
        if ($redirect !== null) {
            $redirect->setAttribute('href', '/globalManagement.js');
            $redirect->textContent = 'Back to Global Management';
        }

        $html = '<div style="max-width:720px;margin:1rem auto;text-align:left;">';
        $html .= '<form action="/createMimeThumb.js" method="post" enctype="multipart/form-data" style="margin-bottom:1.5rem;">';
        $html .= '<label>MIME Type: <input type="text" name="mime" placeholder="application/pdf" required></label> ';
        $html .= '<label>Thumbnail Image: <input type="file" name="files" accept="image/*" required></label> ';
        $html .= '<button type="submit">Add Custom Thumb</button>';
        $html .= '</form>';

        if ($thumbs === []) {
            $html .= '<p>No custom MIME thumbnails configured.</p>';
        } else {
            $html .= '<table style="width:100%;border-collapse:collapse;"><tr><th>Preview</th><th>MIME</th><th>Action</th></tr>';
            foreach ($thumbs as $t) {
                $id = (int) $t['id'];
                $mime = htmlspecialchars((string) $t['mime'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $url = htmlspecialchars((string) $t['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $html .= '<tr>';
                $html .= '<td><img src="' . $url . '" style="max-width:64px;max-height:64px;" alt="' . $mime . '"></td>';
                $html .= '<td><code>' . $mime . '</code></td>';
                $html .= '<td><form action="/deleteMimeThumb.js" method="post" style="display:inline;">'
                    . '<input type="hidden" name="thumbId" value="' . $id . '">'
                    . '<button type="submit">Delete</button></form></td>';
                $html .= '</tr>';
            }
            $html .= '</table>';
        }
        $html .= '</div>';

        $this->appendHtmlToBody($doc, $html);

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /offenseRecord.js inside unmodified messagePage chrome.
     *
     * @param list<array<string, mixed>> $offenses
     */
    public function renderOffenseRecordPage(array $offenses, string $targetLabel): string
    {
        $doc = $this->dom->loadPage('messagePage');
        $this->dom->setTitle($doc, 'Offense Record');
        $this->dom->setText($this->dom->byId($doc, 'labelMessage'), 'Offense Record: ' . $targetLabel);

        $redirect = $this->dom->byId($doc, 'linkRedirect');
        if ($redirect !== null) {
            $redirect->setAttribute('href', '/globalManagement.js');
            $redirect->textContent = 'Back to Global Management';
        }

        $html = '<div style="max-width:860px;margin:1rem auto;text-align:left;">';
        if ($offenses === []) {
            $html .= '<p>No prior offenses recorded for this IP.</p>';
        } else {
            $html .= '<table style="width:100%;border-collapse:collapse;">';
            $html .= '<tr><th>Date</th><th>Scope</th><th>Reason</th><th>Expires</th><th>Applied By</th></tr>';
            foreach ($offenses as $off) {
                $date = htmlspecialchars((string) ($off['created_at'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $scope = $off['board_uri'] !== null && $off['board_uri'] !== ''
                    ? '/' . htmlspecialchars((string) $off['board_uri'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '/'
                    : 'Global';
                $reason = htmlspecialchars((string) ($off['reason'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $exp = htmlspecialchars((string) ($off['expiration'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $by = htmlspecialchars((string) ($off['applied_by'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $html .= '<tr><td>' . $date . '</td><td>' . $scope . '</td><td>' . $reason
                    . '</td><td>' . $exp . '</td><td>' . $by . '</td></tr>';
            }
            $html .= '</table>';
        }
        $html .= '</div>';

        $this->appendHtmlToBody($doc, $html);

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /graphs.js using pages/graphsIndex.html.
     *
     * @param list<string> $dates
     */
    public function renderGraphsIndexPage(array $dates, ?string $year): string
    {
        $doc = $this->dom->loadPage('graphsIndexPage');
        $this->dom->setTitle($doc, 'Posting Graphs');

        $divDates = $this->dom->byId($doc, 'divDates');
        if ($divDates !== null) {
            if ($dates === []) {
                $p = $doc->createElement('p', 'No posting graph data recorded yet.');
                $divDates->appendChild($p);
            } else {
                foreach ($dates as $d) {
                    $p = $doc->createElement('p');
                    $a = $doc->createElement('a', $d);
                    $a->setAttribute('href', '/graphs/' . $d . '.png');
                    $p->appendChild($a);
                    $divDates->appendChild($p);
                }
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /noCookieCaptcha.js using pages/noCookieCaptcha.html.
     *
     * @param array{id: string, expiresAt: string} $captcha
     */
    public function renderNoCookieCaptchaPage(array $captcha, ?string $solvedCaptchaId = null): string
    {
        $doc = $this->dom->loadPage('noCookieCaptchaPage');
        $this->dom->setTitle($doc, 'No-Cookie Captcha');

        $divSolved = $this->dom->byId($doc, 'divSolvedCaptcha');
        if ($solvedCaptchaId !== null && $solvedCaptchaId !== '') {
            $this->dom->setText($this->dom->byId($doc, 'labelCaptchaId'), $solvedCaptchaId);
        } elseif ($divSolved !== null) {
            $this->dom->remove($divSolved);
        }

        $img = $this->dom->byId($doc, 'imageCaptcha');
        if ($img !== null) {
            $img->setAttribute('src', '/captcha.js?captchaId=' . rawurlencode($captcha['captchaId']));
        }

        $inputId = $this->dom->byId($doc, 'inputCaptchaId');
        if ($inputId !== null) {
            $inputId->setAttribute('value', $captcha['captchaId']);
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /languages.js using pages/languages.html + cells/languageCell.html.
     *
     * @param list<array<string, mixed>> $languages
     */
    public function renderLanguagesPage(array $languages): string
    {
        $doc = $this->dom->loadPage('languagesManagementPage');
        $this->dom->setTitle($doc, 'Alternative Languages');

        $container = $this->dom->byId($doc, 'languagesDiv');
        if ($container !== null) {
            foreach ($languages as $lang) {
                $form = $doc->createElement('form');
                $form->setAttribute('action', '/deleteLanguage.js');
                $form->setAttribute('method', 'post');
                $form->setAttribute('enctype', 'multipart/form-data');

                $cell = $this->dom->createCellElement($doc, 'languageCell', 'div', 'languageCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'headerValuesLabel'), implode(', ', $lang['headerValues']));
                $this->dom->setText($this->dom->firstByClass($cell, 'frontEndLabel'), (string) $lang['frontEnd']);
                $this->dom->setText($this->dom->firstByClass($cell, 'languagePackLabel'), (string) $lang['languagePack']);

                $idInput = $this->dom->firstByClass($cell, 'languageIdentifier');
                if ($idInput !== null) {
                    $idInput->setAttribute('value', (string) $lang['id']);
                }

                $form->appendChild($cell);
                $container->appendChild($form);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders maintenance mode page using pages/maintenance.html.
     */
    public function renderMaintenancePage(): string
    {
        $doc = $this->dom->loadPage('maintenancePage');
        $this->dom->setTitle($doc, 'Maintenance');
        return $this->dom->savePage($doc);
    }

    /**
     * @param array<string, string> $extraParams
     */
    private function populatePagination(
        DOMDocument $doc,
        ?DOMElement $container,
        string $basePath,
        int $currentPage,
        int $pageCount,
        array $extraParams
    ): void {
        if ($container === null || $pageCount <= 1) {
            return;
        }
        $filtered = array_filter($extraParams, static fn (string $v): bool => $v !== '');
        for ($p = 1; $p <= $pageCount; $p++) {
            $params = array_merge($filtered, ['page' => (string) $p]);
            $a = $doc->createElement('a', '[' . $p . ']');
            $a->setAttribute('href', $basePath . '?' . http_build_query($params));
            if ($p === $currentPage) {
                $a->setAttribute('style', 'font-weight:bold;');
            }
            $container->appendChild($a);
            $container->appendChild($doc->createTextNode(' '));
        }
    }

    private function appendHtmlToBody(DOMDocument $doc, string $html): void
    {
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body instanceof DOMElement) {
            return;
        }
        $wrapper = $doc->createElement('div');
        $this->dom->setHtml($wrapper, $html);
        $body->appendChild($wrapper);
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
