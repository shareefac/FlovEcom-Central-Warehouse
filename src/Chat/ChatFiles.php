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
    /** The sweep looks at the clock every this many folder entries (the re-read's #14). */
    private const SWEEP_LOOK = 64;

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
    /** Tests give the disk's free bytes (null: disk_free_space of the folder). @var (\Closure(): float)|null */
    public static ?\Closure $freeSpace = null;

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
        // only its owner may open it, and its owner fully (read, write, enter: the final review's M15); the owner is the process (the web's
        // www-data), or the process is root (the nightly clean-up's cron)
        $euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($perms === false || ($perms & 0077) !== 0 || ($perms & 0700) !== 0700 || ($euid !== null && $euid !== 0 && @fileowner($dir) !== $euid)) {
            return 'chat_folder';
        }
        foreach ($others ?? self::others() as $other) {
            if ($dir === $other || str_starts_with($dir . '/', $other . '/') || str_starts_with($other . '/', $dir . '/')) {
                return 'chat_folder';
            }
        }
        // the marker: a small regular file (never a link: looked at before it is opened, M15) naming this schema
        $st = @lstat($dir . '/' . self::MARKER);
        if (!is_array($st) || ($st['mode'] & 0170000) !== 0100000 || (int) $st['size'] > 200) {
            return 'chat_folder_unmarked';
        }
        $marker = @file_get_contents($dir . '/' . self::MARKER, false, null, 0, 200);
        $schema = (string) $db->value('SELECT DATABASE()');
        if (!is_string($marker) || trim($marker) !== $schema || $schema === '') {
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

    private const NS_TYPES = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const NS_RELS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    /** At most this many relationship parts, each at most ZIP_TYPES_BYTES. */
    private const RELS_MAX = 400;
    /** Content types that bring code, active controls, embedded objects or links to other files: refused as such (chat_type_macro). */
    private const TYPES_ACTIVE = '#macroenabled|vbaproject|vbadata|\bvba|activex|oleobject|externallink|connections\+xml|querytable|/msword|'
        . 'vnd\.ms-excel(\.sheet|\.addin|$)|vnd\.ms-powerpoint|presentationml|spreadsheetml\.sheet$|wordprocessingml\.document$|\.package$|x-ole|ms-office\.vba#';
    /** The content types a clean workbook or document holds (anything else is refused: chat_type). */
    private const TYPES_ALLOWED = '#^(application/xml|text/xml'
        . '|application/vnd\.openxmlformats-package\.(relationships\+xml|core-properties\+xml|digital-signature-origin|digital-signature-xmlsignature\+xml)'
        . '|application/vnd\.openxmlformats-officedocument\.(extended-properties|custom-properties|customxmlproperties|theme|themeoverride|drawing|vmldrawing|obfuscatedfont)(\+xml)?'
        . '|application/vnd\.openxmlformats-officedocument\.drawingml\.[a-z0-9.]+\+xml'
        . '|application/vnd\.openxmlformats-officedocument\.spreadsheetml\.(sheet\.main|worksheet|chartsheet|dialogsheet|styles|sharedstrings|calcchain|comments|table'
        . '|tablesinglecells|pivottable|pivotcachedefinition|pivotcacherecords|sheetmetadata|volatiledependencies|revisionheaders|revisionlog|usernames|printersettings)(\+xml)?'
        . '|application/vnd\.openxmlformats-officedocument\.wordprocessingml\.(document\.main|document\.glossary|styles|settings|websettings|fonttable|numbering|footnotes'
        . '|endnotes|header|footer|comments|commentsextended|commentsids|people|printersettings)(\+xml)?'
        . '|application/vnd\.ms-excel\.(threadedcomments|person)\+xml|application/vnd\.ms-office\.(chartstyle|chartcolorstyle|chartex)\+xml'
        . '|application/vnd\.ms-word\.(commentsextended|commentsids|commentsextensible|people|styleswitheffects)\+xml'
        . '|image/(png|jpeg|jpg|gif|bmp|tiff|x-emf|x-wmf|x-png))$#';
    /** The package's relationship to its main part, exactly (transitional and strict Open XML; the re-read's #4: never by its last part). */
    private const MAIN_RELS = ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument',
        'http://purl.oclc.org/ooxml/officeDocument/relationships/officeDocument'];
    /** Each main type's root element and its namespaces (transitional, strict): the main part is read as far as its root (the re-read's #4). */
    private const MAIN_ROOTS = [
        self::WORKBOOK_MAIN => ['workbook', ['http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'http://purl.oclc.org/ooxml/spreadsheetml/main']],
        self::DOCUMENT_MAIN => ['document', ['http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main']],
    ];
    /** How much of the main part is read to find its root. */
    private const MAIN_HEAD_BYTES = 65_536;
    /** Relationship types (their last part) that bring code, controls, embedded objects, other documents or other files: refused. */
    private const RELS_ACTIVE = ['oleobject', 'package', 'activex', 'activexcontrol', 'activexcontrolbinary', 'control', 'vbaproject', 'vbadata', 'wordvbadata',
        'externallink', 'externallinkpath', 'attachedtemplate', 'subdocument', 'afchunk', 'frame', 'keymapcustomizations', 'oleobjectbinary', 'connections', 'querytable'];

    /**
     * The bounded Office check of a ZIP (PLAN 2.5, H11; rewritten for the final review's H6): the workbook or document type, else a refusal.
     * Every entry is bounded and named once; [Content_Types].xml is read with its namespace (a prefixed declaration counts as any other); every
     * part has a content type, from a short list of what a clean workbook or document holds; every relationship part is read (bounded) and
     * none may bring code, a control, an embedded object, another document or a file from elsewhere (only a hyperlink may point outside); the
     * package's own relationship (its exact type) names exactly one main part, present, of the workbook's or the document's main type, whose
     * root is that type's (read as far as its root). Every XML part read is UTF-8 or UTF-16 and has no DOCTYPE (looked for in the parsed
     * document, whatever its encoding); a type declared twice for one name or suffix is refused (the re-read's #4, #16). Active things are
     * refused wherever they are and whatever they are called.
     */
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
            $parts = []; // lower-cased name => the name as stored
            $total = 0;
            $macro = false;
            for ($i = 0; $i < $n; $i++) {
                $st = $z->statIndex($i);
                if (!is_array($st) || !is_string($st['name'] ?? null)) {
                    throw ChatErrors::refuse('chat_type', 415);
                }
                $name = $st['name'];
                $lower = strtolower($name);
                if (isset($parts[$lower]) || str_contains($lower, '\\') || str_contains($lower, '..') || str_starts_with($lower, '/')) {
                    throw ChatErrors::refuse('chat_type', 415); // a name twice (any case), or a path that climbs: not one clear package
                }
                $size = (int) ($st['size'] ?? 0);
                $total += $size;
                $packed = (int) ($st['comp_size'] ?? 0);
                if ($total > self::ZIP_TOTAL || ($size > 1_048_576 && ($packed === 0 || intdiv($size, max(1, $packed)) > self::ZIP_RATIO))) {
                    throw ChatErrors::refuse('chat_type', 415);
                }
                if (str_ends_with($name, '/')) {
                    continue; // a folder entry: no part
                }
                $parts[$lower] = $name;
                if (str_contains($lower, 'vbaproject') || str_contains($lower, 'vbadata') || preg_match('#(^|/)(activex|embeddings)/#', $lower) === 1
                    || str_starts_with($lower, 'xl/externallinks/')) {
                    $macro = true;
                }
            }
            if ($macro) {
                throw ChatErrors::refuse('chat_type_macro', 415);
            }
            // the content types, read with their namespace
            $types = self::xml($z, '[Content_Types].xml', self::NS_TYPES, 'Types') ?? throw ChatErrors::refuse('chat_type', 415);
            $defaults = [];
            $overrides = [];
            foreach ($types->documentElement->childNodes as $el) {
                if (!$el instanceof \DOMElement) {
                    continue;
                }
                if ($el->namespaceURI !== self::NS_TYPES || !in_array($el->localName, ['Default', 'Override'], true)) {
                    throw ChatErrors::refuse('chat_type', 415); // anything else in the parts list: not one clear package
                }
                $type = strtolower(trim($el->getAttribute('ContentType')));
                if ($type === '') {
                    throw ChatErrors::refuse('chat_type', 415);
                }
                if (preg_match(self::TYPES_ACTIVE, $type) === 1) {
                    throw ChatErrors::refuse('chat_type_macro', 415);
                }
                // a suffix or a part declared twice (any case, with or without its slash) is not one clear package (#16)
                if ($el->localName === 'Default') {
                    $ext = strtolower(trim($el->getAttribute('Extension')));
                    if (isset($defaults[$ext])) {
                        throw ChatErrors::refuse('chat_type', 415);
                    }
                    $defaults[$ext] = $type;
                } else {
                    $part = strtolower(ltrim(trim($el->getAttribute('PartName')), '/'));
                    if (isset($overrides[$part])) {
                        throw ChatErrors::refuse('chat_type', 415);
                    }
                    $overrides[$part] = $type;
                }
            }
            // every relationship part: nothing active, nothing from elsewhere but a hyperlink
            $rels = 0;
            foreach ($parts as $lower => $name) {
                if (!str_ends_with($lower, '.rels')) {
                    continue;
                }
                if (++$rels > self::RELS_MAX) {
                    throw ChatErrors::refuse('chat_type', 415);
                }
                $doc = self::xml($z, $name, self::NS_RELS, 'Relationships') ?? throw ChatErrors::refuse('chat_type', 415);
                foreach ($doc->documentElement->childNodes as $el) {
                    if (!$el instanceof \DOMElement) {
                        continue;
                    }
                    if ($el->namespaceURI !== self::NS_RELS || $el->localName !== 'Relationship') {
                        throw ChatErrors::refuse('chat_type', 415);
                    }
                    $kind = strtolower((string) preg_replace('#^.*/#', '', trim($el->getAttribute('Type'))));
                    if (in_array($kind, self::RELS_ACTIVE, true)) {
                        throw ChatErrors::refuse('chat_type_macro', 415);
                    }
                    if (strcasecmp(trim($el->getAttribute('TargetMode')), 'External') === 0 && $kind !== 'hyperlink') {
                        throw ChatErrors::refuse('chat_type_macro', 415); // a template, an image, a file from elsewhere
                    }
                }
            }
            // every part has an allowed content type
            $mains = [];
            foreach ($parts as $lower => $name) {
                if ($lower === '[content_types].xml') {
                    continue;
                }
                $ext = strtolower((string) pathinfo($lower, PATHINFO_EXTENSION));
                $type = $overrides[$lower] ?? $defaults[$ext] ?? null;
                if ($type === null || preg_match(self::TYPES_ALLOWED, $type) !== 1) {
                    throw ChatErrors::refuse('chat_type', 415);
                }
                if ($type === self::WORKBOOK_MAIN || $type === self::DOCUMENT_MAIN) {
                    $mains[] = [$lower, $type];
                }
            }
            // exactly one main part, the one the package's own relationship names
            $root = isset($parts['_rels/.rels']) ? self::xml($z, $parts['_rels/.rels'], self::NS_RELS, 'Relationships') : null;
            $targets = [];
            foreach ($root?->documentElement->childNodes ?? [] as $el) {
                if ($el instanceof \DOMElement && in_array(trim($el->getAttribute('Type')), self::MAIN_RELS, true)) {
                    $targets[] = strtolower(ltrim(trim($el->getAttribute('Target')), '/'));
                }
            }
            if (count($mains) !== 1 || count($targets) !== 1 || $targets[0] !== $mains[0][0]) {
                throw ChatErrors::refuse('chat_type', 415); // neither, both, or not the part the package names: not one clear file
            }
            [$rootName, $rootNs] = self::MAIN_ROOTS[$mains[0][1]];
            if (!self::rootIs($z, $parts[$mains[0][0]], $rootName, $rootNs)) {
                throw ChatErrors::refuse('chat_type', 415); // empty, not XML, a DOCTYPE, or not its type's root: not that file
            }
            return $mains[0][1] === self::WORKBOOK_MAIN ? self::XLSX : self::DOCX;
        } finally {
            $z->close();
        }
    }

    /**
     * Whether a (main) part's root element is $root in one of $ns: read as far as its root only (MAIN_HEAD_BYTES at most, any encoding), with
     * no DOCTYPE before it (the re-read's #4: an empty part, one that is not XML or one of another type's root is not that file).
     *
     * @param list<string> $ns
     */
    private static function rootIs(\ZipArchive $z, string $name, string $root, array $ns): bool
    {
        $head = $z->getFromName($name, self::MAIN_HEAD_BYTES);
        if (!is_string($head) || $head === '') {
            return false;
        }
        $prev = libxml_use_internal_errors(true);
        $r = new \XMLReader();
        try {
            if (!@$r->XML($head, null, LIBXML_NONET)) {
                return false;
            }
            while (@$r->read()) {
                if ($r->nodeType === \XMLReader::DOC_TYPE) {
                    return false;
                }
                if ($r->nodeType === \XMLReader::ELEMENT) {
                    return $r->localName === $root && in_array((string) $r->namespaceURI, $ns, true);
                }
            }
            return false;
        } finally {
            $r->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /**
     * A bounded XML part with no DOCTYPE, whose root is {$ns}$root (any prefix), or null. The DOCTYPE is looked for in the PARSED document too,
     * so no encoding hides it, and only UTF-8 and UTF-16 are read (the re-read's #16; Open XML allows only those two).
     */
    private static function xml(\ZipArchive $z, string $name, string $ns, string $root): ?\DOMDocument
    {
        $i = $z->locateName($name);
        $st = $i === false ? false : $z->statIndex($i);
        if (!is_array($st) || (int) $st['size'] < 1 || (int) $st['size'] > self::ZIP_TYPES_BYTES) {
            return null;
        }
        $xml = $z->getFromIndex($i, self::ZIP_TYPES_BYTES);
        if (!is_string($xml) || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        if ($ok !== true || $doc->doctype !== null || $doc->documentElement === null || $doc->documentElement->namespaceURI !== $ns
            || $doc->documentElement->localName !== $root || !in_array(strtolower((string) $doc->xmlEncoding), ['', 'utf-8', 'utf-16'], true)) {
            return null;
        }
        return $doc;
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
        $unsure = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name) !== 1) {
                continue;
            }
            $path = $dir . '/' . $name;
            clearstatcache(true, $path);
            if (@lstat($path) !== false) {
                if (@unlink($path)) {
                    $gone[] = $name;
                }
                continue;
            }
            $unsure[$name] = true;
        }
        // lstat failed: gone only when the folder can be read to its end and does not hold the name; any doubt keeps the name queued (M15).
        // The folder is read as a stream, one name at a time (the re-read's #14: never its whole listing in memory).
        if ($unsure !== []) {
            $h = @opendir($dir);
            if ($h !== false) {
                while (($f = @readdir($h)) !== false) {
                    unset($unsure[$f]);
                }
                closedir($h);
                array_push($gone, ...array_map('strval', array_keys($unsure)));
            }
        }
        return $gone;
    }

    /**
     * The orphan sweep (PLAN 6.7; lessons 14, 36, 43; the final review's M14): chat- names older than ORPHAN_HOURS that no row names (a file
     * row, or the queue of names to unlink, which its own timed loop takes), and .part files older than that, only in the checked, marked
     * folder; nothing else in it is touched. The folder is read as a stream, the names looked up in batches, the time limit checked before
     * every batch and every SWEEP_LOOK entries read, whatever they are (the re-read's #14): never all names in memory, never past the time.
     *
     * @param \Closure(): int $tick the monotonic clock (ns)
     * @return array{removed: int, done: bool}
     */
    public static function sweep(Db $db, string $dir, int $now, \Closure $tick, int $deadline): array
    {
        $n = 0;
        $cut = $now - ChatPolicy::ORPHAN_HOURS * 3600;
        if ($tick() >= $deadline) {
            return ['removed' => 0, 'done' => false];
        }
        $h = @opendir($dir);
        if ($h === false) {
            return ['removed' => 0, 'done' => false];
        }
        $batch = [];
        $flush = function () use ($db, $dir, &$batch, &$n): void {
            if ($batch === []) {
                return;
            }
            $names = array_keys($batch);
            $in = implode(', ', array_fill(0, count($names), '?'));
            $named = array_flip(array_map('strval', $db->column("SELECT stored_as FROM chat_file WHERE stored_as IN ({$in}) UNION ALL "
                . "SELECT thumb_as FROM chat_file WHERE thumb_as IN ({$in}) UNION ALL SELECT stored_as FROM chat_file_gone WHERE stored_as IN ({$in})",
                [...$names, ...$names, ...$names])));
            foreach ($names as $f) {
                if (!isset($named[$f]) && @unlink($dir . '/' . $f)) {
                    $n++;
                }
            }
            $batch = [];
        };
        $done = true;
        $read = 0;
        try {
            while (($f = readdir($h)) !== false) {
                if (++$read % self::SWEEP_LOOK === 0 && $tick() >= $deadline) {
                    $done = false;
                    break;
                }
                if (preg_match(self::SWEEPABLE, $f) !== 1) {
                    continue;
                }
                $st = @lstat($dir . '/' . $f);
                if (!is_array($st) || (int) $st['mtime'] >= $cut || ($st['mode'] & 0170000) !== 0100000) {
                    continue;
                }
                if (str_ends_with($f, '.part')) {
                    if (@unlink($dir . '/' . $f)) {
                        $n++; // a write that never finished: no row ever names a .part
                    }
                    continue;
                }
                $batch[$f] = true;
                if (count($batch) >= 500) {
                    if ($tick() >= $deadline) {
                        $done = false;
                        break;
                    }
                    $flush();
                }
            }
            if ($done) {
                if ($tick() >= $deadline) {
                    $done = false;
                } else {
                    $flush();
                }
            }
        } finally {
            closedir($h);
        }
        return ['removed' => $n, 'done' => $done];
    }

    /** What the sweep would take (the dry run): old chat- and .part names in the folder, counted only. */
    public static function sweepCount(string $dir, int $now): int
    {
        $n = 0;
        $cut = $now - ChatPolicy::ORPHAN_HOURS * 3600;
        $h = @opendir($dir);
        if ($h === false) {
            return 0;
        }
        while (($f = readdir($h)) !== false) {
            $st = preg_match(self::SWEEPABLE, $f) === 1 ? @lstat($dir . '/' . $f) : false;
            if (is_array($st) && (int) $st['mtime'] < $cut) {
                $n++;
            }
        }
        closedir($h);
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
     * reservations and this file stay under chat.files_max_mb, and 2 GiB stay free. 409 chat_store_full, 503 chat_busy. $onto: the sender's
     * allowance (ChatStore::allow, a row of 0 bytes) that takes the bytes, so one row goes with the message (the re-read's #13).
     */
    public static function reserve(Db $db, string $dir, int $me, int $bytes, int $capMb, ?int $onto = null): int
    {
        $lock = ChatPolicy::lockName($db, 'space');
        if ((int) $db->value('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            throw ChatErrors::refuse('chat_busy', 503);
        }
        try {
            // the stored files, the files still waiting to be unlinked (they take their room until they are gone), and the uploads on their
            // way (reserved, not yet on the disk: the free space does not show them yet) all count (the final review's M16)
            $r = (array) $db->one('SELECT (SELECT COALESCE(SUM(size_bytes + COALESCE(thumb_bytes, 0)), 0) FROM chat_file) '
                . '+ (SELECT COALESCE(SUM(bytes), 0) FROM chat_file_gone) AS on_disk, '
                . '(SELECT COALESCE(SUM(bytes), 0) FROM chat_upload WHERE made_at > NOW(6) - INTERVAL ' . ChatPolicy::RESERVATION_MINUTES . ' MINUTE) AS coming');
            $stored = (int) $r['on_disk'];
            $coming = (int) $r['coming'];
            $free = self::$freeSpace !== null ? (self::$freeSpace)() : @disk_free_space($dir);
            if ($stored + $coming + $bytes > $capMb * 1_048_576 || $free === false || $free - $coming - $bytes < ChatPolicy::FREE_FLOOR_BYTES) {
                throw ChatErrors::refuse('chat_store_full', 409);
            }
            if ($onto !== null && $db->exec('UPDATE chat_upload SET bytes = ? WHERE id = ? AND staff_user_id = ? AND bytes = 0', [$bytes, $onto, $me]) === 1) {
                return $onto;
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

    /**
     * Names that could not be unlinked now, with their bytes: into the queue of files to unlink (they keep counting against the cap until they
     * are gone; the nightly run retries them). @param array<string, int> $sizes name => bytes
     */
    public static function queue(Db $db, array $sizes): void
    {
        foreach ($sizes as $name => $bytes) {
            if (preg_match(self::NAME, (string) $name) === 1) {
                $db->exec('INSERT INTO chat_file_gone (stored_as, bytes, queued_at, tries) VALUES (?, ?, NOW(6), 0) ON DUPLICATE KEY UPDATE stored_as = stored_as',
                    [(string) $name, $bytes]);
            }
        }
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
