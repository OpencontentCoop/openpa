<?php

/**
 * ETag e Last-Modified veri sulle pagine del sito.
 *
 * Il kernel eZ manda come Last-Modified l'ora in cui la pagina è stata generata:
 * ogni pagina sembra appena cambiata e un crawler deve rileggerle tutte. Qui,
 * prima che la pagina parta (filtro response/output, intestazioni non ancora
 * inviate):
 * - ETag = impronta dell'HTML generato: cambia appena cambia qualunque parte
 *   della pagina (menu, footer, blocchi, contenuti collegati). Browser e Varnish
 *   la usano per primi (If-None-Match ha la precedenza su If-Modified-Since,
 *   RFC 7232 3.3), quindi nessuno riceve un 304 su una pagina cambiata;
 * - Last-Modified = data di modifica del contenuto mostrato: il più recente tra
 *   l'oggetto, i nodi figli (modified_subnode) e gli oggetti collegati nei due
 *   versi (la pagina di un servizio mostra orari e indirizzo dell'ufficio, quella
 *   di un ufficio i servizi che lo citano). Serve dove l'ETag non arriva al client
 *   (Cloudflare lo toglie quando riscrive l'HTML). Solo per le viste dei nodi che
 *   l'utente può leggere e che non sono composte da blocchi (campo ezpage con
 *   almeno un blocco: liste e ricerche su altre parti del sito o su altri siti,
 *   la data non si calcola senza eseguirle; per loro vale solo l'ETag).
 *
 * Varnish risponde 304 da solo alle richieste condizionali sugli oggetti in cache.
 * Si spegne con openpa.ini [HttpCacheValidators] Status=disabled.
 */
class OpenPAHttpCacheValidators
{
    /** @var int|null nodo della vista content/view in corso */
    private static $nodeId;

    /**
     * Listener content/view: ricorda il nodo della pagina.
     *
     * @param int $nodeId
     * @return int
     */
    public static function onContentView($nodeId)
    {
        self::$nodeId = (int)$nodeId;

        return $nodeId;
    }

    /**
     * Listener response/output: aggiunge ETag e Last-Modified e restituisce la
     * pagina invariata.
     *
     * @param string $output
     * @return string
     */
    public static function onResponseOutput($output)
    {
        if (!self::isEnabled()) {
            return $output;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        if (!self::shouldHandle($method, http_response_code(), headers_sent(), $output)) {
            return $output;
        }

        header('ETag: ' . self::etag($output));

        $lastModified = self::nodeLastModified(self::$nodeId);
        if ($lastModified !== null) {
            header('Last-Modified: ' . self::httpDate($lastModified));
        }

        return $output;
    }

    /**
     * Solo GET/HEAD con risposta 200 e intestazioni non ancora inviate.
     *
     * @param string $method
     * @param int|false $status
     * @param bool $headersSent
     * @param mixed $output
     * @return bool
     */
    public static function shouldHandle($method, $status, $headersSent, $output)
    {
        if ($headersSent || !is_string($output) || $output === '') {
            return false;
        }
        if (!in_array(strtoupper((string)$method), ['GET', 'HEAD'], true)) {
            return false;
        }

        return $status === false || (int)$status === 200;
    }

    /**
     * @param string $output
     * @return string
     */
    public static function etag($output)
    {
        return '"' . md5($output) . '"';
    }

    /**
     * Il più recente tra i timestamp validi, mai nel futuro; null se nessuno è valido.
     *
     * @param int[] $timestamps
     * @param int $now
     * @return int|null
     */
    public static function contentTimestamp(array $timestamps, $now)
    {
        $valid = array_filter(array_map('intval', $timestamps), function ($timestamp) {
            return $timestamp > 0;
        });
        if (empty($valid)) {
            return null;
        }

        return min(max($valid), (int)$now);
    }

    /**
     * @param int $timestamp
     * @return string
     */
    public static function httpDate($timestamp)
    {
        return gmdate('D, d M Y H:i:s', (int)$timestamp) . ' GMT';
    }

    /**
     * Data del contenuto della vista corrente, o null se non va dichiarata
     * (nessun nodo, non leggibile, pagina composta da blocchi).
     *
     * @param int|null $nodeId
     * @return int|null
     */
    private static function nodeLastModified($nodeId)
    {
        if (!$nodeId) {
            return null;
        }
        $node = eZContentObjectTreeNode::fetch($nodeId);
        if (!$node instanceof eZContentObjectTreeNode) {
            return null;
        }
        $object = $node->object();
        if (!$object instanceof eZContentObject || !$object->canRead()) {
            return null;
        }
        $rows = eZDB::instance()->arrayQuery(
            'SELECT ' . self::contentModifiedSql() . ' AS modified'
            . ' FROM ezcontentobject_tree t JOIN ezcontentobject o ON o.id = t.contentobject_id'
            . ' WHERE t.node_id = ' . (int)$nodeId
        );

        return self::contentTimestamp([isset($rows[0]['modified']) ? (int)$rows[0]['modified'] : 0], time());
    }

    /**
     * Espressione SQL della data di modifica del contenuto mostrato da un nodo: la
     * più recente tra l'oggetto, i nodi figli (modified_subnode) e gli oggetti
     * pubblicati collegati nei due versi (relazioni della versione corrente, e
     * oggetti la cui versione corrente punta a questo). Unica regola per
     * Last-Modified delle pagine e <lastmod> della sitemap (OpenPASitemapBuilder),
     * così pagina e sitemap dicono la stessa cosa.
     *
     * @param string $object alias di ezcontentobject
     * @param string $tree alias di ezcontentobject_tree
     * @return string
     */
    public static function contentModifiedSql($object = 'o', $tree = 't')
    {
        $o = preg_replace('/[^a-z0-9_]/i', '', $object);
        $t = preg_replace('/[^a-z0-9_]/i', '', $tree);

        // pagina a blocchi: il campo ezpage della versione pubblicata contiene almeno un blocco
        // (liste automatiche, ricerche, contenuti di altri siti). La data non si può dichiarare
        // senza eseguire i blocchi: NULL, niente Last-Modified né <lastmod>, vale l'ETag.
        // Un campo ezpage vuoto non conta: la pagina mostra figli e collegati, già nella data.
        return "CASE WHEN EXISTS (SELECT 1 FROM ezcontentobject_attribute lm_a"
            . " WHERE lm_a.contentobject_id = $o.id AND lm_a.version = $o.current_version"
            . " AND lm_a.data_type_string = 'ezpage' AND lm_a.data_text LIKE '%<block %')"
            . " THEN NULL ELSE GREATEST($o.modified, $t.modified_subnode,"
            . " COALESCE((SELECT MAX(lm_r1.modified) FROM ezcontentobject_link lm_l1"
            . " JOIN ezcontentobject lm_r1 ON lm_r1.id = lm_l1.to_contentobject_id"
            . " WHERE lm_l1.from_contentobject_id = $o.id AND lm_l1.from_contentobject_version = $o.current_version"
            . " AND lm_r1.status = 1), 0),"
            . " COALESCE((SELECT MAX(lm_r2.modified) FROM ezcontentobject_link lm_l2"
            . " JOIN ezcontentobject lm_r2 ON lm_r2.id = lm_l2.from_contentobject_id AND lm_r2.current_version = lm_l2.from_contentobject_version"
            . " WHERE lm_l2.to_contentobject_id = $o.id AND lm_r2.status = 1), 0)) END";
    }

    private static function isEnabled()
    {
        $ini = eZINI::instance('openpa.ini');

        return !$ini->hasVariable('HttpCacheValidators', 'Status')
            || $ini->variable('HttpCacheValidators', 'Status') !== 'disabled';
    }
}
