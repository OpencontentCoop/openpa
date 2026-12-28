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
 *   l'utente può leggere e che non sono composte da blocchi (attributo ezpage:
 *   mostrano contenuti di altre parti del sito, la data del nodo non basterebbe).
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
        foreach ($object->dataMap() as $attribute) {
            if ($attribute->attribute('data_type_string') === 'ezpage') {
                return null;
            }
        }

        return self::contentTimestamp(
            [
                (int)$object->attribute('modified'),
                (int)$node->attribute('modified_subnode'),
                self::relatedModified((int)$object->attribute('id'), (int)$object->attribute('current_version')),
            ],
            time()
        );
    }

    /**
     * Data di modifica più recente tra gli oggetti pubblicati collegati all'oggetto,
     * nei due versi (relazioni della versione corrente, e oggetti la cui versione
     * corrente punta a questo). Una sola query aggregata sugli indici di
     * ezcontentobject_link; 0 se non ci sono collegamenti.
     *
     * @param int $objectId
     * @param int $version
     * @return int
     */
    private static function relatedModified($objectId, $version)
    {
        if ($objectId <= 0) {
            return 0;
        }
        $rows = eZDB::instance()->arrayQuery(
            "SELECT MAX(modified) AS modified FROM ("
            . " SELECT o.modified FROM ezcontentobject_link l"
            . " JOIN ezcontentobject o ON o.id = l.to_contentobject_id"
            . " WHERE l.from_contentobject_id = " . (int)$objectId
            . " AND l.from_contentobject_version = " . (int)$version
            . " AND o.status = 1"
            . " UNION ALL"
            . " SELECT o.modified FROM ezcontentobject_link l"
            . " JOIN ezcontentobject o ON o.id = l.from_contentobject_id AND o.current_version = l.from_contentobject_version"
            . " WHERE l.to_contentobject_id = " . (int)$objectId
            . " AND o.status = 1"
            . ") related"
        );

        return isset($rows[0]['modified']) ? (int)$rows[0]['modified'] : 0;
    }

    private static function isEnabled()
    {
        $ini = eZINI::instance('openpa.ini');

        return !$ini->hasVariable('HttpCacheValidators', 'Status')
            || $ini->variable('HttpCacheValidators', 'Status') !== 'disabled';
    }
}
