<?php

/**
 * Regole "non indicizzare" (meta robots noindex e sitemap) per i contenuti sotto cartelle scelte dall'ente.
 *
 * Configurazione: openpa.ini [NoIndex]
 *  - SubtreeRemoteIds[]: remote id dei nodi che non vanno indicizzati, insieme a tutto cio' che sta sotto
 *    (il nodo indicato e i suoi discendenti)
 *  - ModuleNames[]: nomi di moduli eZ (pagine che non sono nodi, es. albo_pretorio) che non vanno indicizzati
 *
 * Costo per pagina non in cache: nessuna query sui moduli senza path, una sola query
 * (indice unico su ezcontentobject.remote_id) sulle pagine di contenuto. I nodi della pagina arrivano da
 * module_result.path, che eZ calcola comunque.
 *
 * Non si usa robots.txt (Disallow): impedirebbe a Google di leggere il noindex.
 */
class OpenPANoIndexPolicy
{
    const INI_GROUP = 'NoIndex';

    /** @var array[]|null elenco di ['node_id' => int, 'path_string' => string] dei nodi configurati */
    private static $subtrees;

    /**
     * Vero se il path_string e' quello di uno dei sottoalberi o di un suo discendente.
     * @param string $pathString es. '/1/2/55/99/'
     * @param string[] $subtreePathStrings es. ['/1/2/55/']
     * @return bool
     */
    public static function isInSubtrees($pathString, array $subtreePathStrings)
    {
        $pathString = (string)$pathString;
        if ($pathString === '') {
            return false;
        }
        foreach ($subtreePathStrings as $subtree) {
            $subtree = rtrim((string)$subtree, '/') . '/';
            if ($subtree === '/') {
                continue;
            }
            if (strpos($pathString, $subtree) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Id dei nodi dalla "path" del module_result di eZ: gli antenati e, per ultimo, il nodo corrente.
     * @param array $modulePath es. [['node_id' => 2], ['node_id' => 98], ['node_id' => 1689]]
     * @return int[] es. [2, 98, 1689]
     */
    public static function pathNodeIds(array $modulePath)
    {
        $ids = [];
        foreach ($modulePath as $item) {
            if (is_array($item) && isset($item['node_id']) && (int)$item['node_id'] > 0) {
                $ids[] = (int)$item['node_id'];
            }
        }
        return $ids;
    }

    /**
     * @param int[] $pathNodeIds nodo corrente e suoi antenati
     * @param int[] $subtreeNodeIds
     * @return bool vero se uno dei nodi della path e' un sottoalbero configurato
     */
    public static function isInSubtreeNodeIds(array $pathNodeIds, array $subtreeNodeIds)
    {
        return count(array_intersect($pathNodeIds, $subtreeNodeIds)) > 0;
    }

    /**
     * @param string $moduleName modulo eZ richiesto, es. 'albo_pretorio'
     * @param string[] $configured nomi di modulo configurati
     * @return bool
     */
    public static function matchesModule($moduleName, array $configured)
    {
        $moduleName = strtolower(trim((string)$moduleName));
        if ($moduleName === '') {
            return false;
        }
        foreach ($configured as $name) {
            if (strtolower(trim((string)$name)) === $moduleName) {
                return true;
            }
        }
        return false;
    }

    /**
     * Condizione WHERE (alias t = ezcontentobject_tree) che toglie dalla sitemap i sottoalberi (nodo e discendenti).
     * @param string[] $subtreePathStrings
     * @param callable $escape escape di una stringa per SQL
     * @return string|null null se non c'e' nulla da escludere
     */
    public static function sitemapSqlCondition(array $subtreePathStrings, callable $escape)
    {
        $parts = [];
        foreach ($subtreePathStrings as $subtree) {
            $subtree = rtrim((string)$subtree, '/') . '/';
            if ($subtree === '/') {
                continue;
            }
            $escaped = $escape($subtree);
            $parts[] = "t.path_string LIKE '" . $escaped . "%'";
        }
        if (empty($parts)) {
            return null;
        }
        return 'NOT (' . implode(' OR ', $parts) . ')';
    }

    // ---- parte che usa il kernel eZ ----

    /**
     * @return bool vero se l'ente ha configurato almeno una regola
     */
    public static function isEnabled()
    {
        return count(self::getSubtreeRemoteIds()) > 0 || count(self::getModuleNames()) > 0;
    }

    /**
     * Vero se la pagina corrente non va indicizzata: modulo configurato, nodo configurato o sua discendenza.
     * @param array $modulePath "path" del module_result (antenati + nodo corrente)
     * @param string $moduleName modulo eZ richiesto (module_params.module_name)
     * @return bool
     */
    public static function isNoIndexPage(array $modulePath, $moduleName)
    {
        if (!self::isEnabled()) {
            return false;
        }
        return self::matchesModule($moduleName, self::getModuleNames()) || self::isNoIndexModulePath($modulePath);
    }

    /**
     * Vero se la pagina e' uno dei nodi configurati o sta sotto uno di essi.
     * @param array $modulePath "path" del module_result (antenati + nodo corrente)
     * @return bool
     */
    public static function isNoIndexModulePath(array $modulePath)
    {
        if (!self::isEnabled()) {
            return false;
        }
        $nodeIds = self::pathNodeIds($modulePath);
        if (empty($nodeIds)) {
            return false; // modulo senza path: nessuna query
        }
        return self::isInSubtreeNodeIds($nodeIds, array_column(self::getSubtrees(), 'node_id'));
    }

    /**
     * path_string dei sottoalberi configurati (per la sitemap).
     * @return string[]
     */
    public static function getSubtreePathStrings()
    {
        return array_column(self::getSubtrees(), 'path_string');
    }

    /**
     * @param eZContentObjectTreeNode $node
     * @return bool
     */
    public static function isNoIndexNode(eZContentObjectTreeNode $node)
    {
        if (!self::isEnabled()) {
            return false;
        }
        return self::isInSubtrees($node->attribute('path_string'), self::getSubtreePathStrings());
    }

    public static function resetCache()
    {
        self::$subtrees = null;
    }

    /**
     * Nodo principale dei remote id configurati, con una sola query.
     * @return array[]
     */
    private static function getSubtrees()
    {
        if (self::$subtrees === null) {
            self::$subtrees = [];
            $remoteIds = self::getSubtreeRemoteIds();
            if (!empty($remoteIds)) {
                $db = eZDB::instance();
                $quoted = array_map(function ($remoteId) use ($db) {
                    return "'" . $db->escapeString($remoteId) . "'";
                }, $remoteIds);
                $rows = $db->arrayQuery(
                    'SELECT t.node_id, t.path_string FROM ezcontentobject o '
                    . 'INNER JOIN ezcontentobject_tree t ON t.contentobject_id = o.id AND t.node_id = t.main_node_id '
                    . 'WHERE ' . $db->generateSQLINStatement($quoted, 'o.remote_id', false, false, false)
                );
                foreach ((array)$rows as $row) {
                    self::$subtrees[] = ['node_id' => (int)$row['node_id'], 'path_string' => (string)$row['path_string']];
                }
            }
        }
        return self::$subtrees;
    }

    /**
     * @return string[]
     */
    private static function getSubtreeRemoteIds()
    {
        return self::iniList('SubtreeRemoteIds');
    }

    /**
     * @return string[]
     */
    private static function getModuleNames()
    {
        return self::iniList('ModuleNames');
    }

    /**
     * @param string $name
     * @return string[]
     */
    private static function iniList($name)
    {
        $ini = eZINI::instance('openpa.ini');
        if (!$ini->hasVariable(self::INI_GROUP, $name)) {
            return [];
        }
        return array_values(array_filter(array_map('trim', (array)$ini->variable(self::INI_GROUP, $name))));
    }
}
