<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OrdersOnly;

use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\TestDb;

/**
 * Codex final review #1 (CW-1145, docs/decisions.md HY11, HY22): the release as PRODUCTION assembles it - this tree with every path the two
 * packaging scripts leave out removed (deploy/production/push_code.sh and install_cron.sh: their `--exclude=/<path>` options, read from the
 * scripts, so a change there is followed here) and the box's own vendor/ - holds every file the go-live kit's finance gate and check tool
 * need: bin/hayati_check.php --finance and bin/finance_fingerprint.php run from it, print the same bytes as the tree, and none of it reaches
 * into tools/ or tests/ (they are not there).
 */
final class ReleasePackagingTest extends IntegrationTestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @param list<string> $cmd @return array{code: int, out: string, err: string} */
    private static function proc(array $cmd, string $cwd): array
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
    }

    public function testTheReleaseAsProductionAssemblesItRunsTheFinanceGateAndTheCheckTool(): void
    {
        $root = dirname(__DIR__, 3);
        $excludes = [];
        foreach (['deploy/production/push_code.sh', 'deploy/production/install_cron.sh'] as $script) {
            preg_match_all('#--exclude=(/[A-Za-z0-9._-]+/?)#', (string) file_get_contents("{$root}/{$script}"), $m);
            self::assertNotSame([], $m[1], "{$script}: its excludes");
            array_push($excludes, ...$m[1]);
        }
        $excludes = array_values(array_unique($excludes));
        self::assertContains('/tools/', $excludes, 'production leaves tools/ out');
        self::assertContains('/tests/', $excludes, 'and tests/');
        $this->dir = sys_get_temp_dir() . '/cw-hyrelease-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $cmd = ['rsync', '-a', '--exclude=/vendor/'];
        foreach ($excludes as $e) {
            $cmd[] = '--exclude=' . $e;
        }
        array_push($cmd, $root . '/', $this->dir . '/');
        $r = self::proc($cmd, $root);
        self::assertSame(0, $r['code'], 'rsync: ' . $r['err']);
        symlink("{$root}/vendor", "{$this->dir}/vendor"); // the box's composer install
        self::assertDirectoryDoesNotExist("{$this->dir}/tools");
        self::assertDirectoryDoesNotExist("{$this->dir}/tests");
        foreach (['bin/hayati_check.php', 'bin/finance_fingerprint.php', 'src/Ops/FinanceFingerprint.php', 'src/Ops/OrdersOnlyCheck.php', 'src/OrdersOnlyCodes.php',
            'src/ChannelKind.php', 'migrations/0089_orders_only_channel.sql'] as $f) {
            self::assertFileExists("{$this->dir}/{$f}", "{$f} is in the release");
        }
        $args = ['--admin', '--db=' . TestDb::name(), '--from=2026-10-01', '--to=2026-11-29'];
        $tree = self::proc([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/hayati_check.php", '--finance', ...$args], $root);
        self::assertSame(0, $tree['code'], $tree['err']);
        foreach ([["{$this->dir}/bin/hayati_check.php", '--finance'], ["{$this->dir}/bin/finance_fingerprint.php"]] as $c) {
            $r = self::proc([PHP_BINARY, '-d', 'memory_limit=256M', ...$c, ...$args], $this->dir);
            self::assertSame(0, $r['code'], implode(' ', $c) . ' from the assembled release: ' . $r['err'] . $r['out']);
            self::assertStringEndsWith("\nok\n", $r['out']);
            self::assertSame(hash('sha256', $tree['out']), hash('sha256', $r['out']), implode(' ', $c) . ': the same bytes as the tree');
        }
    }
}
