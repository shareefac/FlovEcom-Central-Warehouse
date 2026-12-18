<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Admin\ApprovalRules;
use CW\Admin\ConfigHistory;
use CW\CwException;
use CW\Settings;
use CW\Ui\ConfigWords;
use CW\Ui\Context;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Words;

/**
 * One setting (G01, docs/decisions.md Y4): what it does, its value now, whether the owner agreed it, and every change (who, when,
 * from what to what, why). Everyone looks (reference.view); an admin or a reviewer (settings.manage) changes it with a typed field
 * (checked by Settings::parse and Settings::RULES), a reason and the "agreed" tick, through Settings::change (which re-checks the
 * permission, the version the form was drawn with and the value). The approval switches are changed on the Approval rules page
 * (one place for one thing); the company details have their own page. Refusals are shown in words by their code, the typed value
 * kept. A setting that names a reason (Settings::RULES `reason_use`; docs/decisions.md AJ10, AJ12) is a choice of the reasons offered
 * on that use, shown by name everywhere: choices().
 */
final class SettingsController
{
    /** notice key => text: only these can be shown (a notice never comes from the URL as text). */
    public const NOTICES = Words::SETTING_NOTICE;

    public function show(Context $ctx): HtmlResponse
    {
        $key = (string) $ctx->req->param('key');
        return $this->page($ctx, $key, 200, null, null, self::NOTICES[$ctx->req->param('notice') ?? ''] ?? null);
    }

    public function save(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $key = (string) ($req->field('key') ?? '');
        $seen = $req->field('seen');
        if ($seen === null || preg_match('/^\d{1,9}$/D', $seen) !== 1) {
            return $this->page($ctx, $key, 400, new CwException('bad_version', Words::ERROR['bad_version'], 400), null);
        }
        $typed = ['value' => (string) ($req->field('value') ?? ''), 'agreed' => $req->field('agreed') === '1', 'reason' => (string) ($req->field('reason') ?? '')];
        $list = Settings::RULES[$key]['list_in'] ?? null;
        if ($list !== null) {
            // A list setting is ticked, one box per allowed value (item_<n>): its value is the ticked ones, in the rule's order.
            $ticked = [];
            foreach ($list as $i => $item) {
                if ($req->field('item_' . $i) === '1') {
                    $ticked[] = $item;
                }
            }
            $typed['value'] = implode(',', $ticked);
        }
        if (str_starts_with($key, 'company.') || isset(ApprovalRules::SWITCHES[$key]) || isset(ApprovalRules::NUMBERS[$key])) {
            return $this->page($ctx, $key, 409, new CwException('elsewhere', Words::SETTING_EDIT[str_starts_with($key, 'company.') ? 'company' : 'approvals'], 409), $typed);
        }
        try {
            $r = $ctx->settings()->change($ctx->caller(), $key, $typed['value'], $typed['reason'], $typed['agreed'], (int) $seen);
        } catch (CwException $e) {
            return $this->page($ctx, $key, $e->httpStatus, $e, $typed);
        }
        $notice = 'unchanged';
        if ($r['changed']) {
            $notice = $r['before'] !== $r['after'] ? 'saved' : ($typed['agreed'] ? 'agreed' : 'unagreed');
        }
        return HtmlResponse::redirect(Html::url('/ui/reference/settings/setting', ['key' => $key, 'notice' => $notice]));
    }

    /**
     * The allowed values of a setting in words (its type, then its rule: Settings::RULES, the `_days` default).
     */
    public static function hint(string $key, string $type): string
    {
        $parts = [Words::SETTING_EDIT['type_' . $type] ?? ''];
        $rule = Settings::RULES[$key] ?? (str_ends_with($key, '_days') ? Settings::DAYS_RULE : []);
        if (isset($rule['reason_use'])) {
            // A choice, not a box to type in: the hint says where the choices come from (AJ10).
            return sprintf(Words::SETTING_EDIT['reason_use'], Words::REASON_USE[$rule['reason_use']] ?? (string) $rule['reason_use']);
        }
        if (isset(Words::SETTING_CHOICE[$key])) {
            return Words::SETTING_EDIT['choice']; // one of a few fixed choices, each in words (NR1)
        }
        if (isset($rule['min'], $rule['max'])) {
            $parts[] = sprintf(Words::SETTING_EDIT['range'], is_int($rule['min']) ? number_format($rule['min']) : $rule['min'],
                is_int($rule['max']) ? number_format($rule['max']) : $rule['max']);
        }
        if (($rule['vat_code'] ?? false) === true) {
            $parts[] = Words::SETTING_EDIT['vat'];
        }
        if (isset($rule['in'])) {
            $parts[] = sprintf(Words::SETTING_EDIT['one_of'], implode(', ', $rule['in']));
        }
        if (isset($rule['pattern'])) {
            // the AI settings (0082) say their own form: an API key, a model id
            $parts[] = str_starts_with($key, 'ai.') && isset($rule['pattern_says']) ? ucfirst((string) $rule['pattern_says']) . '.'
                : Words::SETTING_EDIT[isset($rule['uk_time']) ? 'uk_time' : ($key === 'staff.sign_in_address' ? 'address' : 'sites')];
        }
        if (isset($rule['list_in'])) {
            return Words::SETTING_EDIT['list'];
        }
        if (in_array($type, ['int', 'decimal', 'date', 'string'], true) && !isset($rule['min'])) {
            $parts[] = Words::SETTING_EDIT['empty'];
        }
        return trim(implode(' ', array_filter($parts)));
    }

    /**
     * A refusal of Settings::change in the page's words, by its code; another code keeps the service's message (the API's).
     */
    public static function plain(CwException $e, string $hint): string
    {
        return match ($e->errorCode) {
            'bad_value' => Words::CONFIG_ERROR['bad_value'] . ' ' . $hint,
            'changed_meanwhile' => Words::say('CONFIG_ERROR', 'changed_meanwhile', ConfigWords::who((string) ($e->detail['by'] ?? ''), null),
                Html::when(is_string($e->detail['at'] ?? null) ? $e->detail['at'] : null)),
            'bad_reason', 'role_not_allowed', 'staff_not_allowed' => Words::CONFIG_ERROR[$e->errorCode],
            'elsewhere' => $e->getMessage(),
            default => Words::error($e->errorCode, $e->getMessage()),
        };
    }

    /**
     * The choices of a setting that names a reason (Settings::RULES `reason_use`; docs/decisions.md AJ10, AJ12), as its page and its row
     * in the list draw them: "None: choose each time" first, then the reasons offered on that use by name, in the Reasons order; a value
     * held that is not one of them (the reason was switched off or is no longer offered on that use; or what a refused form sent) last,
     * by its name (its code when it is no reason) and marked "(not offered now)", so the page shows what is stored and never drops it
     * silently. Null for any other setting.
     *
     * @return array<string, string>|null code => words ('' is None; PHP keeps a code of digits as an int key: compare as strings)
     */
    public static function choices(Context $ctx, string $key, string $held): ?array
    {
        // A setting of a few fixed choices with words (Words::SETTING_CHOICE; CW-1180, NR1): those, in their order; a value held that is none
        // of them (only by hand in the database) last, marked "(not offered now)", so the page shows what is stored and never drops it.
        $fixed = Words::SETTING_CHOICE[$key] ?? null;
        if ($fixed !== null) {
            return $held === '' || isset($fixed[$held]) ? $fixed : $fixed + [$held => sprintf(Words::SETTING_EDIT['reason_gone'], $held)];
        }
        $use = Settings::RULES[$key]['reason_use'] ?? null;
        if ($use === null) {
            return null;
        }
        $offered = $ctx->settings()->reasonChoices((string) $use);
        $out = ['' => Words::SETTING_EDIT['reason_none']] + $offered;
        if ($held !== '' && !isset($offered[$held])) {
            $label = $ctx->db->value('SELECT label FROM reason_code WHERE code = ?', [$held]);
            $out[$held] = sprintf(Words::SETTING_EDIT['reason_gone'], $label === null ? $held : (string) $label);
        }
        return $out;
    }

    /** @param array{value: string, agreed: bool, reason: string}|null $typed what a refused form sent (kept) */
    /**
     * The settings changed only on a page of their own (the generic page and bin/settings.php refuse them: 400 reserved_setting, B2): key =>
     * [that page, the words of its link]. CW-1279: the shops' view of the bond (Bond\BondSwitch takes the locks and re-snapshots the shops).
     */
    public const ELSEWHERE = ['bond.shown_on_shops' => ['/ui/bond/shops', 'bond_switch_link']];

    private function page(Context $ctx, string $key, int $status, ?CwException $error, ?array $typed, ?string $notice = null): HtmlResponse
    {
        $settings = $ctx->settings();
        $row = null;
        foreach ($settings->all() as $s) {
            if ($s['key'] === $key) {
                $row = $s;
                break;
            }
        }
        if ($row === null || str_starts_with($key, 'company.')) {
            return $ctx->error(404, 'no_setting', 'there is no such setting', ['/ui/reference/settings', Words::MENU['settings']]);
        }
        $type = (string) $row['type'];
        $value = $row['value'];
        $approval = isset(ApprovalRules::SWITCHES[$key]) || isset(ApprovalRules::NUMBERS[$key]);
        // CW-1279 (B2's R3-3): a setting with a page of its own is shown here read only, with the way to that page
        $elsewhere = self::ELSEWHERE[$key] ?? null;
        $canEdit = $ctx->me()->can('settings.manage') && !$approval && $elsewhere === null;
        $latest = ConfigHistory::latest($ctx->db, 'setting', $key);
        $hint = self::hint($key, $type);
        // A setting that names a reason (AJ10, AJ12): its value now by the reason's name; the form's choices hold what a refused form sent.
        $held = is_string($value) ? $value : '';
        $named = self::choices($ctx, $key, $held);
        return $ctx->page('setting', [
            'key' => $key,
            'name' => Words::settingName($key),
            'help' => Words::settingHelp($key, (string) $row['description']),
            'type' => $type,
            'shown' => match (true) {
                is_bool($value) => isset(Words::SETTING_BOOL[$key]) ? Words::settingBool($key, $value) : Words::CONFIG[$value ? 'yes' : 'no'],
                is_string($value) && ConfigWords::listWords($key, $value) !== null => ConfigWords::listWords($key, $value),
                $value === null, $value === '' => null,
                $named !== null && isset($named[$held]) => $named[$held],
                default => (string) $row['display'],
            },
            'choices' => $typed === null ? $named : self::choices($ctx, $key, $typed['value']),
            // A list setting's boxes (Settings::RULES `list_in`): each allowed value in words, ticked when the value (or what a refused
            // form sent) holds it.
            'items' => self::items($key, $typed['value'] ?? (is_string($value) ? $value : '')),
            // What the form's field holds: what was typed on a refused form, else the value now (as the CLI takes it).
            // (a key typed into a refused form is never drawn back: the box is empty again; AI7)
            'raw' => in_array($key, Settings::SECRET_WHOLE, true) && $typed !== null ? ''
                : ($typed['value'] ?? (is_bool($value) ? ($value ? 'true' : 'false') : ($value === null ? '' : (string) $value))),
            // A switch's two words: its own where it has them (On / Off for the nightly Confirm all, docs/decisions.md NC8), else Yes / No.
            'yesWord' => isset(Words::SETTING_BOOL[$key]) ? Words::settingBool($key, true) : Words::CONFIG['yes'],
            'noWord' => isset(Words::SETTING_BOOL[$key]) ? Words::settingBool($key, false) : Words::CONFIG['no'],
            'agreed' => !$row['provisional'],
            'agreedTick' => $typed['agreed'] ?? !$row['provisional'],
            'reason' => $typed['reason'] ?? '',
            'changed' => $latest === null || in_array($latest['actor'], ['system:migrate', 'system:history'], true)
                ? Words::say('SETTINGS_PAGE', 'set_up', Html::day((string) $row['updated_at']))
                : Words::say('SETTINGS_PAGE', 'by', Html::when($latest['created_at']), ConfigWords::who($latest['actor'], self::name($ctx, $latest['actor']))),
            'hint' => $hint,
            'canEdit' => $canEdit,
            'approval' => $approval,
            'elsewhere' => $elsewhere,
            'seen' => $latest['version'] ?? 0,
            'history' => ConfigWords::history($ctx->db, 'setting', $key, $type),
            'error' => $error === null ? null : self::plain($error, $hint),
            'errorCode' => $error?->errorCode,
            'lookOnly' => $ctx->me()->can('settings.manage') ? null : Words::SETTING_EDIT['look_only'],
        ], $status, ['title' => Words::settingName($key), 'active' => 'setting', 'notice' => $notice]);
    }

    /**
     * The boxes of a list setting, or null for any other setting.
     *
     * @return list<array{name: string, label: string, checked: bool}>|null
     */
    private static function items(string $key, string $value): ?array
    {
        $rule = Settings::RULES[$key] ?? [];
        if (!isset($rule['list_in'], $rule['words'])) {
            return null;
        }
        $have = $value === '' ? [] : explode(',', $value);
        $out = [];
        foreach ($rule['list_in'] as $i => $item) {
            $out[] = ['name' => 'item_' . $i, 'label' => Words::of((string) $rule['words'], $item), 'checked' => in_array($item, $have, true)];
        }
        return $out;
    }

    /** The display name of a staff actor ('staff:12'), or null. */
    private static function name(Context $ctx, string $actor): ?string
    {
        if (!str_starts_with($actor, 'staff:')) {
            return null;
        }
        $n = $ctx->db->value('SELECT display_name FROM staff_user WHERE id = ?', [(int) substr($actor, 6)]);
        return $n === null ? null : (string) $n;
    }
}
