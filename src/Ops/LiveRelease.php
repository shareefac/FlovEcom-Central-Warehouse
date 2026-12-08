<?php

declare(strict_types=1);

namespace CW\Ops;

/**
 * Is the code that runs still the live release? (CW-1234, docs/decisions.md PGL17; the Codex re-check of the release of 8 Dec 2026, previous #5.)
 * Production's installer (deploy/production/install_cron.sh) builds each release whole in <P>-releases/<commit> (its REVISION file, the commit,
 * written last) and points the live link <P> at the one the crons and the web server run: /opt/cw-prod-releases/<commit> and /opt/cw-prod. PHP
 * runs a script with its links resolved (__DIR__ is the release folder), so a job started through /opt/cw-prod keeps running the code of its own
 * release folder after the link was switched to another release (a rollback). Such a job asks gone() before it writes (bin/p2g_pull.php, under the
 * Parcel2Go lock). Code that does not run from such a folder (a checkout, staging's copy, a test box slot) has nothing to compare with.
 */
final class LiveRelease
{
    /** The live link of a release folder <P>-releases/<name> (the installer's names), or null: $own is no such folder. */
    public static function link(string $own): ?string
    {
        $own = rtrim($own, '/');
        $parent = dirname($own);
        if ($own === '' || $parent === $own || preg_match('/^(.+)-releases$/D', basename($parent), $m) !== 1) {
            return null;
        }
        return rtrim(dirname($parent), '/') . '/' . $m[1];
    }

    /** A folder's REVISION as the installer writes it (its first line: a whole commit id), or null when there is none or it is not one. */
    public static function revision(string $dir): ?string
    {
        $h = @fopen($dir . '/REVISION', 'rb');
        if ($h === false) {
            return null;
        }
        $line = fgets($h, 128);
        fclose($h);
        $line = is_string($line) ? rtrim($line, "\r\n") : '';
        return preg_match('/^[0-9a-f]{40}$/D', $line) === 1 ? $line : null;
    }

    /**
     * Why the code in $own is NOT the live release (its folder's REVISION is not the live link's, or either cannot be read), or null: it is, or
     * it does not run from a release folder at all (nothing to compare with).
     */
    public static function gone(string $own): ?string
    {
        $real = realpath($own);
        $own = $real === false ? $own : $real;
        $link = self::link($own);
        if ($link === null) {
            return null;
        }
        $mine = self::revision($own);
        if ($mine === null) {
            return "this code's release folder {$own} has no REVISION";
        }
        $live = self::revision($link);
        if ($live === null) {
            return "the live release {$link} has no REVISION CW can read";
        }
        return $mine === $live ? null : sprintf('this code is release %s, the live one %s', substr($mine, 0, 12), substr($live, 0, 12));
    }
}
