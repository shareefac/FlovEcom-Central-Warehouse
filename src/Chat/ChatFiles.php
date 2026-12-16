<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Ai\DocumentReader;
use CW\Config;
use CW\CwException;
use CW\Db;
use CW\Files\FileStore;

/**
 * The chat's photos and files (PLAN 2.5-2.7; the plan review's H8, H11, H12, M13-M15). They cannot go in the document store (append-only,
 * kept 7 years, shared by sha256: F1), so they have their own deletable folder, as the Claude reader has its spool:
 *
 *   folder   CW_CHAT_DIR (tests), else app.env chat_dir, else /var/lib/cw/chat (www-data, 0700). check() before any write or delete: the
 *            path is its own realpath (no link anywhere in it), a folder only its owner can open, never equal to, inside or around the
 *            document store, the Claude reader's spool, the code or a web root, and it holds the marker `.cw-chat-owner` naming this schema
 *            (made by the go-live kit). Unmarked or wrong: nothing is written or deleted there.
 *   names    chat-<32 hex> (a file), chat-<32 hex>-t (its thumbnail), <name>.part while writing. The Claude reader's sweep touches only bare
 *            32-hex names and the chat's only chat- names: neither can remove the other's files.
 *   types    sniffed from the bytes (finfo; never the name or the browser): photos JPEG, PNG, WebP; files PDF, XLSX, DOCX, CSV, TXT. EVERY
 *            ZIP file is opened (bounded) and must be exactly a clean workbook or exactly a clean document: no macro part or macro type, no
 *            ActiveX, no external link part, no embedded object, no doubt (B1 found finfo calls an .xlsm a plain workbook). Legacy .xls /
 *            .doc (OLE) are refused with "save it as .xlsx / .docx"; HEIC with "send it as a JPEG"; anything else in words.
 *   storing  the bytes go to <name>.part (0600), are flushed to disk, then renamed; the sha256 of the bytes ON DISK is kept, and a download
 *            serves only a regular file of that size and digest.
 *   thumbs   a photo's thumbnail at upload, at most 480 px, JPEG, when PHP has GD and the photo is at most 25 megapixels (its size is read
 *            first, without decoding). Production has no GD today (CH31): photos then show as a card that loads the photo on a click.
 */
final class ChatFiles
{
    public const DEFAULT_DIR = '/var/lib/cw/chat';
    public const CONFIG_KEY = 'chat_dir';
    public const MARKER = '.cw-chat-owner';
    public const NAME = '/^chat-[0-9a-f]{32}(-t)?$/D';
    private const SWEEPABLE = '/^chat-[0-9a-f]{32}(-t)?(\.part)?$/D';

    /** The sniffed types allowed, with the download's suffix and the kind (B1: the box's libmagic 5.45, the same as production). */
    public const TYPES = [
        'image/jpeg' => ['ext' => 'jpg', 'kind' => 'photo'],
        'image/png' => ['ext' => 'png', 'kind' => 'photo'],
        'image/webp' => ['ext' => 'webp', 'kind' => 'photo'],
        'application/pdf' => ['ext' => 'pdf', 'kind' => 'file'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['ext' => 'xlsx', 'kind' => 'file'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['ext' => 'docx', 'kind' => 'file'],
        'text/csv' => ['ext' => 'csv', 'kind' => 'file'],
        'text/plain' => ['ext' => 'txt', 'kind' => 'file'],
    ];
    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    private const WORKBOOK_MAIN = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
    private const DOCUMENT_MAIN = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';
    /** The Office check's bounds (as Output\XlsxReader's): entries, all bytes unpacked, the parts list's size, one entry's packing ratio. */
    private const ZIP_ENTRIES = 2000;
    private const ZIP_TOTAL = 314_572_800;
    private const ZIP_TYPES_BYTES = 1_048_576;
    private const ZIP_RATIO = 1000;

    /** Tests switch GD off (null: as PHP has it). */
    public static ?bool $gd = null;

    /** The folder the configuration names (PLAN 2.6). */
    public static function dir(): string
    {
        $dir = getenv('CW_CHAT_DIR');
        if (!is_string($dir) || $dir === '') {
            try {
                $dir = Config::loadApp()->get(self::CONFIG_KEY); // app.env only: the web's workers cannot read db.env
            } catch (\Throwable) {
                $dir = null;
            }
        }
        return is_string($dir) && trim($dir) !== '' ? rtrim(trim($dir), '/') : self::DEFAULT_DIR;
    }

    /**
     * The folder checks (PLAN 2.6; also the go-live kit's): null when $dir may be written and deleted in, else why not: chat_folder (missing,
     * a link in its path, open to others, or overlapping another store, the code or a web root) or chat_folder_unmarked.
     *
     * @param list<string>|null $others the places to keep clear of (null: others(), from the configuration)
     */
    public static function check(Db $db, ?string $dir = null, ?array $others = null): ?string
    {
        $dir ??= self::dir();
        clearstatcache(true, $dir); // the folder as it is now (its mode may have changed since this process last looked)
        if ($dir === '' || $dir[0] !== '/' || !is_dir($dir) || realpath($dir) !== $dir) {
            return 'chat_folder';
        }
        $perms = @fileperms($dir);
        // only its owner may open it; the owner is the process (the web's www-data), or the process is root (the nightly clean-up's cron)
        $euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($perms === false || ($perms & 0077) !== 0 || ($euid !== null && $euid !== 0 && @fileowner($dir) !== $euid)) {
            return 'chat_folder';
        }
        foreach ($others ?? self::others() as $other) {
            if ($dir === $other || str_starts_with($dir . '/', $other . '/') || str_starts_with($other . '/', $dir . '/')) {
                return 'chat_folder';
            }
        }
        $marker = @file_get_contents($dir . '/' . self::MARKER, false, null, 0, 200);
        $schema = (string) $db->value('SELECT DATABASE()');
        if (!is_string($marker) || trim($marker) !== $schema || $schema === '' || is_link($dir . '/' . self::MARKER)) {
            return 'chat_folder_unmarked';
        }
        return null;
    }

    /** The places the chat folder must keep clear of (as real paths where they exist). @return list<string> */
    public static function others(): array
    {
        $out = [];
        $code = realpath(dirname(__DIR__, 2));
        if (is_string($code)) {
            $out[] = $code;
            if (basename(dirname($code)) === 'releases') {
                $out[] = dirname($code); // every release of the code
            }
        }
        $out[] = '/var/www';
        $out[] = DocumentReader::spoolDir();
        try {
            $store = Config::loadApp()->get(FileStore::CONFIG_KEY);
            if (is_string($store) && trim($store) !== '') {
                $out[] = trim($store);
            }
        } catch (\Throwable) {
            // no app.env here: no document store to keep clear of
        }
        $real = [];
        foreach ($out as $p) {
            $p = rtrim($p, '/');
            $r = realpath($p);
            $real[] = is_string($r) ? $r : $p;
            if ($p !== '') {
                $real[] = $p;
            }
        }
        return array_values(array_unique(array_filter($real, static fn (string $p): bool => $p !== '' && $p !== '/')));
    }

    /**
     * What a file is, from its bytes (PLAN 2.5): ['kind' => photo|file, 'mime', 'ext'], or a refusal: 415 chat_type_legacy (.xls/.doc),
     * chat_type_heic, chat_type_macro (a macro, ActiveX, an external link or an embedded object in an Office file), chat_type (anything
     * else); 400 chat_file_empty.
     *
     * @return array{kind: string, mime: string, ext: string}
     */
    public static function classify(string $path, string $name = ''): array
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            throw ChatErrors::refuse('chat_file_empty', 400);
        }
        $head = (string) @file_get_contents($path, false, null, 0, 8);
        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw ChatErrors::refuse('chat_type_legacy', 415); // B1: application/x-ole-storage on the box (vnd.ms-excel on file 5.41)
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            $mime = self::office($path); // every ZIP, whatever finfo calls it
            return ['kind' => 'file', 'mime' => $mime, 'ext' => self::TYPES[$mime]['ext']];
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (in_array($mime, ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'], true)) {
            throw ChatErrors::refuse('chat_type_heic', 415);
        }
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $info = @getimagesize($path);
            $want = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP][$mime];
            if (!is_array($info) || ($info[2] ?? null) !== $want || (int) $info[0] < 1 || (int) $info[1] < 1) {
                throw ChatErrors::refuse('chat_type', 415);
            }
            return ['kind' => 'photo', 'mime' => $mime, 'ext' => self::TYPES[$mime]['ext']];
        }
        if ($mime === 'application/pdf' && str_starts_with($head, '%PDF-')) {
            return ['kind' => 'file', 'mime' => $mime, 'ext' => 'pdf'];
        }
        if ($mime === 'text/plain' || $mime === 'text/csv') {
            // B1: finfo calls a CSV text/plain; the name says which of the two it is (a .csv stays a .csv), the bytes that it is plain text
            $csv = $mime === 'text/csv' || strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) === 'csv';
            return ['kind' => 'file', 'mime' => $csv ? 'text/csv' : 'text/plain', 'ext' => $csv ? 'csv' : 'txt'];
        }
        throw ChatErrors::refuse('chat_type', 415);
    }

    /** The bounded Office check of a ZIP (PLAN 2.5, H11): the workbook or document type, else a refusal. */
    private static function office(string $path): string
    {
        $z = new \ZipArchive();
        if ($z->open($path, \ZipArchive::RDONLY) !== true) {
            throw ChatErrors::refuse('chat_type', 415);
        }
        try {
            $n = $z->numFiles;
            if ($n < 1 || $n > self::ZIP_ENTRIES) {
                throw ChatErrors::refuse('chat_type', 415);
            }
            $seen = [];
            $total = 0;
            $macro = false;
            for ($i = 0; $i < $n; $i++) {
                $st = $z->statIndex($i);
                if (!is_array($st) || !is_string($st['name'] ?? null)) {
                    throw ChatErrors::refuse('chat_type', 415);
                }
                $lower = strtolower($st['name']);
                if (isset($seen[$lower]) || str_contains($lower, '\\') || str_contains($lower, '..')) {
                    throw ChatErrors::refuse('chat_type', 415); // a name twice (any case), or a path that climbs: not one clear package
                }
                $seen[$lower] = true;
                $size = (int) ($st['size'] ?? 0);
                $total += $size;
                $packed = (int) ($st['comp_size'] ?? 0);
                if ($total > self::ZIP_TOTAL || ($size > 1_048_576 && ($packed === 0 || intdiv($size, max(1, $packed)) > self::ZIP_RATIO))) {
                    throw ChatErrors::refuse('chat_type', 415);
                }
                if (str_contains($lower, 'vbaproject') || str_contains($lower, 'vbadata') || preg_match('#(^|/)(activex|embeddings)/#', $lower) === 1
                    || str_starts_with($lower, 'xl/externallinks/')) {
                    $macro = true;
                }
            }
            if ($macro) {
                throw ChatErrors::refuse('chat_type_macro', 415);
            }
            $types = $z->locateName('[Content_Types].xml');
            $st = $types === false ? false : $z->statIndex($types);
            if (!is_array($st) || (int) $st['size'] < 1 || (int) $st['size'] > self::ZIP_TYPES_BYTES) {
                throw ChatErrors::refuse('chat_type', 415);
            }
            $xml = $z->getFromIndex($types, self::ZIP_TYPES_BYTES);
            if (!is_string($xml) || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                throw ChatErrors::refuse('chat_type', 415);
            }
            $prev = libxml_use_internal_errors(true);
            try {
                $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($prev);
            }
            if (!$doc instanceof \SimpleXMLElement) {
                throw ChatErrors::refuse('chat_type', 415);
            }
            $mains = [];
            foreach ($doc->children() as $el) {
                $type = strtolower(trim((string) ($el['ContentType'] ?? '')));
                if (str_contains($type, 'macroenabled') || str_contains($type, 'vbaproject') || str_contains($type, 'activex') || str_contains($type, 'ms-office.vba')
                    || str_contains($type, 'externallink') || str_contains($type, 'oleobject')) {
                    throw ChatErrors::refuse('chat_type_macro', 415);
                }
                if ($el->getName() === 'Override' && ($type === self::WORKBOOK_MAIN || $type === self::DOCUMENT_MAIN || str_ends_with($type, '.template.main+xml'))) {
                    $mains[] = [$type, ltrim((string) ($el['PartName'] ?? ''), '/')];
                }
            }
            if (count($mains) !== 1 || !in_array($mains[0][0], [self::WORKBOOK_MAIN, self::DOCUMENT_MAIN], true) || $z->locateName($mains[0][1]) === false) {
                throw ChatErrors::refuse('chat_type', 415); // neither, both, a template, or a main part that is not there: not one clear file
            }
            return $mains[0][0] === self::WORKBOOK_MAIN ? self::XLSX : self::DOCX;
        } finally {
            $z->close();
        }
    }

    /**
     * Writes $src's bytes into the checked folder under a new chat- name (PLAN 2.6): <name>.part 0600, flushed to disk, renamed.
     *
     * @return array{name: string, sha256: string, bytes: int}
     */
    public static function put(string $dir, string $src, int $max = ChatPolicy::MAX_FILE_BYTES, string $suffix = ''): array
    {
        $name = 'chat-' . bin2hex(random_bytes(16)) . $suffix;
        $part = $dir . '/' . $name . '.part';
        $in = @fopen($src, 'rb');
        $old = umask(0077);
        $out = @fopen($part, 'xb');
        umask($old);
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            throw ChatErrors::refuse('chat_folder', 503);
        }
        @chmod($part, 0600);
        $n = stream_copy_to_stream($in, $out, $max + 1);
        $ok = $n !== false && $n <= $max && fflush($out) && fsync($out);
        fclose($in);
        fclose($out);
        if (!$ok || !@rename($part, $dir . '/' . $name)) {
            @unlink($part);
            throw ChatErrors::refuse($n !== false && $n > $max ? 'chat_file_big' : 'chat_folder', $n !== false && $n > $max ? 413 : 503);
        }
        $sha = hash_file('sha256', $dir . '/' . $name, true);
        if (!is_string($sha)) {
            @unlink($dir . '/' . $name);
            throw ChatErrors::refuse('chat_folder', 503);
        }
        return ['name' => $name, 'sha256' => $sha, 'bytes' => (int) $n];
    }

    /** Whether thumbnails can be made here (PHP's GD with JPEG output). */
    public static function canThumb(): bool
    {
        return self::$gd ?? (function_exists('imagecreatetruecolor') && function_exists('imagejpeg'));
    }

    /**
     * A photo's thumbnail stored next to it (null: no GD, above MAX_PIXELS, or the photo could not be decoded: it shows as a card).
     *
     * @return array{name: string, sha256: string, bytes: int}|null
     */
    public static function thumbnail(string $dir, string $src, string $mime): ?array
    {
        if (!self::canThumb()) {
            return null;
        }
        $info = @getimagesize($src);
        if (!is_array($info) || (int) $info[0] < 1 || (int) $info[1] < 1 || (int) $info[0] * (int) $info[1] > ChatPolicy::MAX_PIXELS) {
            return null;
        }
        $im = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($src),
            'image/png' => @imagecreatefrompng($src),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
            default => false,
        };
        if ($im === false) {
            return null;
        }
        $tmp = null;
        try {
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif = @exif_read_data($src);
                $turn = [3 => 180, 6 => -90, 8 => 90][(int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1)] ?? 0;
                if ($turn !== 0) {
                    $r = imagerotate($im, $turn, 0);
                    if ($r !== false) {
                        $im = $r;
                    }
                }
            }
            $w = imagesx($im);
            $h = imagesy($im);
            $scale = min(1.0, ChatPolicy::THUMB_PX / max($w, $h));
            $tw = max(1, (int) round($w * $scale));
            $th = max(1, (int) round($h * $scale));
            $t = imagecreatetruecolor($tw, $th);
            imagefill($t, 0, 0, (int) imagecolorallocate($t, 255, 255, 255));
            imagecopyresampled($t, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
            $tmp = $dir . '/chat-' . bin2hex(random_bytes(16)) . '-t.part';
            $old = umask(0077);
            $ok = imagejpeg($t, $tmp, 78);
            umask($old);
            if (!$ok) {
                return null;
            }
            return self::put($dir, $tmp, ChatPolicy::MAX_FILE_BYTES, '-t');
        } catch (CwException) {
            return null;
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }
    }

    /**
     * The bytes of a stored file (PLAN 2.7, M15): a regular file (never a link) of the recorded size and sha256, else 500 chat_file_bad (the
     * caller logs the code; nothing is served). A file not there: 404 chat_gone_file.
     */
    public static function read(string $dir, string $name, int $size, string $sha256): string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw ChatErrors::refuse('chat_file_bad', 500);
        }
        $path = $dir . '/' . $name;
        clearstatcache(true, $path);
        $st = @lstat($path);
        if ($st === false) {
            throw ChatErrors::refuse('chat_gone_file', 404);
        }
        if (($st['mode'] & 0170000) !== 0100000 || (int) $st['size'] !== $size) {
            throw ChatErrors::refuse('chat_file_bad', 500);
        }
        $bytes = @file_get_contents($path, false, null, 0, $size + 1);
        if (!is_string($bytes) || strlen($bytes) !== $size || !hash_equals($sha256, hash('sha256', $bytes, true))) {
            throw ChatErrors::refuse('chat_file_bad', 500);
        }
        return $bytes;
    }

    /**
     * Unlinks $names (chat- names only) from the checked folder; a name already gone counts as dropped.
     *
     * @param list<string> $names
     * @return list<string> the names now gone
     */
    public static function drop(string $dir, array $names): array
    {
        $gone = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name) !== 1) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (@lstat($path) === false || @unlink($path)) {
                $gone[] = $name;
            }
        }
        return $gone;
    }

    /**
     * The orphan sweep (PLAN 6.7; lessons 14, 36, 43): chat- names and their .part files older than ORPHAN_HOURS that no row names, only in
     * the checked, marked folder; nothing else in it is touched.
     *
     * @param array<string, true> $named every stored_as / thumb_as a row names
     */
    public static function sweep(string $dir, array $named, int $now, bool $dryRun): int
    {
        $n = 0;
        $cut = $now - ChatPolicy::ORPHAN_HOURS * 3600;
        foreach (scandir($dir) ?: [] as $f) {
            if (preg_match(self::SWEEPABLE, $f) !== 1 || isset($named[$f])) {
                continue;
            }
            $st = @lstat($dir . '/' . $f);
            if (!is_array($st) || (int) $st['mtime'] >= $cut) {
                continue;
            }
            if ($dryRun || @unlink($dir . '/' . $f)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * The download name (PLAN 2.7, H12): the cleaned name cut BEFORE the safe suffix is added (on a UTF-8 boundary, to 255 bytes with the
     * suffix), so the suffix of the sniffed type always survives the download header's own clean.
     */
    public static function downloadName(string $name, string $ext): string
    {
        $clean = FileStore::cleanName($name);
        $own = strtolower((string) pathinfo($clean, PATHINFO_EXTENSION));
        if ($own === $ext || ($ext === 'jpg' && $own === 'jpeg')) {
            return mb_strcut($clean, 0, 255, 'UTF-8');
        }
        return mb_strcut($clean, 0, 255 - strlen($ext) - 1, 'UTF-8') . '.' . $ext;
    }

    /**
     * Reserves $bytes against the folder's cap and the disk's floor (PLAN 2.3, M14), under the space lock: the stored files, the live
     * reservations and this file stay under chat.files_max_mb, and 2 GiB stay free. 409 chat_store_full, 503 chat_busy.
     */
    public static function reserve(Db $db, string $dir, int $me, int $bytes, int $capMb): int
    {
        $lock = ChatPolicy::lockName($db, 'space');
        if ((int) $db->value('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            throw ChatErrors::refuse('chat_busy', 503);
        }
        try {
            $used = (int) $db->value('SELECT (SELECT COALESCE(SUM(size_bytes + COALESCE(thumb_bytes, 0)), 0) FROM chat_file) '
                . '+ (SELECT COALESCE(SUM(bytes), 0) FROM chat_upload WHERE made_at > NOW(6) - INTERVAL ' . ChatPolicy::RESERVATION_MINUTES . ' MINUTE)');
            $free = @disk_free_space($dir);
            if ($used + $bytes > $capMb * 1_048_576 || $free === false || $free - $bytes < ChatPolicy::FREE_FLOOR_BYTES) {
                throw ChatErrors::refuse('chat_store_full', 409);
            }
            return $db->insert('INSERT INTO chat_upload (staff_user_id, bytes, made_at) VALUES (?, ?, NOW(6))', [$me, $bytes]);
        } finally {
            $db->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** One of the UPLOADS_IN_FLIGHT named locks, taken without waiting (null: all taken: 503 chat_busy for the caller). */
    public static function slot(Db $db): ?string
    {
        for ($i = 1; $i <= ChatPolicy::UPLOADS_IN_FLIGHT; $i++) {
            $name = ChatPolicy::lockName($db, 'upload' . $i);
            if ((int) $db->value('SELECT GET_LOCK(?, 0)', [$name]) === 1) {
                return $name;
            }
        }
        return null;
    }

    /** A reservation no longer needed (its upload failed, or its file was dropped). */
    public static function unreserve(Db $db, int $id): void
    {
        $db->exec('DELETE FROM chat_upload WHERE id = ?', [$id]);
    }

    /** Names unlinked: out of the queue of files still to unlink. @param list<string> $names */
    public static function forget(Db $db, array $names): void
    {
        if ($names !== []) {
            $db->exec('DELETE FROM chat_file_gone WHERE stored_as IN (' . implode(', ', array_fill(0, count($names), '?')) . ')', $names);
        }
    }

    public static function release(Db $db, string $lock): void
    {
        $db->value('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
