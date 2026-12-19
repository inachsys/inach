<?php

declare(strict_types=1);

namespace LynxChan;

use DOMDocument;
use DOMElement;

/**
 * Renders all Phase 2 LynxChan moderation, bans, reports, global management,
 * board customization, staff logs, block bypass, and trash bin pages
 * using unmodified frontend/templates/* via DomManipulator.
 */
final class Phase2Renderer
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
     * Renders pages/ban.html (banPage) when a user is blocked by an IP or range ban.
     *
     * @param array<string, mixed> $ban
     */
    public function renderBanPage(array $ban): string
    {
        $doc = $this->dom->loadPage('banPage');
        $isWarning = !empty($ban['warning']);
        $this->dom->setTitle($doc, ($isWarning ? 'Warning' : 'Banned') . ' - ' . $this->config['site_title']);

        $this->dom->setText($this->dom->byId($doc, 'boardLabel'), (string) ($ban['board'] ?? 'all boards'));
        $this->dom->setText($this->dom->byId($doc, 'reasonLabel'), (string) ($ban['reason'] ?? 'No reason provided.'));
        $this->dom->setText($this->dom->byId($doc, 'idLabel'), (string) ($ban['banId'] ?? ($ban['id'] ?? '')));

        $expLabel = $this->dom->byId($doc, 'expirationLabel');
        if (!empty($ban['expiration'])) {
            $this->dom->setText($expLabel, (string) $ban['expiration'] . ' UTC');
        } elseif (!empty($ban['range'])) {
            $this->dom->setText($expLabel, 'Permanent (Range: ' . $ban['range'] . ')');
        } else {
            $this->dom->setText($expLabel, 'Permanent');
        }

        $formAppeal = $this->dom->byId($doc, 'formAppeal');
        $canAppeal = !$isWarning && empty($ban['range']) && empty($ban['appealed']) && empty($ban['denied']) && !empty($ban['id']);
        if (!$canAppeal) {
            $this->dom->remove($formAppeal);
        } else {
            $this->dom->setAttr($this->dom->byId($doc, 'idIdentifier'), 'value', (string) $ban['id']);
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/bans.html (bansPage) with cells/banCell.html.
     *
     * @param list<array<string, mixed>> $bans
     */
    public function renderBansPage(array $bans, ?string $boardUri, bool $appealedOnly): string
    {
        $doc = $this->dom->loadPage('bansPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $title = ($appealedOnly ? 'Appealed Bans' : 'Bans') . " ({$scope}) - " . $this->config['site_title'];
        $this->dom->setTitle($doc, $title);

        $container = $this->dom->byId($doc, 'bansDiv');
        if ($container !== null) {
            foreach ($bans as $ban) {
                $cell = $this->dom->createCellElement($doc, 'banCell', 'div', 'banCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'idLabel'), (string) $ban['id']);
                $this->dom->setText($this->dom->firstByClass($cell, 'reasonLabel'), (string) ($ban['reason'] ?: 'None'));
                $this->dom->setText($this->dom->firstByClass($cell, 'expirationLabel'), (string) $ban['expires_at'] . ' UTC');
                $this->dom->setText($this->dom->firstByClass($cell, 'appliedByLabel'), (string) ($ban['applied_by'] ?: 'System'));

                $boardPanel = $this->dom->firstByClass($cell, 'boardPanel');
                if ($ban['board_uri'] !== null && $ban['board_uri'] !== '') {
                    $this->dom->setText($this->dom->firstByClass($cell, 'boardLabel'), '/' . $ban['board_uri'] . '/');
                } else {
                    $this->dom->setText($this->dom->firstByClass($cell, 'boardLabel'), 'Global');
                }

                $appealPanel = $this->dom->firstByClass($cell, 'appealPanel');
                $denyForm = $this->dom->firstByClass($cell, 'denyForm');
                if ((int) ($ban['appealed'] ?? 0) === 1) {
                    $this->dom->setText($this->dom->firstByClass($cell, 'appealLabel'), (string) ($ban['appeal_text'] ?? ''));
                    if ((int) ($ban['denied'] ?? 0) === 1) {
                        $this->dom->remove($denyForm);
                    } else {
                        $this->dom->setAttr($this->dom->firstByClass($cell, 'denyIdentifier'), 'value', (string) $ban['id']);
                    }
                } else {
                    $this->dom->remove($appealPanel);
                    $this->dom->remove($denyForm);
                }

                $this->dom->setAttr($this->dom->firstByClass($cell, 'liftIdentifier'), 'value', (string) $ban['id']);
                $container->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/rangeBans.html (rangeBansPage) for both range bans and ASN bans.
     *
     * @param list<array<string, mixed>> $rangeBans
     */
    public function renderRangeBansPage(array $rangeBans, ?string $boardUri, bool $isAsn): string
    {
        $doc = $this->dom->loadPage('rangeBansPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $label = $isAsn ? 'ASN Bans' : 'Range Bans';
        $this->dom->setTitle($doc, "{$label} ({$scope}) - " . $this->config['site_title']);

        if ($isAsn) {
            foreach ($doc->getElementsByTagName('form') as $form) {
                if ($form instanceof DOMElement && str_contains($form->getAttribute('action'), 'placeRangeBan')) {
                    $form->setAttribute('action', '/placeAsnBan.js');
                }
            }
        }

        $boardInput = $this->dom->byId($doc, 'boardIdentifier');
        if ($boardUri !== null && $boardUri !== '') {
            $this->dom->setAttr($boardInput, 'value', $boardUri);
        } else {
            $this->dom->remove($boardInput);
        }

        $container = $this->dom->byId($doc, 'rangeBansDiv');
        if ($container !== null) {
            foreach ($rangeBans as $rb) {
                $cell = $this->dom->createCellElement($doc, 'rangeBanCell', 'div', 'rangeBanCell');
                $labelText = (string) $rb['range_cidr_or_prefix'];
                if (!empty($rb['reason'])) {
                    $labelText .= ' — ' . $rb['reason'];
                }
                if ((int) ($rb['non_bypassable'] ?? 0) === 1) {
                    $labelText .= ' [non-bypassable]';
                }
                $this->dom->setText($this->dom->firstByClass($cell, 'rangeLabel'), $labelText);
                $this->dom->setAttr($this->dom->firstByClass($cell, 'idIdentifier'), 'value', (string) $rb['id']);
                $container->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/hashBans.html (hashBansPage).
     *
     * @param list<array<string, mixed>> $hashBans
     */
    public function renderHashBansPage(array $hashBans, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('hashBansPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Hash Bans ({$scope}) - " . $this->config['site_title']);

        $boardInput = $this->dom->byId($doc, 'boardIdentifier');
        if ($boardUri !== null && $boardUri !== '') {
            $this->dom->setAttr($boardInput, 'value', $boardUri);
        } else {
            $this->dom->remove($boardInput);
        }

        $container = $this->dom->byId($doc, 'hashBansDiv');
        if ($container !== null) {
            foreach ($hashBans as $hb) {
                $cell = $this->dom->createCellElement($doc, 'hashBanCell', 'div', 'hashBanCell');
                $text = (string) $hb['sha256'];
                if (!empty($hb['reason'])) {
                    $text .= ' — ' . $hb['reason'];
                }
                $this->dom->setText($this->dom->firstByClass($cell, 'hashLabel'), $text);
                $this->dom->setAttr($this->dom->firstByClass($cell, 'idIdentifier'), 'value', (string) $hb['id']);
                $container->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/closedReports.html (closedReportsPage).
     *
     * @param list<array<string, mixed>> $reports
     */
    public function renderClosedReportsPage(array $reports, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('closedReportsPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Closed Reports ({$scope}) - " . $this->config['site_title']);

        $container = $this->dom->byId($doc, 'reportDiv');
        if ($container !== null) {
            foreach ($reports as $rep) {
                $cell = $this->dom->createCellElement($doc, 'closedReportCell', 'div', 'closedReportCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'reasonLabel'), (string) ($rep['reason'] ?: 'No reason'));
                $this->dom->setText($this->dom->firstByClass($cell, 'closedByLabel'), (string) ($rep['closed_by'] ?? ''));
                $this->dom->setText($this->dom->firstByClass($cell, 'closedDateLabel'), (string) ($rep['closed_at'] ?? ''));

                $bUri = (string) $rep['board_uri'];
                $tid = (int) $rep['thread_id'];
                $pid = $rep['post_id'] !== null ? (int) $rep['post_id'] : $tid;
                $link = $this->dom->firstByClass($cell, 'link');
                $this->dom->setAttr($link, 'href', '/mod.js?boardUri=' . urlencode($bUri) . '&threadId=' . $tid . '#' . $pid);
                $this->dom->setText($link, '/' . $bUri . '/ #' . $pid);
                $container->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders open reports view using pages/closedReports.html + cells/reportCell.html inside a /closeReports.js form.
     *
     * @param list<array<string, mixed>> $reports
     */
    public function renderOpenReportsPage(array $reports, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('closedReportsPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Open Reports ({$scope}) - " . $this->config['site_title']);

        $container = $this->dom->byId($doc, 'reportDiv');
        if ($container !== null) {
            $form = $doc->createElement('form');
            $form->setAttribute('action', '/closeReports.js');
            $form->setAttribute('method', 'post');
            $form->setAttribute('enctype', 'multipart/form-data');

            foreach ($reports as $rep) {
                $form->appendChild($this->buildReportCell($doc, $rep));
            }

            if ($reports === []) {
                $p = $doc->createElement('p', 'No open reports.');
                $form->appendChild($p);
            } else {
                $delLabel = $doc->createElement('label');
                $delCb = $doc->createElement('input');
                $delCb->setAttribute('type', 'checkbox');
                $delCb->setAttribute('name', 'delete');
                $delCb->setAttribute('value', 'true');
                $delLabel->appendChild($delCb);
                $delLabel->appendChild($doc->createTextNode(' Delete reported content '));
                $form->appendChild($delLabel);

                $btn = $doc->createElement('button', 'Close selected reports');
                $btn->setAttribute('type', 'submit');
                $form->appendChild($btn);
            }
            $container->appendChild($form);
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/edit.html (editPage).
     *
     * @param array<string, mixed> $posting
     */
    public function renderEditPage(array $posting): string
    {
        $doc = $this->dom->loadPage('editPage');
        $this->dom->setTitle($doc, 'Edit Posting - ' . $this->config['site_title']);

        $this->dom->setAttr($this->dom->byId($doc, 'fieldSubject'), 'value', (string) ($posting['subject'] ?? ''));
        $this->dom->setText($this->dom->byId($doc, 'fieldMessage'), (string) ($posting['message'] ?? ''));
        $this->dom->setText($this->dom->byId($doc, 'labelMessageLength'), (string) ($this->config['max_message_length'] ?? 4096));
        $this->dom->setAttr($this->dom->byId($doc, 'boardIdentifier'), 'value', (string) $posting['boardUri']);

        if (!empty($posting['isThread'])) {
            $this->dom->setAttr($this->dom->byId($doc, 'threadIdentifier'), 'value', (string) $posting['threadId']);
            $this->dom->remove($this->dom->byId($doc, 'postIdentifier'));
        } else {
            $this->dom->setAttr($this->dom->byId($doc, 'postIdentifier'), 'value', (string) $posting['postId']);
            $this->dom->remove($this->dom->byId($doc, 'threadIdentifier'));
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/bypass.html (bypassPage).
     */
    public function renderBypassPage(bool $isValid, ?string $expiration, int $usesLeft): string
    {
        $doc = $this->dom->loadPage('bypassPage');
        $this->dom->setTitle($doc, 'Block Bypass - ' . $this->config['site_title']);

        $indicator = $this->dom->byId($doc, 'indicatorValidBypass');
        if (!$isValid) {
            $this->dom->remove($indicator);
        } elseif ($indicator !== null) {
            $indicator->textContent = sprintf(
                'You have a valid block bypass (%d uses remaining, expires %s UTC).',
                $usesLeft,
                (string) $expiration
            );
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/boardModeration.html (boardModerationPage).
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $ownerRow
     */
    public function renderBoardModerationPage(array $board, ?array $ownerRow): string
    {
        $doc = $this->dom->loadPage('boardModerationPage');
        $bUri = (string) $board['board_uri'];
        $this->dom->setTitle($doc, "Board Moderation /{$bUri}/ - " . $this->config['site_title']);

        $this->dom->setText($this->dom->byId($doc, 'labelTitle'), '/' . $bUri . '/ - ' . $board['board_name']);
        $linkOwner = $this->dom->byId($doc, 'linkOwner');
        $this->dom->setText($linkOwner, (string) $board['owner']);
        $this->dom->setAttr($linkOwner, 'href', '/accountManagement.js?account=' . urlencode((string) $board['owner']));
        $this->dom->setText(
            $this->dom->byId($doc, 'labelLastSeen'),
            $ownerRow !== null && !empty($ownerRow['last_seen']) ? (string) $ownerRow['last_seen'] . ' UTC' : 'Never'
        );

        $divVols = $this->dom->byId($doc, 'divVolunteers');
        if ($divVols !== null) {
            foreach ($board['volunteers'] ?? [] as $vol) {
                $p = $doc->createElement('p', (string) $vol);
                $divVols->appendChild($p);
            }
        }

        $this->dom->setAttr($this->dom->byId($doc, 'boardTransferIdentifier'), 'value', $bUri);
        $this->dom->setAttr($this->dom->byId($doc, 'boardDeletionIdentifier'), 'value', $bUri);
        $this->dom->setAttr($this->dom->byId($doc, 'specialSettingsIdentifier'), 'value', $bUri);

        if ((int) ($board['is_sfw'] ?? 0) === 1) {
            $this->dom->setAttr($this->dom->byId($doc, 'checkboxSfw'), 'checked', 'checked');
        }
        if ((int) ($board['locked'] ?? 0) === 1) {
            $this->dom->setAttr($this->dom->byId($doc, 'checkboxLocked'), 'checked', 'checked');
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/globalManagement.html (gManagement).
     *
     * @param array<string, mixed> $user
     * @param list<array<string, mixed>> $staff
     * @param list<array<string, mixed>> $openReports
     * @param list<array<string, mixed>> $appealedBans
     */
    public function renderGlobalManagementPage(
        array $user,
        array $staff,
        array $openReports,
        array $appealedBans
    ): string {
        $doc = $this->dom->loadPage('gManagement');
        $this->dom->setTitle($doc, 'Global Management - ' . $this->config['site_title']);

        $actorRole = RoleOps::globalRole($user);
        $assignable = RoleOps::getAssignableRoles($actorRole);

        // Add staff form
        $newStaffCombo = $this->dom->byId($doc, 'newStaffCombo');
        if (!RoleOps::isAdmin($user)) {
            $this->dom->remove($this->dom->byId($doc, 'addStaffForm'));
            $this->dom->remove($this->dom->byId($doc, 'globalSettingsLink'));
            $this->dom->remove($this->dom->byId($doc, 'accountsLink'));
            $this->dom->remove($this->dom->byId($doc, 'globalBannersLink'));
        } elseif ($newStaffCombo !== null) {
            foreach ($assignable as $roleVal => $roleLabel) {
                $opt = $doc->createElement('option', $roleLabel);
                $opt->setAttribute('value', (string) $roleVal);
                $newStaffCombo->appendChild($opt);
            }
        }

        // Staff list
        $divStaff = $this->dom->byId($doc, 'divStaff');
        if ($divStaff !== null) {
            foreach ($staff as $member) {
                $cell = $this->dom->createCellElement($doc, 'staffCell', 'div', 'staffCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'userLabel'), (string) $member['login'] . ' (' . RoleOps::getRoleLabel((int) $member['global_role']) . ')');
                $this->dom->setAttr($this->dom->firstByClass($cell, 'userIdentifier'), 'value', (string) $member['login']);
                $combo = $this->dom->firstByClass($cell, 'roleCombo');
                if ($combo !== null) {
                    if (!RoleOps::isAdmin($user) || (int) $member['global_role'] === RoleOps::ROLE_ROOT) {
                        $this->dom->remove($combo);
                    } else {
                        foreach ($assignable as $rVal => $rLabel) {
                            $opt = $doc->createElement('option', $rLabel);
                            $opt->setAttribute('value', (string) $rVal);
                            if ((int) $member['global_role'] === $rVal) {
                                $opt->setAttribute('selected', 'selected');
                            }
                            $combo->appendChild($opt);
                        }
                    }
                }
                $divStaff->appendChild($cell);
            }
        }

        // Links
        $this->dom->setAttr($this->dom->byId($doc, 'globalSettingsLink'), 'href', '/globalSettings.js');
        $this->dom->setAttr($this->dom->byId($doc, 'accountsLink'), 'href', '/accounts.js');
        $this->dom->setAttr($this->dom->byId($doc, 'globalBannersLink'), 'href', '/bannerManagement.js');
        $this->dom->setAttr($this->dom->byId($doc, 'bansLink'), 'href', '/bans.js');
        $this->dom->setAttr($this->dom->byId($doc, 'rangeBansLink'), 'href', '/rangeBans.js');
        $this->dom->setAttr($this->dom->byId($doc, 'hashBansLink'), 'href', '/hashBans.js');
        $this->dom->setAttr($this->dom->byId($doc, 'asnBansLink'), 'href', '/asnBans.js');
        $this->dom->setAttr($this->dom->byId($doc, 'closedReportsLink'), 'href', '/closedReports.js');
        $this->dom->setAttr($this->dom->byId($doc, 'appealedBansLink'), 'href', '/appealedBans.js');
        $this->dom->setAttr($this->dom->byId($doc, 'latestPostingsLink'), 'href', '/latestPostings.js');
        $this->dom->setAttr($this->dom->byId($doc, 'trashLink'), 'href', '/trashBin.js');

        // Open global reports
        $reportDiv = $this->dom->byId($doc, 'reportDiv');
        if ($reportDiv !== null) {
            foreach ($openReports as $rep) {
                $reportDiv->appendChild($this->buildReportCell($doc, $rep));
            }
        }

        // Appealed bans indicator
        $appealedPanel = $this->dom->byId($doc, 'appealedBansPanel');
        if ($appealedPanel !== null && $appealedBans === []) {
            $this->dom->remove($appealedPanel);
        }

        if (!RoleOps::isGlobalVolunteer($user)) {
            $this->dom->remove($this->dom->byId($doc, 'massBanPanel'));
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/globalSettings.html (globalSettingsPage).
     *
     * @param array<string, mixed> $settings
     */
    public function renderGlobalSettingsPage(array $settings): string
    {
        $doc = $this->dom->loadPage('globalSettingsPage');
        $this->dom->setTitle($doc, 'Global Settings - ' . $this->config['site_title']);

        $textFields = [
            'fieldSiteTitle' => 'siteTitle',
            'fieldMaxFileSize' => 'maxFileSizeMB',
            'fieldMessageLength' => 'messageLength',
            'fieldBoardMessageLength' => 'boardMessageLength',
            'fieldMaxFiles' => 'maxFiles',
            'fieldFloodInterval' => 'floodTimerSec',
            'fieldBypassPosts' => 'bypassMaxPosts',
            'fieldBypassHours' => 'bypassDurationHours',
            'fieldAnonymousName' => 'defaultAnonymousName',
            'fieldGlobalLatestPosts' => 'globalLatestPosts',
            'fieldGlobalLatestImages' => 'globalLatestImages',
            'fieldLatestPostsCount' => 'latestPostCount',
            'fieldMaxThreads' => 'maxThreadCount',
            'fieldPageSize' => 'pageSize',
            'fieldTopBoardsCount' => 'topBoardsCount',
            'fieldBoardsPerPage' => 'boardsPerPage',
            'fieldAutoSageLimit' => 'autoSageLimit',
            'fieldThumbSize' => 'thumbSize',
            'fieldCaptchaExpiration' => 'captchaExpiration',
            'fieldRssDomain' => 'rssDomain',
            'fieldBanMessage' => 'defaultBanMessage',
        ];

        foreach ($textFields as $elId => $key) {
            $el = $this->dom->byId($doc, $elId);
            if ($el !== null && array_key_exists($key, $settings)) {
                $this->dom->setAttr($el, 'value', (string) $settings[$key]);
            }
        }

        $mimesEl = $this->dom->byId($doc, 'fieldAcceptedMimes');
        if ($mimesEl !== null && isset($settings['acceptedMimes']) && is_array($settings['acceptedMimes'])) {
            $this->dom->setAttr($mimesEl, 'value', implode(', ', $settings['acceptedMimes']));
        }

        $boolFields = [
            'checkboxForceCaptcha' => 'forceCaptcha',
            'checkboxAllowGlobalBoardModeration' => 'allowGlobalBoardModeration',
            'checkboxUseGlobalBanners' => 'useGlobalBanners',
            'checkboxMaintenance' => 'maintenance',
            'checkboxDisableAccountCreation' => 'disableAccountCreation',
        ];
        foreach ($boolFields as $elId => $key) {
            if (!empty($settings[$key])) {
                $this->dom->setAttr($this->dom->byId($doc, $elId), 'checked', 'checked');
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/filterManagement.html (filterManagement).
     *
     * @param list<array<string, mixed>> $filters
     */
    public function renderFilterManagementPage(array $filters, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('filterManagement');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Filters ({$scope}) - " . $this->config['site_title']);

        $boardInput = $this->dom->byId($doc, 'boardIdentifier');
        if ($boardUri !== null && $boardUri !== '') {
            $this->dom->setAttr($boardInput, 'value', $boardUri);
        } else {
            $this->dom->remove($boardInput);
        }

        $div = $this->dom->byId($doc, 'divFilters');
        if ($div !== null) {
            foreach ($filters as $flt) {
                $cell = $this->dom->createCellElement($doc, 'filterCell', 'div', 'filterCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'labelOriginal'), (string) $flt['original_term']);
                $this->dom->setText($this->dom->firstByClass($cell, 'labelReplacement'), (string) $flt['replacement_term']);
                if ((int) $flt['case_insensitive'] !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'labelCaseInsensitive'));
                }
                $bInput = $this->dom->firstByClass($cell, 'boardIdentifier');
                if ($boardUri !== null && $boardUri !== '') {
                    $this->dom->setAttr($bInput, 'value', $boardUri);
                } else {
                    $this->dom->remove($bInput);
                }
                $this->dom->setAttr($this->dom->firstByClass($cell, 'filterIdentifier'), 'value', (string) $flt['id']);
                $div->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/ruleManagement.html (ruleManagementPage).
     *
     * @param list<array<string, mixed>> $rules
     */
    public function renderRuleManagementPage(array $rules, string $boardUri): string
    {
        $doc = $this->dom->loadPage('ruleManagementPage');
        $this->dom->setTitle($doc, "Rule Management /{$boardUri}/ - " . $this->config['site_title']);
        $this->dom->setAttr($this->dom->byId($doc, 'boardIdentifier'), 'value', $boardUri);

        $div = $this->dom->byId($doc, 'divRules');
        if ($div !== null) {
            foreach ($rules as $idx => $rule) {
                $cell = $this->dom->createCellElement($doc, 'ruleManagementCell', 'div', 'ruleManagementCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'textLabel'), (string) $rule['text']);
                $this->dom->setAttr($this->dom->firstByClass($cell, 'indexIdentifier'), 'value', (string) $idx);
                $this->dom->setAttr($this->dom->firstByClass($cell, 'boardIdentifier'), 'value', $boardUri);
                $div->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/bannerManagement.html (bannerManagementPage).
     *
     * @param list<array<string, mixed>> $banners
     */
    public function renderBannerManagementPage(array $banners, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('bannerManagementPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Banner Management ({$scope}) - " . $this->config['site_title']);

        $boardInput = $this->dom->byId($doc, 'boardIdentifier');
        if ($boardUri !== null && $boardUri !== '') {
            $this->dom->setAttr($boardInput, 'value', $boardUri);
        } else {
            $this->dom->remove($boardInput);
        }
        $this->dom->setText($this->dom->byId($doc, 'maxSizeLabel'), '2 MB');

        $div = $this->dom->byId($doc, 'bannersDiv');
        if ($div !== null) {
            foreach ($banners as $bn) {
                $cell = $this->dom->createCellElement($doc, 'bannerCell', 'div', 'bannerCell');
                $this->dom->setAttr($this->dom->firstByClass($cell, 'bannerImage'), 'src', '/.banners/' . basename((string) $bn['filename']));
                $this->dom->setAttr($this->dom->firstByClass($cell, 'bannerIdentifier'), 'value', (string) $bn['id']);
                $div->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/flags.html (flagsPage).
     *
     * @param list<array<string, mixed>> $flags
     */
    public function renderFlagsPage(array $flags, string $boardUri): string
    {
        $doc = $this->dom->loadPage('flagsPage');
        $this->dom->setTitle($doc, "Flags /{$boardUri}/ - " . $this->config['site_title']);
        $this->dom->setAttr($this->dom->byId($doc, 'boardIdentifier'), 'value', $boardUri);
        $this->dom->setText($this->dom->byId($doc, 'maxSizeLabel'), '256 KB');
        $this->dom->setText($this->dom->byId($doc, 'maxNameLengthLabel'), '64');

        $div = $this->dom->byId($doc, 'flagsDiv');
        if ($div !== null) {
            foreach ($flags as $fl) {
                $cell = $this->dom->createCellElement($doc, 'flagCell', 'div', 'flagCell');
                $this->dom->setAttr($this->dom->firstByClass($cell, 'flagImg'), 'src', '/.flags/' . basename((string) $fl['filename']));
                $this->dom->setText($this->dom->firstByClass($cell, 'nameLabel'), (string) $fl['name']);
                $this->dom->setAttr($this->dom->firstByClass($cell, 'idIdentifier'), 'value', (string) $fl['id']);
                $div->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/logsIndex.html (logIndexPage).
     *
     * @param list<array{date: string, count: int}> $dates
     */
    public function renderLogsIndexPage(array $dates, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('logIndexPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Staff Logs ({$scope}) - " . $this->config['site_title']);

        $div = $this->dom->byId($doc, 'divDates');
        if ($div !== null) {
            if ($dates === []) {
                $div->appendChild($doc->createElement('p', 'No staff logs recorded yet.'));
            }
            foreach ($dates as $d) {
                $p = $doc->createElement('p');
                $a = $doc->createElement('a', $d['date'] . ' (' . $d['count'] . ')');
                $qs = ['date' => $d['date']];
                if ($boardUri !== null && $boardUri !== '') {
                    $qs['boardUri'] = $boardUri;
                }
                $a->setAttribute('href', '/logs.js?' . http_build_query($qs));
                $p->appendChild($a);
                $div->appendChild($p);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/logs.html (logsPage) with cells/logCell.html.
     *
     * @param list<array<string, mixed>> $logs
     */
    public function renderLogsPage(array $logs, string $dateYmd, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('logsPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Staff Logs {$dateYmd} ({$scope}) - " . $this->config['site_title']);

        $div = $this->dom->byId($doc, 'divLogs');
        if ($div !== null) {
            foreach ($logs as $entry) {
                $cell = $this->dom->createCellElement($doc, 'logCell', 'div', 'logCell');
                $this->dom->setText($this->dom->firstByClass($cell, 'labelType'), (string) $entry['type']);
                if ((int) ($entry['global_flag'] ?? 0) !== 1) {
                    $this->dom->remove($this->dom->firstByClass($cell, 'indicatorGlobal'));
                }
                $this->dom->setText($this->dom->firstByClass($cell, 'labelUser'), (string) $entry['user_login']);
                $this->dom->setText(
                    $this->dom->firstByClass($cell, 'labelBoard'),
                    !empty($entry['board_uri']) ? '/' . $entry['board_uri'] . '/' : 'Global'
                );
                $this->dom->setText($this->dom->firstByClass($cell, 'labelTime'), (string) $entry['log_time'] . ' UTC');
                $this->dom->setText($this->dom->firstByClass($cell, 'labelDescription'), (string) $entry['description']);
                $div->appendChild($cell);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/accounts.html (accountsPage).
     *
     * @param list<array<string, mixed>> $accounts
     */
    public function renderAccountsPage(array $accounts): string
    {
        $doc = $this->dom->loadPage('accountsPage');
        $this->dom->setTitle($doc, 'Accounts - ' . $this->config['site_title']);

        $div = $this->dom->byId($doc, 'divAccounts');
        if ($div !== null) {
            foreach ($accounts as $acc) {
                $p = $doc->createElement('p');
                $a = $doc->createElement('a', (string) $acc['login'] . ' — ' . RoleOps::getRoleLabel((int) $acc['global_role']));
                $a->setAttribute('href', '/accountManagement.js?account=' . urlencode((string) $acc['login']));
                $p->appendChild($a);
                $div->appendChild($p);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/accountManagement.html (accountManagementPage).
     *
     * @param array<string, mixed> $details
     */
    public function renderAccountManagementPage(array $details): string
    {
        $doc = $this->dom->loadPage('accountManagementPage');
        $u = $details['user'];
        $this->dom->setTitle($doc, 'Account ' . $u['login'] . ' - ' . $this->config['site_title']);

        $this->dom->setText($this->dom->byId($doc, 'loginLabel'), (string) $u['login']);
        $this->dom->setText($this->dom->byId($doc, 'emailLabel'), (string) ($u['email'] ?: 'None'));
        $this->dom->setText($this->dom->byId($doc, 'lastSeenLabel'), !empty($u['last_seen']) ? (string) $u['last_seen'] . ' UTC' : 'Never');
        $this->dom->setText($this->dom->byId($doc, 'globalRoleLabel'), RoleOps::getRoleLabel((int) $u['global_role']));
        $this->dom->setAttr($this->dom->byId($doc, 'userIdentifier'), 'value', (string) $u['login']);

        $ownedDiv = $this->dom->byId($doc, 'ownedBoardsDiv');
        if ($ownedDiv !== null) {
            foreach ($details['ownedBoards'] as $b) {
                $a = $doc->createElement('a', '/' . $b['board_uri'] . '/ - ' . $b['board_name']);
                $a->setAttribute('href', '/boardModeration.js?boardUri=' . urlencode((string) $b['board_uri']));
                $p = $doc->createElement('p');
                $p->appendChild($a);
                $ownedDiv->appendChild($p);
            }
        }

        $volDiv = $this->dom->byId($doc, 'volunteeredBoardsDiv');
        if ($volDiv !== null) {
            foreach ($details['volunteeredBoards'] as $b) {
                $a = $doc->createElement('a', '/' . $b['board_uri'] . '/ - ' . $b['board_name']);
                $a->setAttribute('href', '/' . $b['board_uri'] . '/');
                $p = $doc->createElement('p');
                $p->appendChild($a);
                $volDiv->appendChild($p);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders pages/latestPostingsPage.html (latestPostingsPage).
     *
     * @param array{postings: list<array<string, mixed>>, page: int, hasNext: bool} $result
     * @param array<string, mixed> $query
     */
    public function renderLatestPostingsPage(array $result, array $query): string
    {
        $doc = $this->dom->loadPage('latestPostingsPage');
        $this->dom->setTitle($doc, 'Latest Postings - ' . $this->config['site_title']);

        $this->dom->setAttr($this->dom->byId($doc, 'fieldDate'), 'value', (string) ($query['date'] ?? ''));
        $this->dom->setAttr($this->dom->byId($doc, 'fieldBoards'), 'value', (string) ($query['boards'] ?? ''));

        $page = $result['page'];
        $linkPrev = $this->dom->byId($doc, 'linkPrevious');
        if ($page > 1) {
            $qs = $query;
            $qs['page'] = $page - 1;
            $this->dom->setAttr($linkPrev, 'href', '/latestPostings.js?' . http_build_query($qs));
        } else {
            $this->dom->remove($linkPrev);
        }

        $linkNext = $this->dom->byId($doc, 'linkNext');
        if ($result['hasNext']) {
            $qs = $query;
            $qs['page'] = $page + 1;
            $this->dom->setAttr($linkNext, 'href', '/latestPostings.js?' . http_build_query($qs));
        } else {
            $this->dom->remove($linkNext);
        }

        $div = $this->dom->byId($doc, 'divPostings');
        if ($div !== null) {
            foreach ($result['postings'] as $p) {
                $bUri = (string) $p['board_uri'];
                $tid = (int) $p['thread_id'];
                $pid = (int) $p['post_id'];
                $box = $doc->createElement('div');
                $box->setAttribute('class', 'postCell');

                $header = $doc->createElement('div');
                $cb = $doc->createElement('input');
                $cb->setAttribute('type', 'checkbox');
                $cb->setAttribute('name', $bUri . '-' . $tid . ((int) $p['is_thread'] === 1 ? '' : '-' . $pid));
                $cb->setAttribute('value', 'on');
                $header->appendChild($cb);

                $a = $doc->createElement('a', " /{$bUri}/ #{$pid} ");
                $a->setAttribute('href', '/mod.js?boardUri=' . urlencode($bUri) . '&threadId=' . $tid . '#' . $pid);
                $header->appendChild($a);

                $meta = $doc->createTextNode(sprintf(
                    '[%s] %s (%s UTC) IP: %s',
                    (string) ($p['name'] ?? 'Anonymous'),
                    (string) ($p['subject'] ?? ''),
                    (string) $p['created_at'],
                    (string) ($p['ip'] ?? 'unknown')
                ));
                $header->appendChild($meta);
                $box->appendChild($header);

                $msgDiv = $doc->createElement('div');
                $msgDiv->setAttribute('class', 'divMessage');
                $this->dom->setHtml($msgDiv, (string) $p['markdown']);
                $box->appendChild($msgDiv);

                $div->appendChild($box);
            }
        }

        return $this->dom->savePage($doc);
    }

    /**
     * Renders /trashBin.js using pages/latestPostingsPage.html with restore & permanent-delete controls.
     *
     * @param list<array<string, mixed>> $items
     */
    public function renderTrashBinPage(array $items, ?string $boardUri): string
    {
        $doc = $this->dom->loadPage('latestPostingsPage');
        $scope = $boardUri !== null && $boardUri !== '' ? '/' . $boardUri . '/' : 'Global';
        $this->dom->setTitle($doc, "Trash Bin ({$scope}) - " . $this->config['site_title']);

        $this->dom->remove($this->dom->byId($doc, 'linkPrevious'));
        $this->dom->remove($this->dom->byId($doc, 'linkNext'));

        $div = $this->dom->byId($doc, 'divPostings');
        if ($div !== null) {
            $form = $doc->createElement('form');
            $form->setAttribute('action', '/contentActions.js');
            $form->setAttribute('method', 'post');
            $form->setAttribute('enctype', 'multipart/form-data');

            if ($items === []) {
                $form->appendChild($doc->createElement('p', 'Trash bin is empty.'));
            } else {
                foreach ($items as $p) {
                    $bUri = (string) $p['board_uri'];
                    $tid = (int) $p['thread_id'];
                    $pid = (int) $p['post_id'];
                    $key = $bUri . '-' . $tid . ((int) $p['is_thread'] === 1 ? '' : '-' . $pid);

                    $box = $doc->createElement('div');
                    $box->setAttribute('class', 'postCell');

                    $cb = $doc->createElement('input');
                    $cb->setAttribute('type', 'checkbox');
                    $cb->setAttribute('name', $key);
                    $cb->setAttribute('value', 'on');
                    $box->appendChild($cb);

                    $box->appendChild($doc->createTextNode(sprintf(
                        ' /%s/ #%d (%s) — %s UTC ',
                        $bUri,
                        $pid,
                        (int) $p['is_thread'] === 1 ? 'Thread' : 'Post',
                        (string) $p['created_at']
                    )));

                    $msgDiv = $doc->createElement('div');
                    $msgDiv->setAttribute('class', 'divMessage');
                    $this->dom->setHtml($msgDiv, (string) $p['markdown']);
                    $box->appendChild($msgDiv);

                    $form->appendChild($box);
                }

                $btnRestore = $doc->createElement('button', 'Restore selected');
                $btnRestore->setAttribute('type', 'submit');
                $btnRestore->setAttribute('name', 'action');
                $btnRestore->setAttribute('value', 'restore');
                $form->appendChild($btnRestore);

                $btnPurge = $doc->createElement('button', 'Permanently delete selected');
                $btnPurge->setAttribute('type', 'submit');
                $btnPurge->setAttribute('name', 'action');
                $btnPurge->setAttribute('value', 'delete');
                $form->appendChild($btnPurge);
            }

            $div->appendChild($form);
        }

        return $this->dom->savePage($doc);
    }

    /**
     * @param array<string, mixed> $rep
     */
    private function buildReportCell(DOMDocument $doc, array $rep): DOMElement
    {
        $cell = $this->dom->createCellElement($doc, 'reportCell', 'div', 'reportCell');
        $this->dom->setText($this->dom->firstByClass($cell, 'reasonLabel'), (string) ($rep['reason'] ?: 'No reason'));

        $cb = $this->dom->firstByClass($cell, 'closureCheckbox');
        if ($cb !== null) {
            $cb->setAttribute('name', 'report-' . $rep['id']);
            $cb->setAttribute('value', (string) $rep['id']);
        }

        $bUri = (string) $rep['board_uri'];
        $tid = (int) $rep['thread_id'];
        $pid = $rep['post_id'] !== null ? (int) $rep['post_id'] : $tid;
        $link = $this->dom->firstByClass($cell, 'link');
        $this->dom->setAttr($link, 'href', '/mod.js?boardUri=' . urlencode($bUri) . '&threadId=' . $tid . '#' . $pid);
        $this->dom->setText($link, '/' . $bUri . '/ #' . $pid);

        return $cell;
    }
}
