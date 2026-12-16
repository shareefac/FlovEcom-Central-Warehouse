<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Tests\Support\ChatTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1271 PLAN 4.1, 4.13, 7.3 (ChatScreensTest): the bubble is drawn only for a signed-in chat person while chat.mode is on (never in the
 * forced password change, never for an account in reset, a placeholder, signed out), with everything the script needs printed on it and
 * nothing private; the business owner's job gets it (Q1 yes); its form carries the session's token; one statement a page.
 */
final class ChatScreensTest extends ChatTestCase
{
    private static function widget(UiResponse $r): ?\DOMElement
    {
        $n = (new \DOMXPath($r->dom()))->query('//*[@data-chat]');
        self::assertLessThanOrEqual(1, $n->length, 'one widget a page');
        $el = $n->item(0);
        return $el instanceof \DOMElement ? $el : null;
    }

    public function testTheBubbleIsDrawnWithEverythingTheScriptNeeds(): void
    {
        $u = $this->person('buyer', 'Bea');
        $web = $this->in($u);
        $page = $web->get('/ui/');
        self::assertSame(200, $page->status);
        $w = self::widget($page);
        self::assertNotNull($w);
        self::assertTrue($w->hasAttribute('hidden'), 'hidden until the script starts it');
        foreach (['poll' => '/ui/chat/poll', 'people' => '/ui/chat/people', 'history' => '/ui/chat/history', 'send' => '/ui/chat/send', 'edit' => '/ui/chat/edit',
            'delete' => '/ui/chat/delete', 'read' => '/ui/chat/read', 'ticket' => '/ui/chat/ticket', 'file' => '/ui/chat/file', 'go' => '/ui/chat/go'] as $k => $url) {
            self::assertSame($url, $w->getAttribute('data-chat-' . $k));
        }
        self::assertSame((string) $u['id'], $w->getAttribute('data-chat-me'));
        self::assertSame(['15000', '4000', '60000'], [$w->getAttribute('data-chat-shut-ms'), $w->getAttribute('data-chat-open-ms'), $w->getAttribute('data-chat-hidden-ms')]);
        self::assertSame(['600', '2000', (string) \CW\Ui\UiRequest::MAX_UPLOAD_BYTES], [$w->getAttribute('data-chat-edit-s'), $w->getAttribute('data-chat-max-chars'),
            $w->getAttribute('data-chat-max-bytes')]);
        self::assertSame((string) (30 * 60 * 1000), $w->getAttribute('data-chat-privacy-ms'), 'H7: the session\'s idle limit, the page\'s privacy time');
        foreach (['idle-ms', 'active-ms', 'max-ms', 'slow-ms', 'jitter-ms'] as $k) {
            self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $w->getAttribute('data-chat-' . $k), $k);
        }
        self::assertMatchesRegularExpression('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/', $w->getAttribute('data-chat-today'), 'today in the UK');
        // the prefixes this reader may open: exactly those whose page the buyer's job opens (orders and items, here)
        $prefixes = explode(' ', $w->getAttribute('data-chat-prefixes'));
        $want = array_keys(array_filter(\CW\Chat\ChatLinks::TYPES, static fn (string $perm): bool => \CW\Auth\Permissions::can(['buyer'], $perm)));
        $want[] = 'CW';
        self::assertSame($want, $prefixes);
        self::assertContains('PO', $prefixes);
        foreach (Words::CHAT as $code => $text) {
            self::assertSame($text, $w->getAttribute('data-chat-w-' . str_replace('_', '-', $code)), $code);
        }
        foreach (Words::CHAT_ERROR as $code => $text) {
            self::assertSame($text, $w->getAttribute('data-chat-e-' . str_replace('_', '-', $code)), $code);
        }
        // the form carries the session's token; the box keeps to the longest message; the panel is a dialog that is not modal
        $xp = new \DOMXPath($page->dom());
        self::assertSame($this->chatToken($web), $xp->evaluate('string(//form[@data-chat-form]/input[@name="csrf"]/@value)'));
        self::assertSame('2000', $xp->evaluate('string(//textarea[@data-chat-text]/@maxlength)'));
        self::assertSame(['dialog', 'false'], [$xp->evaluate('string(//*[@data-chat-panel]/@role)'), $xp->evaluate('string(//*[@data-chat-panel]/@aria-modal)')]);
        self::assertSame(0, $xp->query('//*[@data-chat]//script | //*[@data-chat]//*[@style] | //*[@data-chat]//*[starts-with(name(@*), "on")]')->length, 'nothing inline (CSP)');
        // nothing private on the page: no message, no name of a chat
        $this->chatSend($this->in($this->person('viewer', 'Olu')), 'p' . $u['id'], 'Words only for Bea 8812');
        self::assertStringNotContainsString('8812', $web->get('/ui/')->body);
    }

    public function testNotDrawnWhenOffSignedOutInTheForcedPasswordChangeOrNotAChatPerson(): void
    {
        $u = $this->person('viewer', 'Vic');
        $web = $this->in($u);
        self::assertNotNull(self::widget($web->get('/ui/')));
        self::chatSetting('chat.mode', '"off"');
        self::assertNull(self::widget($web->get('/ui/')), 'chat.mode off');
        self::chatSetting('chat.mode', '"on"');
        self::assertNull(self::widget($this->browser()->get('/ui/login')), 'signed out');
        $forced = $this->uiUser('viewer', true);
        $fw = $this->signIn($forced, $this->browser(), '/ui/password');
        $pw = $fw->get('/ui/password');
        self::assertSame(200, $pw->status);
        self::assertNull(self::widget($pw), 'the forced password change');
        self::$db->exec("UPDATE staff_user SET totp_state = 'reset' WHERE id = ?", [$u['id']]);
        self::assertNull(self::widget($web->get('/ui/')), 'an account in reset is not a chat person');
        self::$db->exec("UPDATE staff_user SET totp_state = 'own', email = 'vic@chat.invalid' WHERE id = ?", [$u['id']]);
        self::assertNull(self::widget($web->get('/ui/')), 'a placeholder');
    }

    public function testTheBusinessOwnersJobSeesTheBubbleAndOnlyThat(): void
    {
        $salman = $this->ownerUser();
        $web = $this->signIn($salman, $this->browser());
        $page = $web->get('/ui/profit/dashboard');
        self::assertSame(200, $page->status, $page->describe());
        $w = self::widget($page);
        self::assertNotNull($w, 'Q1 yes: Salman is in the chat');
        self::assertSame('', $w->getAttribute('data-chat-prefixes'), 'he opens none of the numbered pages');
    }

    public function testThePageCostsOneStatementForTheChat(): void
    {
        $u = $this->person('viewer', 'Sid');
        $web = $this->in($u);
        // the kernel's own connection's statements, as MySQL counts them (SHOW is none of them)
        $selects = static fn (): int => (int) (self::$appDb->one("SHOW SESSION STATUS LIKE 'Com_select'")['Value'] ?? 0);
        $count = function () use ($web, $selects): int {
            $c0 = $selects();
            $web->get('/ui/password');
            return $selects() - $c0;
        };
        $on = $count();
        self::chatSetting('chat.mode', '"off"');
        $off = $count();
        self::assertSame($on, $off, 'on or off: the same one read (settings and the person\'s row, by primary key)');
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Chat/ChatWidget.php');
        self::assertSame(1, substr_count($src, '$db->'), 'ChatWidget::frame makes one statement');
    }

    /** The owner's look, 16 Dec 2026: the empty one-row box shows its placeholder on one line (cut with an ellipsis), and no scrollbar while it is one row. */
    public function testTheEmptyBoxShowsItsPlaceholderOnOneLine(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/ui/assets/app.css');
        self::assertSame(1, preg_match('/^\.chat-compose textarea::placeholder \{([^}]*)\}/m', $css, $p), 'a rule for the placeholder');
        foreach (['white-space: nowrap', 'overflow: hidden', 'text-overflow: ellipsis'] as $want) {
            self::assertStringContainsString($want, $p[1]);
        }
        self::assertSame(1, preg_match('/^\.chat-compose textarea \{([^}]*)\}/m', $css, $t));
        self::assertStringContainsString('overflow-y: hidden', $t[1], 'no scrollbar while the text fits (the script turns it on past the box\'s height)');
    }

    /** The look's review: my Edit and Delete icons take their own room in the time line (no negative margin above or below: never over the text). */
    public function testTheIconsNeverOverlapTheTextAbove(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/ui/assets/app.css');
        self::assertSame(1, preg_match('/^\.chat-tools \{([^}]*)\}/m', $css, $r));
        self::assertDoesNotMatchRegularExpression('/margin:\s*-|margin-(top|bottom):\s*-/', $r[1], 'no negative margin on top or bottom');
    }

    /** The owner on the preview (16 Dec 2026): "can make the icons smaller and increase the width on text box": the paperclip 30 px, Send 32 px (both 34 px on a phone), 4 px apart. */
    public function testTheBoxsIconsAreSmallAndTheBoxGetsTheRoom(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/ui/assets/app.css');
        $rule = static fn (string $sel): string => preg_match('/^' . preg_quote($sel, '/') . ' \{([^}]*)\}/m', $css, $m) === 1 ? $m[1] : '';
        self::assertStringContainsString('width: 30px; height: 30px;', $rule('.chat-attach'));
        self::assertStringContainsString('width: 32px; min-width: 32px; height: 32px; min-height: 32px;', $rule('.chat-send.btn'));
        self::assertStringContainsString('gap: 4px;', $rule('.chat-compose'));
        self::assertSame(1, preg_match('/@media \(max-width: 699\.98px\) \{[^@]*\.chat-attach, \.chat-send\.btn \{ width: 34px; min-width: 34px; height: 34px; min-height: 34px;/s', $css), '34 px on a phone');
    }

    public function testThePrintRuleAndThePhoneSheet(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/ui/assets/app.css');
        self::assertSame(1, preg_match('/@media print \{[^@]*\.chat-widget \{ display: none !important; \}/s', $css), 'never on paper, open or shut (H5)');
        self::assertSame(1, preg_match('/@media \(max-width: 699\.98px\) \{[^@]*\.chat-panel \{ position: fixed; inset: 0;/s', $css), 'a full-screen sheet on a phone');
        self::assertStringContainsString('body:has(.work :is(input, textarea, select):focus) .chat-bubble { display: none; }', $css, 'out of the way of the keyboard');
        self::assertStringContainsString('font: 400 16px/22px var(--font)', $css, '16 px: a phone does not zoom into the box');
        self::assertSame(1, preg_match('/\.chat-widget \{ position: fixed; right: 24px; bottom: calc\(24px \+ var\(--chat-lift, 0px\)\); z-index: 55;/', $css), 'above the bars, under the drawers');
    }
}
