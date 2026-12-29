<?php
/**
 * Test della logica pura di OpenPAFrontpageCacheTtl. Non richiede il kernel eZ.
 *
 * Run:
 *   docker run --rm -v "$PWD":/app -w /app php:7.4-cli php tests/test_frontpagecachettl.php   (dalla cartella openpa)
 */

require_once __DIR__ . '/../classes/openpafrontpagecachettl.php';

$failures = 0;
$assert = function ($label, $actual, $expected) use (&$failures) {
    if ($actual === $expected) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label\n     atteso: " . var_export($expected, true) . "\n     ottenuto: " . var_export($actual, true) . "\n";
};
$short = function ($value) {
    return OpenPAFrontpageCacheTtl::shortenSharedMaxAge($value, 14400);
};

$assert('riduce s-maxage e lascia max-age', $short('public, max-age=3000, s-maxage=259200'), 'public, max-age=3000, s-maxage=14400');
$assert('conserva le altre direttive', $short('public, must-revalidate, max-age=10, s-maxage=259200'), 'public, must-revalidate, max-age=10, s-maxage=14400');
$assert('non allunga una durata più breve', $short('public, max-age=10, s-maxage=60'), 'public, max-age=10, s-maxage=60');
$assert('no-cache resta no-cache', $short('no-cache, must-revalidate'), 'no-cache, must-revalidate');
$assert('non aggiunge s-maxage', $short('public, max-age=3000'), 'public, max-age=3000');
$assert('intestazione assente', $short(''), '');

$assert('trova Cache-Control', OpenPAFrontpageCacheTtl::currentCacheControl(['Vary: X', 'cache-control: public, s-maxage=9']), 'public, s-maxage=9');
$assert('Cache-Control assente', OpenPAFrontpageCacheTtl::currentCacheControl(['Vary: X']), '');

// impostazioni: la rimozione dal cron e la scadenza devono viaggiare insieme
$site = file_get_contents(__DIR__ . '/../settings/site.ini.append.php');
foreach (['content/view@OpenPAFrontpageCacheTtl::onContentView', 'content/pre_rendering@OpenPAFrontpageCacheTtl::onContentPreRendering', 'response/output@OpenPAFrontpageCacheTtl::onResponseOutput'] as $listener) {
    $assert("listener $listener", strpos($site, "\nListeners[]=$listener\n") !== false, true);
}
$ini = file_get_contents(__DIR__ . '/../settings/openpa.ini');
preg_match('/^\[FrontpageCacheTtl\]$(.*?)^\[/ms', $ini, $block);
preg_match('/^HttpTtl=(\d+)$/m', $block[1], $http);
preg_match('/^ViewCacheTtl=(\d+)$/m', $block[1], $view);
$assert('età massima 6 ore, compresa 1 ora di grace', $http[1] + $view[1] + 3600, 21600);
$cron = file_get_contents(__DIR__ . '/../settings/cronjob.ini.append.php');
preg_match('/^\[CronjobPart-frequent\]$(.*?)^\[/ms', $cron, $frequent);
$assert('frequent non svuota più home e sezioni', strpos($frequent[1], 'clear_frontpages_cache.php'), false);
$assert('frequent conserva gli altri script', substr_count($frequent[1], 'Scripts[]='), 3);

echo $failures === 0 ? "\nOK\n" : "\n$failures FALLITI\n";
exit($failures === 0 ? 0 : 1);
