<?php

declare(strict_types=1);

namespace CW\Tests\Tools;

use CW\Bond\BondService;
use CW\Caller;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;

/**
 * CW-1308: the server side of the key-by-key run of New take-out's scan bar (scan.js beside this file; docs/dev.md says how and when): the REAL kernel on the
 * test schema answers HTTP on 127.0.0.1:18738 for CW_SECONDS, or until scan.js is done (/__stop). In no test suite: it is run by its path, on a test box only.
 * x-who: the job of the person who asks; /__api: the bond the run needs. It fails when the kernel logged a program error.
 */
final class BondScanServeTest extends KernelUiTestCase
{
    /** @var array<string, KernelBrowser> */
    private array $web = [];
    /** @var array<string, array<string, mixed>> */
    private array $users = [];

    public function testServe(): void
    {
        $srv = stream_socket_server('tcp://127.0.0.1:18738', $no, $msg);
        self::assertNotFalse($srv, $msg);
        $end = time() + (int) (getenv('CW_SECONDS') ?: 600);
        fwrite(STDERR, "\nSERVING\n");
        $n = 0;
        while (time() < $end) {
            $c = @stream_socket_accept($srv, 5);
            if ($c === false) {
                continue;
            }
            stream_set_timeout($c, 10);
            $head = '';
            while (!str_contains($head, "\r\n\r\n") && ($l = fgets($c)) !== false) {
                $head .= $l;
            }
            if (preg_match('#^(GET|POST) (\S+) HTTP#', $head, $m) !== 1) {
                fclose($c);
                continue;
            }
            $h = [];
            foreach (explode("\r\n", $head) as $l) {
                if (str_contains($l, ':')) {
                    [$k, $v] = explode(':', $l, 2);
                    $h[strtolower(trim($k))] = trim($v);
                }
            }
            $len = (int) ($h['content-length'] ?? 0);
            $body = '';
            while (strlen($body) < $len && !feof($c) && ($p = fread($c, $len - strlen($body))) !== false && $p !== '') {
                $body .= $p;
            }
            $n++;
            $path = (string) parse_url($m[2], PHP_URL_PATH);
            if ($path === '/__stop') {
                self::answer($c, 200, ['content-type' => 'text/plain'], 'bye');
                break;
            }
            try {
                if ($path === '/__api') {
                    self::answer($c, 200, ['content-type' => 'application/json'], json_encode($this->api(json_decode($body, true, 64, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR));
                    continue;
                }
                parse_str((string) parse_url($m[2], PHP_URL_QUERY), $q);
                parse_str($body, $post);
                $w = $this->who($h['x-who'] ?? 'stock_controller');
                $r = $m[1] === 'GET' ? $w->send('GET', $path, $q, []) : $w->send('POST', $path, $q, $post, ['content-type' => 'application/x-www-form-urlencoded', 'accept' => $h['accept'] ?? 'text/html']);
                self::answer($c, $r->status, array_filter(['content-type' => (string) $r->header('content-type'), 'location' => $r->location()]), $r->body);
            } catch (\Throwable $e) {
                fwrite(STDERR, "\nBRIDGE {$m[1]} {$m[2]}: " . get_class($e) . ' ' . substr($e->getMessage(), 0, 400) . "\n");
                self::answer($c, 599, ['content-type' => 'text/plain'], get_class($e) . ': ' . $e->getMessage());
            }
        }
        $errors = array_values(array_filter(self::$log, static fn (string $l): bool => str_contains($l, 'Error') || str_contains($l, 'Exception')));
        fwrite(STDERR, "\nserved {$n}; program errors in the log: " . count($errors) . ' ' . json_encode(array_slice($errors, 0, 5)) . "\n");
        self::assertSame([], $errors);
    }

    /** @param resource $c @param array<string, string> $headers */
    private static function answer($c, int $status, array $headers, string $body): void
    {
        $out = "HTTP/1.1 {$status} X\r\nconnection: close\r\ncontent-length: " . strlen($body) . "\r\n";
        foreach ($headers as $k => $v) {
            $out .= "{$k}: {$v}\r\n";
        }
        $out .= "\r\n" . $body;
        for ($i = 0; $i < strlen($out); $i += $w) {
            $w = @fwrite($c, substr($out, $i, 65536));
            if ($w === false || $w === 0) {
                break;
            }
        }
        fclose($c);
    }

    private function who(string $role): KernelBrowser
    {
        if ($role === 'guest') {
            return $this->browser('198.51.100.39'); // signed out
        }
        if (!isset($this->web[$role])) {
            $this->users[$role] = $this->uiUser(preg_replace('/\d+$/', '', $role));
            $this->web[$role] = $this->signIn($this->users[$role], $this->browser('198.51.100.' . (40 + count($this->web))));
        }
        return $this->web[$role];
    }

    private function svc(): BondService
    {
        return new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
    }

    private static function place(string $code): int
    {
        return (int) self::$db->value('SELECT id FROM bond_place WHERE code = ?', [$code]);
    }

    /** @param array<string, mixed> $a @return mixed */
    private function api(array $a): mixed
    {
        $sys = Caller::system('bond_e2e');
        switch ($a['op']) {
            case 'bond':
                $this->svc()->createWarehouse($sys, 'BOND', 'Bonded warehouse', 'the HMRC trial');
                $this->svc()->addBay($sys, 'A', 3, 0, 'the first bay');
                $this->svc()->splitLevel($sys, self::place('A1'), 3, 'three flavours');
                return true;
            case 'bay':
                $this->svc()->addBay($sys, $a['bay'], $a['levels'], $a['lines'], 'more places');
                return true;
            case 'item':
                $sku = $this->item('strict', $a['here'], $a['name']);
                if (isset($a['barcode'])) {
                    self::$db->exec("INSERT INTO sku_barcode (barcode, sku_id, source) VALUES (?, ?, 'test')", [$a['barcode'], $sku]);
                }
                if ($a['allow'] ?? true) {
                    $this->svc()->admit($sys, $sku);
                }
                return $sku;
            case 'putin':
                return $this->svc()->putIn($sys, bin2hex(random_bytes(16)), [['sku_id' => $a['sku'], 'place_id' => self::place($a['place']), 'qty' => $a['qty']]], $a['reason'] ?? null)['doc_id'];
            case 'count':
                return $this->svc()->openCount($sys, bin2hex(random_bytes(16)), self::place($a['place']))['doc_id'];
            case 'abandon':
                $this->svc()->abandonCount($sys, $a['doc'], 1, 'the run');
                return true;
            case 'held':
                return (int) (self::$db->value('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ?', [self::place($a['place']), $a['sku']]) ?? 0);
            case 'lines':
                return array_map(static fn (array $r): string => $r['name'] . ' ' . ($r['f'] ?? '-') . '>' . ($r['t'] ?? '-') . ' ' . $r['qty'], self::$db->all('SELECT k.name, f.code AS f, t.code AS t, l.qty FROM bond_line l JOIN sku k ON k.id = l.sku_id '
                    . 'LEFT JOIN bond_place f ON f.id = l.from_place_id LEFT JOIN bond_place t ON t.id = l.to_place_id WHERE l.doc_id = (SELECT MAX(id) FROM bond_doc WHERE kind = ?) ORDER BY l.line_no', [$a['kind']]));
            case 'off':
                $this->svc()->setPlaceActive($sys, self::place($a['place']), false, 'not used');
                return true;
            case 'docs':
                return (int) self::$db->value('SELECT COUNT(*) FROM bond_doc');
        }
        throw new \LogicException('op ' . $a['op']);
    }
}
