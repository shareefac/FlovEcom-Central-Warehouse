<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Admin\ApprovalRules;
use CW\Company\CompanyDetails;
use CW\Documents\NumberSeries;
use CW\Output\CsvWriter;
use CW\Queues\Corrections;
use CW\Queues\NightlyConfirm;
use CW\Settings;
use CW\Ui\ConfigWords;
use CW\Ui\Context;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Words;

/**
 * Reference lists (reference.view, every role): the reason codes (I22; also as CSV for Excel), the number series
 * with the document types and their review rules (I19, I20), and the settings with the VAT codes (I38-I41). Since the
 * set-it-yourself pack (0019, Y4, Y12) each setting opens its own page (SettingsController) and each reason too
 * (ReasonsController), where an admin or a reviewer changes them; the approval rules have their own page (ApprovalsController).
 * The settings page starts with the company details (their own screen since 0013: CompanyController, I90).
 */
final class ReferenceController
{
    /** The order the screens list the document types in (the flow of goods, not the alphabet). */
    public const TYPE_ORDER = ['PO', 'GRN', 'SIN', 'SOUT', 'ADJ', 'TRF', 'REL', 'SINV', 'DN', 'SCN', 'CNT', 'WO', 'TRD', 'TRB', 'RPK']; // SCN: pack C; RPK: pack B (PB9); TRB: CW-1259

    public function reasonsCsv(Context $ctx): HtmlResponse
    {
        $csv = new CsvWriter([['code', 'text'], ['label', 'text'], ['applies_to', 'text'], ['direction', 'text'], ['needs_note', 'text'],
            ['free_gift', 'text'], ['system_only', 'text'], ['active', 'text'], ['sort_order', 'number']]);
        foreach (self::reasonRows($ctx) as $r) {
            $csv->add([$r['code'], $r['label'], $r['applies_to'], $r['direction'], $r['needs_note'], $r['is_gift'], $r['system_only'], $r['is_active'],
                $r['sort_order']]);
        }
        return FilesController::download($csv->output(), 'text/csv; charset=utf-8', 'reason-codes.csv');
    }

    public function series(Context $ctx): HtmlResponse
    {
        $docs = $ctx->documents();
        $rows = [];
        foreach ($ctx->db->all(
            'SELECT t.code, t.name, t.phase, t.review_rule, t.review_limit_units, t.approval_rule, t.approval_limit_units, t.review_due_days, '
            . 'n.prefix, n.last_no, n.pad FROM document_type t JOIN number_series n ON n.prefix = t.prefix',
        ) as $r) {
            $last = (int) $r['last_no'];
            $rows[(string) $r['code']] = [
                'code' => (string) $r['code'], 'name' => (string) $r['name'], 'prefix' => (string) $r['prefix'],
                'last' => $last > 0 ? NumberSeries::format((string) $r['prefix'], $last, (int) $r['pad']) : null,
                'next' => NumberSeries::format((string) $r['prefix'], $last + 1, (int) $r['pad']),
                'kind' => Words::docType((string) $r['code'], true, (string) $r['name']),
                'review' => match ($r['review_rule']) {
                    'all' => Words::SETTINGS_PAGE['every'],
                    'over_limit' => Words::say('SETTINGS_PAGE', 'over_items', (int) $r['review_limit_units']),
                    default => Words::SETTINGS_PAGE['none'],
                },
                'approval' => match ($r['approval_rule']) {
                    'none' => Words::SETTINGS_PAGE['none'],
                    'over_value' => Words::say('SETTINGS_PAGE', 'over_value', (int) $r['approval_limit_units']),
                    default => Words::say('SETTINGS_PAGE', 'over_units', (int) $r['approval_limit_units']),
                },
                'due_days' => (int) $r['review_due_days'],
                'live' => $docs->handler((string) $r['code']) !== null,
            ];
        }
        uksort($rows, static fn (string $a, string $b): int => array_search($a, self::TYPE_ORDER, true) <=> array_search($b, self::TYPE_ORDER, true));
        return $ctx->page('series', ['series' => array_values($rows)], 200, ['title' => Words::title('series'), 'active' => 'series']);
    }

    /**
     * Settings' own section list (the approved Settings artboard of 30 Oct 2026, one settings shell; docs/decisions.md RD-C14), in the artboard's
     * order: section => [its page, the permission that page's route checks (Ui\Kernel)]. Users and roles opens the people for whoever may see
     * them, else who can do what (reference.view).
     */
    public const SETTINGS_SECTIONS = [
        'company' => ['/ui/reference/company', 'reference.view'], 'warehouses' => ['/ui/reference/warehouses', 'reference.view'],
        'sites' => ['/ui/system/sites', 'system.view'], 'apis' => ['/ui/system/apis', 'system.view'] /* 0063, AK9 */,
        'people' => ['/ui/people', 'staff.view'], 'approvals' => ['/ui/reference/approvals', 'reference.view'],
        'reasons' => ['/ui/reference/reasons', 'reference.view'], 'expense_types' => ['/ui/reference/expense-types', 'reference.view'] /* 0079, EX10 */,
        'own_items' => ['/ui/reference/own-items', 'reference.view'] /* 0083, VB4 */,
        'settings' => ['/ui/reference/settings', 'reference.view'],
        'series' => ['/ui/reference/series', 'reference.view'], 'integrity' => ['/ui/system/checks', 'system.view'], 'audit' => ['/ui/system/audit', 'audit.view'],
    ];

    /** The sections this person may open, in order. @return list<array{key: string, href: string}> */
    public static function settingsSections(?\CW\Auth\StaffIdentity $who): array
    {
        $out = [];
        foreach (self::SETTINGS_SECTIONS as $key => [$href, $perm]) {
            if ($key === 'people' && $who !== null && !$who->can($perm) && $who->can('reference.view')) {
                [$href, $perm] = ['/ui/reference/access', 'reference.view'];
            }
            if ($who !== null && $who->can($perm)) {
                $out[] = ['key' => $key, 'href' => $href];
            }
        }
        return $out;
    }

    /**
     * Rules and numbers (app_setting, I38-I41; plan §6.33; the approved TP_Settings, docs/decisions.md W13.9): every setting by topic, a
     * card each, one row per setting with its plain name, what it does, whether the owner has agreed it and who last changed it (UK
     * time); for whoever changes settings (settings.manage) a simple value (a number, a date, a short text, yes or no) is changed in its
     * row, with a reason, and saved on its own through the setting's own route (SettingsController::save, the same fields as its page;
     * the version the row was drawn with, and "agreed" as it is now, so a row's Save never changes it); a setting that names a reason is
     * a choice of the reasons offered, in its row (SettingsController::choices; docs/decisions.md AJ10); a list, a long text or a hidden
     * value opens its page. One search finds a setting (`q`: its name, what it does, its topic). The company details' card first, the
     * VAT codes' last. Who checks what is on the Approval rules page (one place for one thing). The screen never names a server tool.
     */
    public function settings(Context $ctx): HtmlResponse
    {
        $q = mb_substr(trim((string) $ctx->req->param('q')), 0, 100);
        $canChange = $ctx->me()->can('settings.manage');
        // Every setting with the version its row is drawn with (its form's `seen`, as the setting's page sends it): the value and its version
        // read together, in one statement (docs/decisions.md W13.21), before anything else of the page.
        $all = $ctx->settings()->allWithVersions();
        $topics = [];
        $names = [];
        foreach ($ctx->db->all("SELECT id, display_name FROM staff_user WHERE id IN (SELECT CAST(SUBSTRING(updated_actor, 7) AS UNSIGNED) FROM app_setting "
            . "WHERE updated_actor LIKE 'staff:%')") as $u) {
            $names['staff:' . $u['id']] = (string) $u['display_name'];
        }
        $values = array_column($all, 'value', 'key');
        foreach ($all as $s) {
            $key = (string) $s['key'];
            if (isset(ApprovalRules::SWITCHES[$key]) || isset(ApprovalRules::NUMBERS[$key])) {
                continue; // the approval rules have their own page (one place for one thing, Y9)
            }
            // Pack C follow-up (PC19): a setting not used while its switch is off is greyed and says so.
            $switch = Settings::UNUSED_WHEN_OFF[$key] ?? null;
            $value = $s['value'];
            $actor = (string) $s['updated_actor'];
            $type = (string) $s['type'];
            $topic = Words::settingTopic($key);
            if ($q !== '' && mb_stripos(Words::settingName($key) . ' ' . Words::settingHelp($key, (string) $s['description']) . ' ' . $topic, $q) === false) {
                continue;
            }
            // Changed in its row: a value typed in one box (W13.9); a list (ticked boxes), a long text or a hidden value on its own page.
            $inline = $canChange && in_array($type, ['int', 'decimal', 'string', 'date', 'bool'], true) && !isset(Settings::RULES[$key]['list_in'])
                && !Settings::isSecret($key);
            // A setting that names a reason (Settings::RULES `reason_use`; docs/decisions.md AJ10, AJ12): a choice in its row, its value by name.
            $choices = SettingsController::choices($ctx, $key, is_string($value) ? $value : '');
            $topics[$topic][] = [
                'key' => $key,
                'href' => Html::url('/ui/reference/settings/setting', ['key' => $key]),
                'name' => Words::settingName($key),
                'help' => Words::settingHelp($key, (string) $s['description']),
                'type' => $type,
                'inline' => $inline,
                'choices' => $choices,
                'raw' => is_bool($value) ? ($value ? 'true' : 'false') : ($value === null ? '' : (string) $value),
                // A switch's two words (On / Off for the nightly Confirm all, docs/decisions.md NC8; else Yes / No).
                'yes' => Words::settingBool($key, true),
                'no' => Words::settingBool($key, false),
                'seen' => (int) $s['version'],
                'unit' => self::unit($key, $type),
                // Who changed it last, under what it does; a value as it was set up says nothing (its page's History has it all).
                'changed_shown' => !in_array($actor, ['system:migrate', 'system:history'], true),
                'value' => match (true) {
                    is_bool($value) => Words::settingBool($key, $value),
                    is_string($value) && ConfigWords::listWords($key, $value) !== null => ConfigWords::listWords($key, $value),
                    $value === null, $value === '' => null,
                    $choices !== null && is_string($value) && isset($choices[$value]) => $choices[$value],
                    default => (string) $s['display'],
                },
                'agreed' => !$s['provisional'],
                'unused' => $switch !== null && ($values[$switch] ?? null) === false ? Words::say('SETTINGS_PAGE', 'unused_while_off', Words::settingName($switch)) : null,
                'changed' => match (true) {
                    str_starts_with($actor, 'staff:') => Words::say('SETTINGS_PAGE', 'by', Html::when((string) $s['updated_at']), $names[$actor] ?? $actor),
                    in_array($actor, ['system:migrate', 'system:history'], true) => Words::say('SETTINGS_PAGE', 'set_up', Html::day((string) $s['updated_at'])),
                    default => Words::say('SETTINGS_PAGE', 'on_server', Html::when((string) $s['updated_at'])),
                },
            ];
        }
        // Topics in the order of Words::SETTING_TOPIC, and the settings of a topic in the order of Words::SETTING (the
        // promotion checks together, in the order they are read), any setting without a word last.
        $topicOrder = array_values(Words::SETTING_TOPIC);
        uksort($topics, static fn (string $a, string $b): int => [array_search($a, $topicOrder, true) === false, array_search($a, $topicOrder, true)]
            <=> [array_search($b, $topicOrder, true) === false, array_search($b, $topicOrder, true)]);
        $keyOrder = array_keys(Words::SETTING);
        foreach ($topics as &$rows) {
            usort($rows, static fn (array $x, array $y): int => [array_search($x['key'], $keyOrder, true) === false, array_search($x['key'], $keyOrder, true), $x['key']]
                <=> [array_search($y['key'], $keyOrder, true) === false, array_search($y['key'], $keyOrder, true), $y['key']]);
        }
        unset($rows);
        $company = $ctx->company()->current();
        $vat = $ctx->db->all('SELECT code, label, rate_percent, is_active FROM vat_code ORDER BY sort_order, code');
        if ($q !== '') {
            $vat = array_values(array_filter($vat, static fn (array $c): bool => mb_stripos(Words::SETTINGS_PAGE['vat'] . ' ' . $c['label'] . ' ' . $c['code'], $q) !== false));
        }
        return $ctx->page('settings', [
            'company' => ['legal_name' => $company['legal_name'], 'confirmed' => $company['confirmed'], 'version' => $company['version'],
                'missing' => CompanyDetails::missing($company), 'canEdit' => $ctx->me()->can('company.edit')],
            'topics' => $topics,
            'q' => $q,
            'vat' => $vat,
            'canChange' => $canChange,
            'lookOnly' => $ctx->me()->can('settings.manage') ? null : Words::CONFIG['look_only'],
            // 2-step verification switched off for a while (auth.totp_off_until, TF5): a warning at the top while it is.
            'codeOffUntil' => $ctx->codeOffUntil(),
            'nightly' => self::lastNight($ctx),
            // Claude reads the upload (0082; docs/decisions.md AI9): the month's reading so far, read only, on its topic's card
            'aiTopic' => Words::SETTING_TOPIC['ai'],
            'aiMonth' => $ctx->settings()->has(\CW\Ai\AiSettings::LIMIT) ? self::aiMonth($ctx) : null,
        ], 200, ['title' => Words::SETTINGS_PAGE['title'], 'active' => 'settings']);
    }

    /**
     * The "Last night" line at the top of Rules and numbers (NightlyConfirm.dc.html; docs/decisions.md NC8): off, it says so; on, the latest
     * nightly run (its UK time, what it confirmed and left; "Last night" when it is the last night's, else "Last run" with its day), its done
     * page linked for whoever may open it (queues.corrections), and the next run.
     *
     * @return array{tone: string, lead: ?string, text: string, href: ?string, link: ?string, next: ?string}
     */
    private static function lastNight(Context $ctx): array
    {
        $nightly = new NightlyConfirm($ctx->db);
        $set = $nightly->settings();
        if (!$set['on']) {
            return ['tone' => 'waiting', 'lead' => null, 'text' => Words::NIGHTLY['off'], 'href' => null, 'link' => null, 'next' => null];
        }
        $next = sprintf(Words::NIGHTLY['next'], $set['at']);
        $run = $nightly->lastRun();
        if ($run === null) {
            return ['tone' => 'done', 'lead' => null, 'text' => Words::NIGHTLY['none'], 'href' => null, 'link' => null, 'next' => $next];
        }
        $uk = new \DateTimeZone(NightlyConfirm::UK);
        $today = new \DateTimeImmutable('now', $uk);
        $last = in_array($run['night'], [$today->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d')], true);
        $at = \CW\Clock::fromDb((string) $run['created_at'])->setTimezone($uk);
        $confirmed = count($run['confirmed']);
        $text = ($confirmed === 1 ? sprintf(Words::NIGHTLY['counts_one'], number_format(count($run['left'])))
            : sprintf(Words::NIGHTLY['counts'], number_format($confirmed), number_format(count($run['left'])))) . (in_array($run['state'], ['stopped', 'running'], true) ? ' ' . Words::NIGHTLY[$run['state']] : '');
        $may = $ctx->me()->can(Corrections::PERM);
        return ['tone' => 'done', 'lead' => $last ? sprintf(Words::NIGHTLY['last'], $at->format('H:i')) : sprintf(Words::NIGHTLY['last_run'], Html::when((string) $run['created_at'])),
            'text' => $text, 'href' => $may ? '/ui/queues/corrections/confirm-all/' . (int) $run['id'] : null, 'link' => $may ? Words::NIGHTLY[$last ? 'open' : 'open_run'] : null,
            'next' => $next];
    }

    /** "This month: 12 documents read, £3.40 of the £30.00 limit." (AI9): the UK month's calls that read a document, their cost rounded up. */
    private static function aiMonth(Context $ctx): string
    {
        $m = \CW\Ai\AiUsage::month($ctx->db);
        $limit = \CW\Ai\AiSettings::read($ctx->db)->limitPence;
        return Words::say('AIREAD', 'month', number_format($m['documents']), number_format($m['pence'] / 100, 2), number_format($limit / 100, 2));
    }

    /**
     * The word after a setting's box (TP_Settings' "days", "%", "units"), read from how its key ends; '' for any other. A number's only.
     */
    public static function unit(string $key, string $type): string
    {
        if (!in_array($type, ['int', 'decimal'], true)) {
            return '';
        }
        foreach (['_days' => 'unit_days', '_minutes' => 'unit_minutes', '_hours' => 'unit_hours', '_pct' => 'unit_percent', '_percent' => 'unit_percent',
            '_units' => 'unit_units', '_rows' => 'unit_rows', '_items' => 'unit_items'] as $end => $word) {
            if (str_ends_with($key, $end)) {
                return Words::SETTINGS_PAGE[$word];
            }
        }
        return '';
    }

    /** @return list<array<string, mixed>> */
    private static function reasonRows(Context $ctx): array
    {
        $yes = static fn (mixed $v): string => (int) $v === 1 ? 'yes' : 'no';
        $out = [];
        foreach ($ctx->db->all('SELECT code, label, applies_to, direction, needs_note, is_gift, system_only, is_active, sort_order FROM reason_code '
            . 'ORDER BY sort_order, code') as $r) {
            $out[] = ['code' => (string) $r['code'], 'label' => (string) $r['label'], 'applies_to' => str_replace(',', ', ', (string) $r['applies_to']),
                'direction' => (string) $r['direction'], 'needs_note' => $yes($r['needs_note']), 'is_gift' => $yes($r['is_gift']),
                'system_only' => $yes($r['system_only']), 'is_active' => $yes($r['is_active']), 'sort_order' => (int) $r['sort_order']];
        }
        return $out;
    }
}
