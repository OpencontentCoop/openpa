<?php
/**
 * Test della logica pura di OpenPAHttpCacheValidators (ETag e Last-Modified veri).
 * Non richiede il kernel eZ.
 *
 * Run:
 *   docker run --rm -v "$PWD":/app -w /app php:7.4-cli php tests/test_httpcachevalidators.php   (dalla cartella openpa)
 */

require_once __DIR__ . '/../classes/openpahttpcachevalidators.php';

$failures = 0;
$assert = function ($label, $actual, $expected) use (&$failures) {
    if ($actual === $expected) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label\n     atteso: " . var_export($expected, true) . "\n     ottenuto: " . var_export($actual, true) . "\n";
};

// quando aggiungere le intestazioni
$assert('GET 200', OpenPAHttpCacheValidators::shouldHandle('GET', 200, false, '<html>'), true);
$assert('HEAD 200', OpenPAHttpCacheValidators::shouldHandle('head', 200, false, '<html>'), true);
$assert('stato non leggibile (CLI)', OpenPAHttpCacheValidators::shouldHandle('GET', false, false, '<html>'), true);
$assert('POST escluso', OpenPAHttpCacheValidators::shouldHandle('POST', 200, false, '<html>'), false);
$assert('404 escluso', OpenPAHttpCacheValidators::shouldHandle('GET', 404, false, '<html>'), false);
$assert('redirect escluso', OpenPAHttpCacheValidators::shouldHandle('GET', 302, false, ''), false);
$assert('intestazioni già inviate', OpenPAHttpCacheValidators::shouldHandle('GET', 200, true, '<html>'), false);
$assert('corpo vuoto', OpenPAHttpCacheValidators::shouldHandle('GET', 200, false, ''), false);
$assert('corpo non stringa', OpenPAHttpCacheValidators::shouldHandle('GET', 200, false, null), false);

// ETag: stabile per lo stesso HTML, diverso appena cambia qualcosa
$page = '<html><body><nav>Menu</nav><main>Contenuto</main></body></html>';
$assert('ETag tra virgolette', (bool)preg_match('/^"[0-9a-f]{32}"$/', OpenPAHttpCacheValidators::etag($page)), true);
$assert('ETag stabile', OpenPAHttpCacheValidators::etag($page), OpenPAHttpCacheValidators::etag($page));
$assert('ETag cambia col menu', OpenPAHttpCacheValidators::etag($page) === OpenPAHttpCacheValidators::etag(str_replace('Menu', 'Menu nuovo', $page)), false);

// data del contenuto
$now = 1798473600; // 2026-12-28
$assert('il più recente tra oggetto e figli', OpenPAHttpCacheValidators::contentTimestamp([1760000000, 1790000000], $now), 1790000000);
$assert('figli più vecchi dell\'oggetto', OpenPAHttpCacheValidators::contentTimestamp([1790000000, 1760000000], $now), 1790000000);
$assert('zeri ignorati', OpenPAHttpCacheValidators::contentTimestamp([0, 1760000000], $now), 1760000000);
$assert('nessuna data valida', OpenPAHttpCacheValidators::contentTimestamp([0, -1], $now), null);
$assert('mai nel futuro', OpenPAHttpCacheValidators::contentTimestamp([$now + 3600], $now), $now);
$assert('data HTTP', OpenPAHttpCacheValidators::httpDate(1790000000), 'Mon, 21 Sep 2026 14:13:20 GMT');

// regola unica della data (pagina e sitemap): oggetto, figli, collegamenti nei due versi
$sql = OpenPAHttpCacheValidators::contentModifiedSql();
$assert('SQL: data oggetto', strpos($sql, 'THEN NULL ELSE GREATEST(o.modified, t.modified_subnode,') !== false, true);
$assert('SQL: collegamenti in uscita sulla versione corrente', strpos($sql, 'lm_l1.from_contentobject_id = o.id AND lm_l1.from_contentobject_version = o.current_version') !== false, true);
$assert('SQL: collegamenti in entrata da versioni correnti', strpos($sql, 'lm_r2.current_version = lm_l2.from_contentobject_version') !== false && strpos($sql, 'lm_l2.to_contentobject_id = o.id') !== false, true);
$assert('SQL: solo oggetti pubblicati', substr_count($sql, '.status = 1'), 2);
$assert('SQL: pagina a blocchi senza data (solo con un blocco nel campo ezpage)', strpos($sql, "CASE WHEN EXISTS (SELECT 1 FROM ezcontentobject_attribute lm_a WHERE lm_a.contentobject_id = o.id AND lm_a.version = o.current_version AND lm_a.data_type_string = 'ezpage' AND lm_a.data_text LIKE '%<block %') THEN NULL") === 0, true);
$assert('SQL: chiusa la CASE', substr($sql, -4), ' END');
$assert('SQL: alias ripuliti', strpos(OpenPAHttpCacheValidators::contentModifiedSql("x'; DROP", 'tt'), "x'") === false, true);
$assert('SQL: alias personalizzati', strpos(OpenPAHttpCacheValidators::contentModifiedSql('obj', 'tr'), 'GREATEST(obj.modified, tr.modified_subnode,') !== false, true);
$sitemap = file_get_contents(__DIR__ . '/../classes/openpasitemapbuilder.php');
$assert('sitemap usa la stessa regola (contenuti, pagine, menu)', substr_count($sitemap, 'OpenPAHttpCacheValidators::contentModifiedSql()'), 3);

// impostazioni: listener registrati, acceso di default
$site = file_get_contents(__DIR__ . '/../settings/site.ini.append.php');
$assert('listener content/view', strpos($site, 'Listeners[]=content/view@OpenPAHttpCacheValidators::onContentView') !== false, true);
$assert('listener response/output', strpos($site, 'Listeners[]=response/output@OpenPAHttpCacheValidators::onResponseOutput') !== false, true);
$ini = file_get_contents(__DIR__ . '/../settings/openpa.ini');
$assert('openpa.ini: acceso di default', (bool)preg_match('/^\[HttpCacheValidators\]\s*$(?:(?!^\[).)*^Status=enabled\s*$/ms', $ini), true);

echo $failures === 0 ? "\nOK\n" : "\n$failures FALLITI\n";
exit($failures === 0 ? 0 : 1);
