<?php
/**
 * Test della logica pura di OpenPANoIndexPolicy (regole "non indicizzare" per sottoalbero).
 * Non richiede il kernel eZ.
 *
 * Run:
 *   php extension/openpa/tests/test_noindexpolicy.php
 *   docker run --rm -v "$PWD":/app -w /app php:7.4-cli php tests/test_noindexpolicy.php   (dalla cartella openpa)
 */

require_once __DIR__ . '/../classes/openpanoindexpolicy.php';

$failures = 0;
$assert = function ($label, $actual, $expected) use (&$failures) {
    if ($actual === $expected) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label\n     atteso: " . var_export($expected, true) . "\n     ottenuto: " . var_export($actual, true) . "\n";
};

// --- discendenza da un sottoalbero (il nodo radice del sottoalbero NON e' escluso) ---
$subtrees = ['/1/2/55/'];
$assert('figlio diretto', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/', $subtrees), true);
$assert('nipote', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/100/', $subtrees), true);
$assert('il nodo radice del sottoalbero non e\' escluso', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/', $subtrees), false);
$assert('nodo fratello', OpenPANoIndexPolicy::isInSubtrees('/1/2/56/99/', $subtrees), false);
$assert('id che inizia con la stessa cifra (55 vs 555)', OpenPANoIndexPolicy::isInSubtrees('/1/2/555/99/', $subtrees), false);
$assert('nessun sottoalbero configurato', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/', []), false);
$assert('path_string vuoto', OpenPANoIndexPolicy::isInSubtrees('', $subtrees), false);
$assert('piu\' sottoalberi, corrisponde il secondo',
    OpenPANoIndexPolicy::isInSubtrees('/1/2/70/5/', ['/1/2/55/', '/1/2/70/']), true);
$assert('sottoalbero configurato senza slash finale', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/', ['/1/2/55']), true);
$assert('senza slash finale: 55 non confonde 555', OpenPANoIndexPolicy::isInSubtrees('/1/2/555/99/', ['/1/2/55']), false);

// --- condizione SQL per la sitemap ---
$escape = function ($value) {
    return str_replace("'", "''", $value);
};
$assert('nessun sottoalbero: nessuna condizione', OpenPANoIndexPolicy::sitemapSqlCondition([], $escape), null);
$assert('un sottoalbero',
    OpenPANoIndexPolicy::sitemapSqlCondition(['/1/2/55/'], $escape),
    "NOT ((t.path_string LIKE '/1/2/55/%' AND t.path_string <> '/1/2/55/'))");
$assert('due sottoalberi',
    OpenPANoIndexPolicy::sitemapSqlCondition(['/1/2/55/', '/1/2/70/'], $escape),
    "NOT ((t.path_string LIKE '/1/2/55/%' AND t.path_string <> '/1/2/55/') OR (t.path_string LIKE '/1/2/70/%' AND t.path_string <> '/1/2/70/'))");
$assert('il path_string e\' escapato',
    OpenPANoIndexPolicy::sitemapSqlCondition(["/1/'x/"], $escape),
    "NOT ((t.path_string LIKE '/1/''x/%' AND t.path_string <> '/1/''x/'))");

echo $failures === 0 ? "\nOK\n" : "\n$failures FALLITI\n";
exit($failures === 0 ? 0 : 1);
