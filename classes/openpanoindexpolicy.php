<?php

/**
 * Regole "non indicizzare" (meta robots noindex e sitemap) per i contenuti sotto cartelle scelte dall'ente.
 *
 * Configurazione: openpa.ini [NoIndex]
 *  - SubtreeRemoteIds[]: remote id dei nodi i cui discendenti non vanno indicizzati
 *    (il nodo indicato NON e' escluso, solo cio' che sta sotto)
 *
 * Default: vuoto, nessun effetto e nessuna query.
 *
 * Non si usa robots.txt (Disallow): impedirebbe a Google di leggere il noindex.
 */
class OpenPANoIndexPolicy
{
    const INI_GROUP = 'NoIndex';

    /** @var string[]|null */
    private static $subtreePathStrings;

    /**
     * Vero se il path_string e' un discendente (non il nodo stesso) di uno dei sottoalberi.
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
            if ($pathString !== $subtree && strpos($pathString, $subtree) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Condizione WHERE (alias t = ezcontentobject_tree) che toglie dalla sitemap i discendenti dei sottoalberi.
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
            $parts[] = "(t.path_string LIKE '" . $escaped . "%' AND t.path_string <> '" . $escaped . "')";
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
        return count(self::getSubtreeRemoteIds()) > 0;
    }

    /**
     * path_string dei sottoalberi configurati (per la sitemap e per il noindex delle pagine).
     * @return string[]
     */
    public static function getSubtreePathStrings()
    {
        if (self::$subtreePathStrings === null) {
            $pathStrings = [];
            foreach (self::getSubtreeRemoteIds() as $remoteId) {
                $object = eZContentObject::fetchByRemoteID($remoteId);
                $node = $object instanceof eZContentObject ? $object->mainNode() : null;
                if ($node instanceof eZContentObjectTreeNode) {
                    $pathStrings[] = $node->attribute('path_string');
                }
            }
            self::$subtreePathStrings = $pathStrings;
        }
        return self::$subtreePathStrings;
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

    /**
     * @param int $nodeId
     * @return bool
     */
    public static function isNoIndexNodeId($nodeId)
    {
        if ((int)$nodeId <= 0 || !self::isEnabled()) {
            return false;
        }
        $node = eZContentObjectTreeNode::fetch((int)$nodeId);
        return $node instanceof eZContentObjectTreeNode && self::isNoIndexNode($node);
    }

    public static function resetCache()
    {
        self::$subtreePathStrings = null;
    }

    /**
     * @return string[]
     */
    private static function getSubtreeRemoteIds()
    {
        $ini = eZINI::instance('openpa.ini');
        if (!$ini->hasVariable(self::INI_GROUP, 'SubtreeRemoteIds')) {
            return [];
        }
        return array_values(array_filter(array_map('trim', (array)$ini->variable(self::INI_GROUP, 'SubtreeRemoteIds'))));
    }
}
