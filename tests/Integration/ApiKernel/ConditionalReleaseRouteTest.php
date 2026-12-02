<?php

declare(strict_types=1);

namespace CW\Tests\Integration\ApiKernel;

use CW\Tests\Support\ApiKernelTestCase;

/**
 * CW-1193 (docs/decisions.md RV1-RV6) through the API kernel: every reserve answer says the reservation's `revision`; a release may name
 * `expected_revision` (an integer >= 1): when the reservation moved past it, 409 reservation_changed and nothing released, its data the
 * current status, attempt and revision; without it a release is what it always was.
 */
final class ConditionalReleaseRouteTest extends ApiKernelTestCase
{
    public function testAReleaseCanBeConditionalOnTheRevisionTheShopLastSaw(): void
    {
        [$site, $key] = $this->apiSite('vpg', 'live');
        $sku = $this->item('strict', 5);
        $this->listing($site, 'V1', $sku);
        $order = ['order_ref' => '9', 'lines' => [self::line('V1', 'a')]];
        self::assertSame(1, self::data($this->call('POST', '/v1/reservations', $key, $order), 201)['revision']);
        self::assertSame(2, self::data($this->call('POST', '/v1/reservations', $key, $order), 200)['revision'], 'the extension');
        // R2 (Codex R2 #9): a PRESENT field that is no positive integer - null included - is a 400, never a release as before
        foreach (['2', 0, -1, 1.5, true, null, [], ''] as $bad) {
            $env = self::envelope($this->call('POST', '/v1/reservations/9/release', $key, ['attempt' => 1, 'expected_revision' => $bad]), 400, 'bad_request');
            self::assertSame(['ok' => false, 'data' => ['field' => 'expected_revision'],
                'error' => ['code' => 'bad_request', 'message' => 'expected_revision must be an integer >= 1']], $env, (string) json_encode($bad));
        }
        $this->assertBal(5, 0, 1, $sku);
        $env = self::envelope($this->call('POST', '/v1/reservations/9/release', $key, ['attempt' => 1, 'expected_revision' => 1]), 409, 'reservation_changed');
        self::assertSame(['attempt' => 1, 'expected_revision' => 1, 'expires_at' => $env['data']['expires_at'] ?? 'missing', 'order_ref' => '9', 'revision' => 2,
            'status' => 'held'], $env['data']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/D', (string) $env['data']['expires_at'], 'R2: the hold\'s real expiry, UTC');
        self::assertSame('the reservation changed after that revision (an extension, a new attempt, a commit or an expiry): nothing was released',
            $env['error']['message']);
        $this->assertBal(5, 0, 1, $sku);
        $d = self::data($this->call('POST', '/v1/reservations/9/release', $key, ['attempt' => 1, 'expected_revision' => 2]));
        self::assertSame(['released', 'released', 3], [$d['result'], $d['status'], $d['revision']]);
        $this->assertBal(5, 0, 0, $sku);
        // without the field (an older connector): as before
        self::data($this->call('POST', '/v1/reservations', $key, ['order_ref' => '10', 'lines' => [self::line('V1', 'b')]]), 201);
        $d = self::data($this->call('POST', '/v1/reservations/10/release', $key, ['attempt' => 1]));
        self::assertSame(['released', 2], [$d['result'], $d['revision']]);
    }
}
