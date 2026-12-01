<?php
/**
 * Test di integrazione delle regole "non indicizzare" (openpa.ini [NoIndex]): richiede il kernel eZ e un DB
 * con almeno un Documento. Non scrive contenuti: la configurazione e' impostata solo in memoria.
 * Svuota la cache della sitemap del sito su cui gira: non lanciarlo in produzione.
 *
 * Run (dalla root di eZ):
 *   php extension/openpa/tests/test_noindex_integration.php -s<siteaccess_frontend>
 */
require 'autoload.php';

$script = eZScript::instance([
    'description' => "Test di integrazione di OpenPANoIndexPolicy\n\n",
    'use-session' => false,
    'use-modules' => true,
    'use-extensions' => true,
]);
$script->startup();
$script->getOptions();
$script->initialize();

$failures = 0;
$assert = function ($label, $condition, $detail = '') use (&$failures) {
    if ($condition) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label" . ($detail !== '' ? "\n     $detail" : '') . "\n";
};

$ini = eZINI::instance('openpa.ini');
$setConfig = function (array $subtrees, array $modules = []) use ($ini) {
    $ini->setVariable('NoIndex', 'SubtreeRemoteIds', $subtrees);
    $ini->setVariable('NoIndex', 'ModuleNames', $modules);
    OpenPANoIndexPolicy::resetCache();
    OpenPASitemapBuilder::clearServerCache();
};

// "path" del module_result come la costruisce eZ (eznodeviewfunctions): antenati + nodo corrente
$modulePathFor = function ($nodeId) {
    $node = eZContentObjectTreeNode::fetch($nodeId);
    $path = [];
    foreach ($node->attribute('path') as $parent) {
        $path[] = ['node_id' => $parent->attribute('node_id')];
    }
    $path[] = ['node_id' => (int)$nodeId];
    return $path;
};
$isNoIndex = function ($nodeId) use ($modulePathFor) {
    return OpenPANoIndexPolicy::isNoIndexModulePath($modulePathFor($nodeId));
};

// output reale di {openpa_no_index_if_needed()} per un module_result e un modulo eZ richiesto
$operatorOutputFor = function (array $moduleResult, $moduleName) {
    $GLOBALS['eZRequestedModuleParams'] = ['module_name' => $moduleName, 'function_name' => 'view', 'parameters' => []];
    $operator = new OpenPAOperator();
    $tpl = eZTemplate::factory();
    $tpl->setVariable('module_result', $moduleResult);
    $name = 'openpa_no_index_if_needed';
    $params = [];
    $root = '';
    $current = '';
    $value = null;
    $named = [];
    $operator->modify($tpl, $name, $params, $root, $current, $value, $named);
    return (string)$value;
};
// ... per un nodo, come content/view
$operatorOutput = function ($nodeId) use ($modulePathFor, $operatorOutputFor) {
    return $operatorOutputFor(['path' => $modulePathFor($nodeId), 'content_info' => ['node_id' => $nodeId]], 'content');
};

// tutti gli URL (path) della sitemap, sezioni e pagine comprese
$sitemapPaths = function () {
    OpenPASitemapBuilder::clearServerCache();
    $builder = new OpenPASitemapBuilder(OpenPACrawlPolicy::instance());
    $paths = [];
    foreach ($builder->getSectionLocations() as $location) {
        $xml = $builder->getSectionXml($location['section'], $location['page']);
        $dom = new DOMDocument();
        $dom->loadXML($xml);
        foreach ($dom->getElementsByTagName('loc') as $loc) {
            $paths[] = (string)parse_url($loc->nodeValue, PHP_URL_PATH);
        }
    }
    return $paths;
};
$countUnder = function (array $paths, $folderPath) {
    $prefix = rtrim($folderPath, '/') . '/';
    return count(array_filter($paths, function ($path) use ($prefix) {
        return strpos($path, $prefix) === 0;
    }));
};

// ---- dati reali: una cartella che contiene Documenti ----
// la cartella (non la home) con piu' Documenti
$db = eZDB::instance();
$rows = $db->arrayQuery(
    "SELECT t.parent_node_id AS parent_id, COUNT(*) AS total
     FROM ezcontentobject_tree t
     INNER JOIN ezcontentobject o ON o.id = t.contentobject_id AND o.status = 1
     INNER JOIN ezcontentclass c ON c.id = o.contentclass_id AND c.version = 0 AND c.identifier = 'document'
     WHERE t.node_id = t.main_node_id AND t.parent_node_id <> 2
     GROUP BY t.parent_node_id ORDER BY total DESC LIMIT 1"
);
$documents = [];
if (!empty($rows)) {
    $documents = eZContentObjectTreeNode::subTreeByNodeID([
        'Depth' => 1,
        'DepthOperator' => 'eq',
        'ClassFilterType' => 'include',
        'ClassFilterArray' => ['document'],
        'Limit' => 50,
        'MainNodeOnly' => true,
    ], (int)$rows[0]['parent_id']);
}
$doc = !empty($documents) ? $documents[0] : null;
if (!$doc) {
    echo "FAIL nessuna cartella con Documenti (fuori dalla home) trovata nel DB\n";
    $script->shutdown(1);
    exit(1);
}
$folder = $doc->attribute('parent');
$folderRemoteId = $folder->attribute('object')->attribute('remote_id');
$docId = $doc->attribute('node_id');
$folderId = $folder->attribute('node_id');
$otherNode = eZContentObjectTreeNode::fetch(2); // home: fuori dalla cartella
echo "documento nodo $docId, cartella nodo $folderId ($folderRemoteId)\n";

// un sito di sviluppo e' noindex per intero e non permetterebbe di vedere il meta aggiunto dalle regole:
// in memoria lo si rende indicizzabile (valori originali ripristinati alla fine)
$siteIni = eZINI::instance();
$original = [
    'MetaNoIndex' => $siteIni->hasVariable('SiteSettings', 'MetaNoIndex') ? $siteIni->variable('SiteSettings', 'MetaNoIndex') : null,
    'EnableRobots' => $ini->hasVariable('Seo', 'EnableRobots') ? $ini->variable('Seo', 'EnableRobots') : null,
];
$original['DisabledDomainList'] = $ini->hasVariable('Seo', 'DisabledDomainList') ? $ini->variable('Seo', 'DisabledDomainList') : null;
$siteIni->setVariable('SiteSettings', 'MetaNoIndex', 'disabled');
$ini->setVariable('Seo', 'EnableRobots', 'enabled');
// l'host di sviluppo e' in [Seo] DisabledDomainList e OpenPAINI ne tiene il risultato in una variabile statica privata
$ini->setVariable('Seo', 'DisabledDomainList', ['host-che-non-esiste.invalid']);
$resetSeoData = function () {
    $property = new ReflectionProperty('OpenPAINI', 'seoData');
    $property->setAccessible(true);
    $property->setValue(null, null);
};
$resetSeoData();
// la home non e' mai esclusa dalle regole di prodotto: se ha il meta, il sito e' noindex per intero
$siteWideNoIndex = strpos($operatorOutput($otherNode->attribute('node_id')), 'NOINDEX') !== false;
echo $siteWideNoIndex
    ? "il sito resta noindex per intero anche forzando le impostazioni (SiteURL=" . $siteIni->variable('SiteSettings', 'SiteURL')
        . ', MetaNoIndex=' . var_export($siteIni->hasVariable('SiteSettings', 'MetaNoIndex') ? $siteIni->variable('SiteSettings', 'MetaNoIndex') : null, true)
        . ', Seo/EnableRobots=' . var_export(OpenPAINI::variable('Seo', 'EnableRobots'), true) . ")\n"
    : "sito reso indicizzabile in memoria per il test del meta\n";

// ---- 0. default di prodotto: i Documenti della cartella "Documenti albo pretorio" non si indicizzano ----
$albo = 'b5cd50ff40706b1520e7b56fb4d18481';
$defaults = $ini->hasVariable('NoIndex', 'SubtreeRemoteIds') ? (array)$ini->variable('NoIndex', 'SubtreeRemoteIds') : [];
$assert('default di prodotto: remote id di Documenti albo pretorio configurato', in_array($albo, $defaults, true), implode(', ', $defaults));
$defaultModules = $ini->hasVariable('NoIndex', 'ModuleNames') ? (array)$ini->variable('NoIndex', 'ModuleNames') : [];
$assert('default di prodotto: modulo albo_pretorio configurato', in_array('albo_pretorio', $defaultModules, true), implode(', ', $defaultModules));
if ($folderRemoteId === $albo) {
    OpenPANoIndexPolicy::resetCache();
    $assert('default di prodotto: il documento dell\'albo e\' escluso senza altra configurazione', $isNoIndex($docId) === true);
} else {
    echo "skip default sul documento: la cartella scelta dal test non e' quella dell'albo\n";
}

// ---- 1. senza configurazione non cambia nulla ----
$setConfig([]);
$assert('default: regole non attive', OpenPANoIndexPolicy::isEnabled() === false);
$assert('default: documento indicizzabile', $isNoIndex($docId) === false);
$basePaths = $sitemapPaths();
$folderPath = '/' . $folder->attribute('url_alias');
$baseUnder = $countUnder($basePaths, $folderPath);
echo "sitemap di base: " . count($basePaths) . " URL, $baseUnder sotto $folderPath\n";

// ---- 2. per sottoalbero ----
$setConfig([$folderRemoteId]);
$assert('sottoalbero: regole attive', OpenPANoIndexPolicy::isEnabled() === true);
$assert('sottoalbero: il documento figlio e\' escluso', $isNoIndex($docId) === true);
$assert('sottoalbero: la cartella stessa e\' esclusa', $isNoIndex($folderId) === true);
$assert('sottoalbero: la home non e\' esclusa', $isNoIndex($otherNode->attribute('node_id')) === false);
$assert('sottoalbero: il padre della cartella non e\' escluso', $isNoIndex($folder->attribute('parent_node_id')) === false);
if ($siteWideNoIndex) {
    echo "skip meta robots: il sito e' gia' noindex per intero (MetaNoIndex/EnableRobots)\n";
} else {
    $assert('sottoalbero: meta robots noindex sul documento', strpos($operatorOutput($docId), 'content="NOINDEX,NOFOLLOW"') !== false);
    $assert('sottoalbero: meta robots noindex sulla cartella stessa', strpos($operatorOutput($folderId), 'content="NOINDEX,NOFOLLOW"') !== false);
    $assert('sottoalbero: nessun meta sulla home', $operatorOutput($otherNode->attribute('node_id')) === '');
}
$paths = $sitemapPaths();
$folderInBase = in_array($folderPath, $basePaths, true);
echo 'sitemap di base: la cartella ' . ($folderInBase ? 'c\'e\'' : 'non c\'e\'') . "\n";
$assert('sitemap: di base la cartella ha documenti da escludere (il test discrimina)', $baseUnder > 0, "URL sotto $folderPath: $baseUnder");
$assert('sitemap: nessun documento della cartella', $countUnder($paths, $folderPath) === 0, 'URL rimasti: ' . $countUnder($paths, $folderPath));
$assert('sitemap: nemmeno la cartella stessa', !in_array($folderPath, $paths, true));
$expectedRemoved = $baseUnder + ($folderInBase ? 1 : 0);
$assert('sitemap: tolti solo la cartella e i suoi documenti', count($paths) === count($basePaths) - $expectedRemoved,
    'base ' . count($basePaths) . ', ora ' . count($paths) . ', attesi ' . (count($basePaths) - $expectedRemoved));

// ---- 2b. peso per pagina: gli antenati arrivano da module_result.path, il remote id si risolve con una query ----
$assert('path e path_string danno lo stesso risultato sul documento',
    OpenPANoIndexPolicy::isNoIndexNode(eZContentObjectTreeNode::fetch($docId)) === $isNoIndex($docId));
$assert('path e path_string danno lo stesso risultato sulla cartella',
    OpenPANoIndexPolicy::isNoIndexNode(eZContentObjectTreeNode::fetch($folderId)) === $isNoIndex($folderId));
$countQueries = function (callable $fn) use ($db) {
    $db->setIsSQLOutputEnabled(true);
    $before = $db->NumQueries;
    $fn();
    $count = $db->NumQueries - $before;
    $db->setIsSQLOutputEnabled(false);
    return $count;
};
$docPath = $modulePathFor($docId);
$homePath = $modulePathFor($otherNode->attribute('node_id'));
OpenPANoIndexPolicy::resetCache();
$assert('modulo senza path: nessuna query', $countQueries(function () {
    OpenPANoIndexPolicy::isNoIndexModulePath([]);
}) === 0);
$homeQueries = $countQueries(function () use ($homePath) {
    OpenPANoIndexPolicy::isNoIndexModulePath($homePath);
});
$assert('home: al massimo una query', $homeQueries <= 1, "query: $homeQueries");
OpenPANoIndexPolicy::resetCache();
$firstPageQueries = $countQueries(function () use ($docPath) {
    OpenPANoIndexPolicy::isNoIndexModulePath($docPath);
});
$assert('pagina di un documento: una sola query', $firstPageQueries === 1, "query: $firstPageQueries");
$assert('stessa richiesta, seconda chiamata: nessuna query', $countQueries(function () use ($docPath) {
    OpenPANoIndexPolicy::isNoIndexModulePath($docPath);
}) === 0);
$setConfig([]);
$assert('regola non configurata: nessuna query', $countQueries(function () use ($docPath) {
    OpenPANoIndexPolicy::isNoIndexModulePath($docPath);
}) === 0);

// ---- 2c. moduli eZ (es. /albo_pretorio, che non e' un nodo) ----
// path come la costruisce modules/albo_pretorio: un solo elemento, senza node_id
$modulePage = ['path' => [['text' => 'Albo Pretorio', 'url' => false]], 'content_info' => ['node_id' => null]];
$setConfig([], ['albo_pretorio']);
$assert('modulo: regole attive', OpenPANoIndexPolicy::isEnabled() === true);
$assert('modulo: la pagina del modulo e\' esclusa', OpenPANoIndexPolicy::isNoIndexPage($modulePage['path'], 'albo_pretorio') === true);
$assert('modulo: un altro modulo no', OpenPANoIndexPolicy::isNoIndexPage($modulePage['path'], 'user') === false);
$assert('modulo: senza nessuna query', $countQueries(function () use ($modulePage) {
    OpenPANoIndexPolicy::isNoIndexPage($modulePage['path'], 'albo_pretorio');
}) === 0);
if (!$siteWideNoIndex) {
    $assert('modulo: meta robots noindex su /albo_pretorio',
        strpos($operatorOutputFor($modulePage, 'albo_pretorio'), 'content="NOINDEX,NOFOLLOW"') !== false);
    $assert('modulo: nessun meta su un altro modulo', $operatorOutputFor($modulePage, 'user') === '');
    $assert('modulo: i contenuti restano indicizzabili', $operatorOutput($docId) === '');
}

// ---- 3. voci vuote ignorate ----
$setConfig(['', '  '], ['', ' ']);
$assert('voci vuote: regole non attive', OpenPANoIndexPolicy::isEnabled() === false && $isNoIndex($docId) === false);

// ---- 4. remote id inesistente: nessuna esclusione, nessun errore ----
$setConfig(['remote-id-che-non-esiste']);
$assert('sottoalbero inesistente: nessuna esclusione', $isNoIndex($docId) === false);
$assert('sottoalbero inesistente: sitemap invariata', count($sitemapPaths()) === count($basePaths));

// ripristino
$setConfig([]);
$siteIni->setVariable('SiteSettings', 'MetaNoIndex', (string)$original['MetaNoIndex']);
$ini->setVariable('Seo', 'EnableRobots', (string)$original['EnableRobots']);
$ini->setVariable('Seo', 'DisabledDomainList', (array)$original['DisabledDomainList']);
$resetSeoData();
OpenPASitemapBuilder::clearCache();

echo $failures === 0 ? "\nOK\n" : "\n$failures test falliti\n";
$script->shutdown($failures === 0 ? 0 : 1);
