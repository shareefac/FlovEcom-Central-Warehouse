<?php

declare(strict_types=1);

/**
 * CW-1271 B1 (PLAN 2.5, lesson 60): what PHP's finfo says about the files staff will send in the chat, printed so the chat's sniff table and
 * its tests pin the real strings of the box's libmagic (the same PHP 8.3.6 and file 5.45 as production). Read only: it makes two files of its
 * own in the folder it is given (an openspout workbook and GD photos, when GD is there), then prints one line per file:
 *
 *   php tools/chat/b1_probe.php <folder of probe files>
 *
 * name | finfo mime | finfo description (60 chars) | first 4 bytes | ZIP: the first entry, [Content_Types].xml present, the entry count
 * | CW\Chat\ChatFiles::classify when that class exists (kind and mime, or the refusal code).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$dir = rtrim((string) ($argv[1] ?? ''), '/');
if ($dir === '' || !is_dir($dir) || !is_file($dir . '/.cw-chat-b1')) {
    fwrite(STDERR, "usage: php tools/chat/b1_probe.php <folder holding the marker .cw-chat-b1>\n");
    exit(2);
}
// An openspout workbook (CW's own writer) and GD photos, made here so the box's own libraries make them.
$w = new \OpenSpout\Writer\XLSX\Writer();
$w->openToFile($dir . '/openspout.xlsx');
$w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['Made-up', 4]));
$w->close();
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(32, 24);
    imagejpeg($im, $dir . '/gd.jpg');
    imagepng($im, $dir . '/gd.png');
    if (function_exists('imagewebp')) {
        imagewebp($im, $dir . '/gd.webp');
    }
}
$fi = new \finfo(FILEINFO_MIME_TYPE);
$fd = new \finfo(FILEINFO_NONE);
$names = array_values(array_filter(scandir($dir) ?: [], static fn (string $f): bool => $f[0] !== '.'));
sort($names);
foreach ($names as $f) {
    $p = $dir . '/' . $f;
    $head = (string) file_get_contents($p, false, null, 0, 4);
    $zip = '';
    if (str_starts_with($head, "PK\x03\x04")) {
        $z = new \ZipArchive();
        if ($z->open($p, \ZipArchive::RDONLY) === true) {
            $zip = 'first=' . (string) $z->getNameIndex(0) . ' ct=' . ($z->locateName('[Content_Types].xml') !== false ? 'yes' : 'no') . ' entries=' . $z->numFiles;
            $z->close();
        }
    }
    $class = '';
    if (class_exists(\CW\Chat\ChatFiles::class)) {
        try {
            $c = \CW\Chat\ChatFiles::classify($p);
            $class = $c['kind'] . ' ' . $c['mime'];
        } catch (\CW\CwException $e) {
            $class = 'refused ' . $e->errorCode;
        }
    }
    printf("%s | %s | %s | %s | %s | %s\n", $f, (string) $fi->file($p), substr((string) $fd->file($p), 0, 60), bin2hex($head), $zip, $class);
}
