<?php

declare(strict_types=1);

namespace CW\Ui;

use CW\Settings;

/**
 * Which shop a Profit page (and the Dashboard) shows for the person who opens it (CW-1198, 0088; docs/decisions.md OV8; PLAN 3.2; the owner's
 * Q2, 30 Nov 2026: "his shop switch is kept for 30 minutes of use; then Vape and Go again"). ONE rule, used by every Profit page with a shop
 * filter (the six `store` pages, the Dashboard, and Expenses and Regular costs through their own `shop`):
 *
 *   the address says              a person WITH a shop shown first          a person with NONE (everyone today)
 *   a shop of the page's list     that shop, for this page only             that shop (as today)
 *   `all`                         all shops, for this page only             all shops (a new spelling, accepted)
 *   the same with a valid pick    that choice, and it is KEPT: 303 to the   as without pick
 *                                 same address without pick
 *   nothing (or not a shop)       the kept choice while it lives, else      all shops (as today)
 *                                 the shop shown first
 *
 * A drill link is not a switch, nor is an ordinary Show of a filter (the Codex review of stage A, L7): only the shop switch sends `pick`, a
 * token of the CURRENT session drawn with its page: "<ms>.<mac>" (mac: HMAC over "cw_pick|session|choice|ms"): the options form's own "Keep
 * this shop" button (its value the form's token, choice "*"); any other (an old tab after a new sign-in, a copied address) is ignored. A token
 * works for PICK_SECONDS after its page was drawn and ONCE: its time is kept in the cookie cw_pick when it is used, and a token drawn at or
 * before that time never works again (an old switch link reopened later keeps nothing; the final review of f2b4b0c3, astra 25). Every mac is
 * made with a key DERIVED from ui_secret_key with its own label, never the key itself (Fable L4). The kept choice is the cookie cw_shop =
 * "<shop id or all>.<end>.<mac>" (mac: HMAC over
 * "cw_shop|session|choice|end", its own label), honoured only when the mac fits the current session, the end is ahead by the server's clock
 * and the shop is in the page's list; each Profit page view moves the end on (profit.shop_choice_minutes; 0 = never kept); picking the
 * shop shown first again clears it; sign-out and every sign-in clear it. It never decides access: it only picks which shop's figures to show
 * to someone who may see all of them. A person with no shop shown first never has the cookie read or written (PLAN 7.2: their pages are
 * byte for byte as before).
 */
final class StoreChoice
{
    public const COOKIE = 'cw_shop';
    public const ALL = 'all';
    public const PICK = 'pick';
    public const SETTING = 'profit.shop_choice_minutes';
    /** The token the options form's select carries: valid for any shop of the page. */
    public const FORM = '*';
    /** The cookie holding the time of the last switch token used in this session ("<ms>.<mac>"): no token drawn at or before it works again. */
    public const USED = 'cw_pick';
    /** How long a switch token works after its page was drawn. */
    public const PICK_SECONDS = 1800;

    /** Tests only: the server's clock in Unix seconds (null: the real one). */
    public static ?\Closure $clock = null;

    private ?int $default = null;
    private bool $defaultRead = false;
    private ?int $minutes = null;
    /** @var array{0: string, 1: int}|null the cookie's choice and end, once checked (null: none or not honoured) */
    private ?array $kept = null;
    private bool $keptRead = false;
    /** @var list<array{0: string, 1: string|int|null, 2?: int}> cookies to set or clear on the page's answer (finish()), with their own life when given */
    private array $cookie = [];
    /** the key every mac here is made with: derived from ui_secret_key with its own label (Fable L4) */
    private ?string $sub = null;

    public function __construct(private readonly Context $ctx, #[\SensitiveParameter] private readonly string $key)
    {
    }

    /** The person's shop shown first (staff_user.default_channel_id), read once; null: none (or nobody signed in). */
    public function defaultShop(): ?int
    {
        if (!$this->defaultRead) {
            $this->defaultRead = true;
            $who = $this->ctx->who;
            $v = $who === null ? null : $this->ctx->db->value('SELECT default_channel_id FROM staff_user WHERE id = ?', [$who->id]);
            $this->default = $v === null ? null : (int) $v;
        }
        return $this->default;
    }

    /** Whether the person has a shop shown first (only then is `all` written in links and the cookie used). */
    public function hasDefault(): bool
    {
        return $this->defaultShop() !== null;
    }

    /**
     * The shop this page shows: an id of $ids, or null for all shops; and, when the address carried a valid switch (pick), the 303 to the
     * same address without it (the choice kept). $param: the page's own name for the shop (`store`, or `shop` on Expenses and Regular costs).
     *
     * @param list<int> $ids the page's shops
     * @return array{0: ?int, 1: ?HtmlResponse}
     */
    public function resolve(array $ids, string $param = 'store'): array
    {
        $raw = $this->ctx->req->param($param);
        $asked = self::parse($raw, $ids);
        if (!$this->hasDefault()) {
            // Everyone today: exactly as before (an empty or unknown value is all shops), the cookie never read or written.
            return [$asked === null || $asked === self::ALL ? null : (int) $asked, null];
        }
        $minutes = $this->minutes();
        $pick = $this->ctx->req->param(self::PICK);
        $used = $asked !== null && is_string($pick) ? $this->validPick($pick, $asked) : null;
        if ($used !== null) {
            $shop = $asked === self::ALL ? null : (int) $asked;
            if ($minutes > 0 && $shop !== $this->defaultShop()) {
                $this->keep($asked, $this->now() + $minutes * 60);
            } else {
                $this->cookie[] = [self::COOKIE, null];
            }
            // the token is used up: none drawn at or before it works again in this session (astra 25)
            $this->cookie[] = [self::USED, $used . '.' . $this->mac('cw_pick_used|' . (string) $this->ctx->who?->sessionId . '|' . $used), self::PICK_SECONDS];
            return [$shop, $this->finish(HtmlResponse::redirect(self::withoutPick($this->ctx->req)))];
        }
        $kept = $minutes > 0 ? $this->kept($ids) : null;
        if ($kept !== null) {
            // A page view is use: the kept choice lives on (its end moved on), whatever this page shows.
            $this->keep($kept[0], $this->now() + $minutes * 60);
        } elseif ($this->ctx->req->cookie(self::COOKIE) !== null) {
            $this->cookie[] = [self::COOKIE, null]; // ended, another session's, tampered or not a shop: cleared
        }
        if ($asked !== null) {
            return [$asked === self::ALL ? null : (int) $asked, null]; // a drill link: this page only
        }
        if ($kept !== null) {
            return [$kept[0] === self::ALL ? null : (int) $kept[0], null];
        }
        $d = $this->defaultShop();
        return [in_array($d, $ids, true) ? $d : null, null];
    }

    /**
     * The value a link carries for the shop shown ($shop null: all shops): the id, or `all` for a person with a shop shown first (so the link
     * never lands on that shop instead), else nothing (as today).
     */
    public function param(?int $shop): int|string|null
    {
        return $shop ?? ($this->hasDefault() ? self::ALL : null);
    }

    /** The value of the options form's "All shops": `all` for a person with a shop shown first, else '' (as today). */
    public function allValue(): string
    {
        return $this->hasDefault() ? self::ALL : '';
    }

    /**
     * The switch's token for $choice (a shop id, `all`, or FORM for the options form's select) in this session; null for a person with no
     * shop shown first (nothing to keep: the switch is an ordinary link).
     */
    public function pick(int|string $choice): ?string
    {
        $who = $this->ctx->who;
        if ($who === null || !$this->hasDefault()) {
            return null;
        }
        $t = $this->nowMs();
        return $t . '.' . substr($this->mac('cw_pick|' . $who->sessionId . '|' . $choice . '|' . $t), 0, 32);
    }

    /** $res with the cookie changes this request decided (a kept choice moved on, set or cleared). */
    public function finish(HtmlResponse $res): HtmlResponse
    {
        foreach ($this->cookie as $c) {
            [$name, $value] = $c;
            $res = $value === null ? $res->withoutCookie($name, $this->ctx->req->secure)
                : $res->withCookie($name, (string) $value, $this->ctx->req->secure, $c[2] ?? max(60, $this->minutes() * 60));
        }
        $this->cookie = [];
        return $res;
    }

    /**
     * $res with the kept shop cleared when the browser sent one (sign-out and every session replacement: a sign-in, a finished set-up, a password
     * change). A browser that holds none gets no extra header (the Codex review of stage A, L8: everyone else's answers as before).
     */
    public static function clear(HtmlResponse $res, UiRequest $req): HtmlResponse
    {
        foreach ([self::COOKIE, self::USED] as $name) {
            $res = $req->cookie($name) === null ? $res : $res->withoutCookie($name, $req->secure);
        }
        return $res;
    }

    /**
     * A Profit page shown (any of them, a record's page too): a kept shop that is still honoured lives on, its end moved on (the Codex review of
     * stage A, L6: the 30 minutes are of USE of the Profit pages, not only of the pages with a shop filter). Nothing for a person with no shop
     * shown first, nothing when this request already decided the cookie (resolve()).
     */
    public function renew(): void
    {
        if ($this->cookie !== [] || !$this->hasDefault() || $this->minutes() === 0) {
            return;
        }
        $kept = $this->kept(null);
        if ($kept !== null) {
            $this->keep($kept[0], $this->now() + $this->minutes() * 60);
        }
    }

    /** The minutes a picked shop stays (profit.shop_choice_minutes, 0-240; missing or unreadable: 30). */
    private function minutes(): int
    {
        if ($this->minutes === null) {
            $raw = $this->ctx->db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? AND value_type = 'int'", [self::SETTING]);
            $rule = Settings::RULES[self::SETTING];
            $v = is_string($raw) && preg_match('/^\d{1,3}$/D', trim($raw)) === 1 ? (int) trim($raw) : 30;
            $this->minutes = $v < (int) $rule['min'] || $v > (int) $rule['max'] ? 30 : $v;
        }
        return $this->minutes;
    }

    /**
     * The shop the address names: an id of $ids as text, `all`, or null (nothing, or not one of the page's shops).
     *
     * @param list<int> $ids
     */
    private static function parse(mixed $raw, array $ids): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        if ($raw === self::ALL) {
            return self::ALL;
        }
        $id = UiRequest::id($raw);
        return $id !== null && in_array($id, $ids, true) ? (string) $id : null;
    }

    /**
     * The time (ms) of a switch token that works now, else null: drawn for THIS session and for $choice (or the form's "*"), at most
     * PICK_SECONDS ago by the server's clock, and after the last token used in this session (cw_pick; astra 25).
     */
    private function validPick(string $pick, string $choice): ?int
    {
        $who = $this->ctx->who;
        if ($who === null || !$this->hasDefault() || preg_match('/^([1-9][0-9]{0,15})\.([0-9a-f]{32})$/D', $pick, $m) !== 1) {
            return null;
        }
        $t = (int) $m[1];
        $now = $this->nowMs();
        if ($t > $now + 5000 || $now - $t > self::PICK_SECONDS * 1000 || $t <= $this->usedAt()) {
            return null;
        }
        foreach ([$choice, self::FORM] as $c) {
            if (hash_equals(substr($this->mac('cw_pick|' . $who->sessionId . '|' . $c . '|' . $t), 0, 32), $m[2])) {
                return $t;
            }
        }
        return null;
    }

    /** The time (ms) of the last switch token used in this session (the cookie cw_pick, its mac fitting the session), 0 when none. */
    private function usedAt(): int
    {
        $raw = $this->ctx->req->cookie(self::USED);
        $who = $this->ctx->who;
        if ($who === null || !is_string($raw) || preg_match('/^([1-9][0-9]{0,15})\.([0-9a-f]{64})$/D', $raw, $m) !== 1) {
            return 0;
        }
        return hash_equals($this->mac('cw_pick_used|' . $who->sessionId . '|' . $m[1]), $m[2]) ? (int) $m[1] : 0;
    }

    /** An HMAC (hex) with the derived key: HMAC-SHA256 of the label "cw-ui-shop-v1" under the raw ui_secret_key, never the key itself (Fable L4). */
    private function mac(string $text): string
    {
        if ($this->sub === null) {
            $raw = base64_decode(trim($this->key), true);
            $this->sub = hash_hmac('sha256', 'cw-ui-shop-v1', $raw === false || $raw === '' ? $this->key : $raw, true);
        }
        return hash_hmac('sha256', $text, $this->sub);
    }

    /**
     * The kept choice of the cookie when it is honoured: its mac fits THIS session, its end is ahead by the server's clock, and it names a shop
     * of the page (or all); else null.
     *
     * @param list<int>|null $ids null: any shop (a renewal on a page with no shop filter)
     * @return array{0: string, 1: int}|null
     */
    private function kept(?array $ids): ?array
    {
        if (!$this->keptRead) {
            $this->keptRead = true;
            $raw = $this->ctx->req->cookie(self::COOKIE);
            $who = $this->ctx->who;
            if ($who !== null && is_string($raw) && preg_match('/^(all|[1-9][0-9]{0,5})\.([1-9][0-9]{0,11})\.([0-9a-f]{64})$/D', $raw, $m) === 1) {
                $mac = $this->mac('cw_shop|' . $who->sessionId . '|' . $m[1] . '|' . $m[2]);
                if (hash_equals($mac, $m[3]) && (int) $m[2] > $this->now() && (int) $m[2] <= $this->now() + 240 * 60) {
                    $this->kept = [$m[1], (int) $m[2]];
                }
            }
        }
        if ($this->kept === null || ($ids !== null && $this->kept[0] !== self::ALL && !in_array((int) $this->kept[0], $ids, true))) {
            return null;
        }
        return $this->kept;
    }

    /** Keeps $choice until $end (the cookie set on finish()). */
    private function keep(string $choice, int $end): void
    {
        $who = $this->ctx->who;
        if ($who === null) {
            return;
        }
        $mac = $this->mac('cw_shop|' . $who->sessionId . '|' . $choice . '|' . $end);
        // the kept shop replaces any earlier change of it; a used token's mark (cw_pick) stays on the answer
        $this->cookie = [...array_values(array_filter($this->cookie, static fn (array $c): bool => $c[0] !== self::COOKIE)), [self::COOKIE, $choice . '.' . $end . '.' . $mac]];
    }

    private function now(): int
    {
        return self::$clock !== null ? (int) (self::$clock)() : time();
    }

    /** The server's clock in milliseconds (a switch token's time). */
    private function nowMs(): int
    {
        return self::$clock !== null ? (int) (self::$clock)() * 1000 : (int) floor(microtime(true) * 1000);
    }

    /** The request's own address without `pick` (the 303 of a switch taken: the address bar, back button and bookmarks never hold it). */
    private static function withoutPick(UiRequest $req): string
    {
        $q = $req->query;
        unset($q[self::PICK]);
        $qs = http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        return $req->path . ($qs === '' ? '' : '?' . $qs);
    }
}
