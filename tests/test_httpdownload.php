<?php
/**
 * Test della logica pura di OpenPAHttpDownload (download con ETag, Last-Modified,
 * 304 e parti di file). Non richiede il kernel eZ.
 *
 * Run:
 *   docker run --rm -v "$PWD":/app -w /app php:7.4-cli php tests/test_httpdownload.php   (dalla cartella openpa)
 */

require_once __DIR__ . '/../classes/openpahttpdownload.php';

$failures = 0;
$assert = function ($label, $actual, $expected) use (&$failures) {
    if ($actual === $expected) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label\n     atteso: " . var_export($expected, true) . "\n     ottenuto: " . var_export($actual, true) . "\n";
};

$path = 'var/comune/storage/original/application/0a1b2c.pdf';
$mtime = 1798473600; // 28/12/2026 16:00 UTC
$size = 29283;
$etag = OpenPAHttpDownload::etag($path, $mtime, $size);

// ETag
$assert('ETag forte tra virgolette', (bool)preg_match('/^"[0-9a-f]{32}"$/', $etag), true);
$assert('ETag stabile', OpenPAHttpDownload::etag($path, $mtime, $size), $etag);
$assert('ETag cambia con la data', OpenPAHttpDownload::etag($path, $mtime + 1, $size) === $etag, false);
$assert('ETag cambia con la dimensione', OpenPAHttpDownload::etag($path, $mtime, $size + 1) === $etag, false);
$assert('ETag cambia col file', OpenPAHttpDownload::etag($path . 'x', $mtime, $size) === $etag, false);
$assert('data HTTP', OpenPAHttpDownload::httpDate($mtime), 'Mon, 28 Dec 2026 16:00:00 GMT');

// 304
$assert('nessuna condizione', OpenPAHttpDownload::isNotModified(array(), $etag, $mtime), false);
$assert('If-None-Match uguale', OpenPAHttpDownload::isNotModified(array('HTTP_IF_NONE_MATCH' => $etag), $etag, $mtime), true);
$assert('If-None-Match debole uguale', OpenPAHttpDownload::isNotModified(array('HTTP_IF_NONE_MATCH' => 'W/' . $etag), $etag, $mtime), true);
$assert('If-None-Match in elenco', OpenPAHttpDownload::isNotModified(array('HTTP_IF_NONE_MATCH' => '"aaa", ' . $etag), $etag, $mtime), true);
$assert('If-None-Match *', OpenPAHttpDownload::isNotModified(array('HTTP_IF_NONE_MATCH' => '*'), $etag, $mtime), true);
$assert('If-None-Match diverso', OpenPAHttpDownload::isNotModified(array('HTTP_IF_NONE_MATCH' => '"vecchio"'), $etag, $mtime), false);
$assert('If-None-Match prevale sulla data', OpenPAHttpDownload::isNotModified(array(
    'HTTP_IF_NONE_MATCH' => '"vecchio"',
    'HTTP_IF_MODIFIED_SINCE' => OpenPAHttpDownload::httpDate($mtime),
), $etag, $mtime), false);
$assert('If-Modified-Since uguale', OpenPAHttpDownload::isNotModified(array('HTTP_IF_MODIFIED_SINCE' => OpenPAHttpDownload::httpDate($mtime)), $etag, $mtime), true);
$assert('If-Modified-Since successivo', OpenPAHttpDownload::isNotModified(array('HTTP_IF_MODIFIED_SINCE' => OpenPAHttpDownload::httpDate($mtime + 60)), $etag, $mtime), true);
$assert('If-Modified-Since precedente', OpenPAHttpDownload::isNotModified(array('HTTP_IF_MODIFIED_SINCE' => OpenPAHttpDownload::httpDate($mtime - 60)), $etag, $mtime), false);
$assert('If-Modified-Since illeggibile', OpenPAHttpDownload::isNotModified(array('HTTP_IF_MODIFIED_SINCE' => 'ieri'), $etag, $mtime), false);
$assert('data del file non nota', OpenPAHttpDownload::isNotModified(array('HTTP_IF_MODIFIED_SINCE' => OpenPAHttpDownload::httpDate($mtime)), $etag, 0), false);

// parti di file
$range = function ($header, $extra = array()) use ($etag, $mtime, $size) {
    return OpenPAHttpDownload::range(array_merge(array('HTTP_RANGE' => $header), $extra), $etag, $mtime, $size);
};
$assert('nessun Range', OpenPAHttpDownload::range(array(), $etag, $mtime, $size), null);
$assert('ripresa da 1000', $range('bytes=1000-'), array(1000, $size - 1000));
$assert('parte centrale', $range('bytes=100-599'), array(100, 500));
$assert('parte da 0', $range('bytes=0-99'), array(0, 100));
$assert('fine oltre il file', $range('bytes=29000-99999'), array(29000, $size - 29000));
$assert('ultimi 500 byte', $range('bytes=-500'), array($size - 500, 500));
$assert('ultimi byte oltre il file', $range('bytes=-99999'), array(0, $size));
$assert('inizio oltre il file: 416', $range('bytes=29283-'), false);
$assert('suffisso zero: 416', $range('bytes=-0'), false);
$assert('fine prima dell\'inizio: ignorato', $range('bytes=600-100'), null);
$assert('più parti: file intero', $range('bytes=0-10,20-30'), null);
$assert('unità sconosciuta: file intero', $range('items=0-10'), null);
$assert('If-Range ETag uguale', $range('bytes=1000-', array('HTTP_IF_RANGE' => $etag)), array(1000, $size - 1000));
$assert('If-Range ETag diverso: file intero', $range('bytes=1000-', array('HTTP_IF_RANGE' => '"vecchio"')), null);
$assert('If-Range debole: file intero', $range('bytes=1000-', array('HTTP_IF_RANGE' => 'W/' . $etag)), null);
$assert('If-Range data uguale', $range('bytes=1000-', array('HTTP_IF_RANGE' => OpenPAHttpDownload::httpDate($mtime))), array(1000, $size - 1000));
$assert('If-Range data diversa: file intero', $range('bytes=1000-', array('HTTP_IF_RANGE' => OpenPAHttpDownload::httpDate($mtime - 1))), null);

// Range verso S3: lunghezza, non posizione finale
$assert('S3 tutto il file', OpenPAHttpDownload::s3Range(0, false), null);
$assert('S3 offset false', OpenPAHttpDownload::s3Range(false, false), null);
$assert('S3 da 1000 alla fine', OpenPAHttpDownload::s3Range(1000, false), 'bytes=1000-');
$assert('S3 100 byte da 100', OpenPAHttpDownload::s3Range(100, 500), 'bytes=100-599');
$assert('S3 file intero come lunghezza', OpenPAHttpDownload::s3Range(0, $size), 'bytes=0-' . ($size - 1));
$assert('S3 lunghezza zero', OpenPAHttpDownload::s3Range(0, 0), null);

echo $failures ? "\n$failures FALLITI\n" : "\ntutti ok\n";
exit($failures ? 1 : 0);
