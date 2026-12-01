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

// --- sottoalbero: il nodo configurato e i suoi discendenti ---
$subtrees = ['/1/2/55/'];
$assert('figlio diretto', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/', $subtrees), true);
$assert('nipote', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/100/', $subtrees), true);
$assert('il nodo configurato stesso', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/', $subtrees), true);
$assert('il padre del nodo configurato no', OpenPANoIndexPolicy::isInSubtrees('/1/2/', $subtrees), false);
$assert('nodo fratello', OpenPANoIndexPolicy::isInSubtrees('/1/2/56/99/', $subtrees), false);
$assert('id che inizia con la stessa cifra (55 vs 555)', OpenPANoIndexPolicy::isInSubtrees('/1/2/555/99/', $subtrees), false);
$assert('nessun sottoalbero configurato', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/', []), false);
$assert('path_string vuoto', OpenPANoIndexPolicy::isInSubtrees('', $subtrees), false);
$assert('piu\' sottoalberi, corrisponde il secondo',
    OpenPANoIndexPolicy::isInSubtrees('/1/2/70/5/', ['/1/2/55/', '/1/2/70/']), true);
$assert('sottoalbero configurato senza slash finale', OpenPANoIndexPolicy::isInSubtrees('/1/2/55/99/', ['/1/2/55']), true);
$assert('senza slash finale: 55 non confonde 555', OpenPANoIndexPolicy::isInSubtrees('/1/2/555/99/', ['/1/2/55']), false);

// --- nodi dalla path del module_result (antenati e, per ultimo, il nodo corrente) ---
$modulePath = [
    ['text' => 'Amministrazione', 'url' => '/content/view/full/71', 'node_id' => 71],
    ['text' => 'Documenti albo pretorio', 'url' => '/content/view/full/98', 'node_id' => 98],
    ['text' => 'Atto', 'url' => false, 'node_id' => 1689],
];
$assert('path: antenati e nodo corrente', OpenPANoIndexPolicy::pathNodeIds($modulePath), [71, 98, 1689]);
$assert('path: home (solo il nodo corrente)', OpenPANoIndexPolicy::pathNodeIds([['node_id' => 2]]), [2]);
$assert('path vuota', OpenPANoIndexPolicy::pathNodeIds([]), []);
$assert('path: voci senza node_id ignorate',
    OpenPANoIndexPolicy::pathNodeIds([['text' => 'x'], ['node_id' => '98'], ['node_id' => 0], ['node_id' => 5]]), [98, 5]);
$assert('un antenato e\' configurato', OpenPANoIndexPolicy::isInSubtreeNodeIds([71, 98, 1689], [98]), true);
$assert('il nodo corrente e\' configurato (la cartella stessa)', OpenPANoIndexPolicy::isInSubtreeNodeIds([71, 98], [98]), true);
$assert('nessun nodo della path e\' configurato', OpenPANoIndexPolicy::isInSubtreeNodeIds([71, 98, 1689], [99]), false);
$assert('nessun sottoalbero configurato', OpenPANoIndexPolicy::isInSubtreeNodeIds([71, 98], []), false);
$assert('un figlio della cartella ma non la cartella padre', OpenPANoIndexPolicy::isInSubtreeNodeIds([71], [98]), false);

// --- moduli eZ (pagine che non sono nodi), senza distinzione di maiuscole e spazi ---
$assert('modulo configurato', OpenPANoIndexPolicy::matchesModule('albo_pretorio', ['albo_pretorio']), true);
$assert('modulo: maiuscole e spazi ignorati', OpenPANoIndexPolicy::matchesModule(' Albo_Pretorio ', ['albo_pretorio']), true);
$assert('modulo non configurato', OpenPANoIndexPolicy::matchesModule('content', ['albo_pretorio']), false);
$assert('modulo: confronto esatto, non parziale', OpenPANoIndexPolicy::matchesModule('albo_pretorio_x', ['albo_pretorio']), false);
$assert('modulo: nessuno configurato', OpenPANoIndexPolicy::matchesModule('albo_pretorio', []), false);
$assert('modulo: nome richiesto vuoto', OpenPANoIndexPolicy::matchesModule('', ['', 'albo_pretorio']), false);

// --- condizione SQL per la sitemap ---
$escape = function ($value) {
    return str_replace("'", "''", $value);
};
$assert('nessun sottoalbero: nessuna condizione', OpenPANoIndexPolicy::sitemapSqlCondition([], $escape), null);
$assert('un sottoalbero',
    OpenPANoIndexPolicy::sitemapSqlCondition(['/1/2/55/'], $escape),
    "NOT (t.path_string LIKE '/1/2/55/%')");
$assert('due sottoalberi',
    OpenPANoIndexPolicy::sitemapSqlCondition(['/1/2/55/', '/1/2/70/'], $escape),
    "NOT (t.path_string LIKE '/1/2/55/%' OR t.path_string LIKE '/1/2/70/%')");
$assert('il path_string e\' escapato',
    OpenPANoIndexPolicy::sitemapSqlCondition(["/1/'x/"], $escape),
    "NOT (t.path_string LIKE '/1/''x/%')");

echo $failures === 0 ? "\nOK\n" : "\n$failures FALLITI\n";
exit($failures === 0 ? 0 : 1);
