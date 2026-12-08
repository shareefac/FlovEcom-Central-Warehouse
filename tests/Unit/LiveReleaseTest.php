<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Ops\LiveRelease;
use PHPUnit\Framework\TestCase;

/**
 * CW-1234 (docs/decisions.md PGL17; the Codex re-check of the release of 8 Dec 2026, previous #5): a Parcel2Go pull that started from the release
 * the rollback then switched away from (the cron dispatched it, or a person ran it, while the rollback's drain saw none) asks, under the Parcel2Go
 * lock and before it writes, whether its own code is still the live release: its folder's REVISION against the live link's. The names are
 * production's installer's (deploy/production/install_cron.sh): each release in <P>-releases/<commit>, the live link <P>.
 */
final class LiveReleaseTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testTheLiveLinkIsNamedAsTheInstallerNamesIt(): void
    {
        $sh = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/production/install_cron.sh');
        self::assertStringContainsString("\nreleases=\$R/opt/cw-prod-releases\n", $sh, 'the installer builds each release in /opt/cw-prod-releases/<commit>');
        self::assertStringContainsString("\nlive=\$R/opt/cw-prod\n", $sh, '... and points /opt/cw-prod at the live one');
        self::assertStringContainsString('cd /opt/cw-prod && timeout 300 php bin/p2g_pull.php', (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/production/cw-prod.cron'));
        self::assertSame('/opt/cw-prod', LiveRelease::link('/opt/cw-prod-releases/' . self::A));
        self::assertSame('/tmp/x/cw-prod', LiveRelease::link('/tmp/x/cw-prod-releases/' . self::B));
        // not a release folder: nothing to compare with (a checkout, staging's copy, a test box slot, the kit's trial folders)
        foreach (['/opt/cw-staging', '/opt/cw-p2lbl', '/root/cw_work/cw1234_p2g_labels/wt', '/opt/cw-pk/releases/' . self::A, '/opt/-releases/' . self::A, '/', '/opt'] as $dir) {
            self::assertNull(LiveRelease::link($dir), $dir);
        }
    }

    public function testTheCodeIsTheLiveReleaseOnlyWhileTheLinkNamesItsRevision(): void
    {
        $root = sys_get_temp_dir() . '/cw_pgl17_' . bin2hex(random_bytes(6));
        $rel = "{$root}/cw-x-releases";
        $a = "{$rel}/" . self::A;
        $b = "{$rel}/" . self::B;
        self::assertTrue(mkdir($a, 0700, true) && mkdir($b, 0700));
        try {
            file_put_contents("{$a}/REVISION", self::A . "\n");
            file_put_contents("{$b}/REVISION", self::B . "\n");
            symlink($a, "{$root}/cw-x");
            self::assertSame(self::A, LiveRelease::revision("{$root}/cw-x"));
            self::assertNull(LiveRelease::gone($a), 'A is live: its pull goes on');
            self::switchTo($root, $b);
            self::assertSame('this code is release aaaaaaaaaaaa, the live one bbbbbbbbbbbb', LiveRelease::gone($a), 'the rollback switched: A does nothing');
            self::assertNull(LiveRelease::gone($b));
            self::assertNull(LiveRelease::gone("{$root}/cw-x"), 'started through the link: the folder it resolves to');
            // the live link gone, or a REVISION that is not a whole commit: never "live"
            unlink("{$root}/cw-x");
            self::assertSame("the live release {$root}/cw-x has no REVISION CW can read", LiveRelease::gone($a));
            symlink($a, "{$root}/cw-x");
            file_put_contents("{$a}/REVISION", "aaaa\n");
            self::assertNotNull(LiveRelease::gone($a));
            unlink("{$a}/REVISION");
            self::assertSame("this code's release folder {$a} has no REVISION", LiveRelease::gone($a));
            // not run from a release folder: null (nothing to compare with)
            self::assertNull(LiveRelease::gone($root));
        } finally {
            foreach (["{$a}/REVISION", "{$b}/REVISION", "{$root}/cw-x"] as $f) {
                if (is_link($f) || is_file($f)) {
                    unlink($f);
                }
            }
            foreach ([$a, $b, $rel, $root] as $d) {
                if (is_dir($d)) {
                    rmdir($d);
                }
            }
        }
    }

    /** The link switched as the rollback switches it (a new link renamed over the old). */
    private static function switchTo(string $root, string $to): void
    {
        symlink($to, "{$root}/cw-x.next");
        rename("{$root}/cw-x.next", "{$root}/cw-x");
    }
}
