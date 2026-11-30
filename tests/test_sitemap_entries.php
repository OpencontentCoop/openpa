<?php
/**
 * Test della logica pura di OpenPASitemapBuilder::mergeSectionEntries (voci di menu e contenuti di una sezione).
 * Non richiede il kernel eZ.
 *
 * Run:
 *   php extension/openpa/tests/test_sitemap_entries.php
 *   docker run --rm -v "$PWD":/app -w /app php:7.4-cli php tests/test_sitemap_entries.php   (dalla cartella openpa)
 */

require_once __DIR__ . '/../classes/openpacrawlpolicy.php';
require_once __DIR__ . '/../classes/openpasitemapbuilder.php';

$failures = 0;
$assert = function ($label, $actual, $expected) use (&$failures) {
    if ($actual === $expected) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label\n     atteso: " . var_export($expected, true) . "\n     ottenuto: " . var_export($actual, true) . "\n";
};

$menu = [
    ['path' => '/Amministrazione-Trasparente', 'lastmod' => 100],
    ['path' => 'Amministrazione-Trasparente/Bilanci/', 'lastmod' => 0],
];
$contents = [
    ['path' => '/Amministrazione-Trasparente/Bilanci', 'lastmod' => 500],
    ['path' => '/Amministrazione-Trasparente/Bandi di gara', 'lastmod' => 300],
];

list($entries, $duplicates) = OpenPASitemapBuilder::mergeSectionEntries($menu, $contents, 1);
$assert('pagina 1: menu e contenuti una volta sola, path normalizzati', $entries, [
    '/Amministrazione-Trasparente' => 100,
    '/Amministrazione-Trasparente/Bilanci' => 500,
    '/Amministrazione-Trasparente/Bandi%20di%20gara' => 300,
]);
$assert('pagina 1: un duplicato', $duplicates, 1);

list($entries, $duplicates) = OpenPASitemapBuilder::mergeSectionEntries($menu, $contents, 2);
$assert('pagina 2: niente voci di menu, duplicato scartato', $entries, ['/Amministrazione-Trasparente/Bandi%20di%20gara' => 300]);
$assert('pagina 2: un duplicato', $duplicates, 1);

list($entries) = OpenPASitemapBuilder::mergeSectionEntries(
    [['path' => '/Novita', 'lastmod' => 900]],
    [['path' => '/Novita', 'lastmod' => 200]],
    1
);
$assert('lastmod piu\' recente anche se e\' quello del menu', $entries, ['/Novita' => 900]);

list($entries, $duplicates) = OpenPASitemapBuilder::mergeSectionEntries([], [], 1);
$assert('sezione vuota', [$entries, $duplicates], [[], 0]);

list($entries) = OpenPASitemapBuilder::mergeSectionEntries([['path' => '/', 'lastmod' => 10]], [], 1);
$assert('home', $entries, ['/' => 10]);

echo $failures === 0 ? "\nOK\n" : "\n$failures FALLITI\n";
exit($failures === 0 ? 0 : 1);
