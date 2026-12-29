<?php

/**
 * Scadenza breve per home e pagine di sezione.
 *
 * Queste pagine contengono blocchi che cambiano col passare del tempo (eventi di
 * oggi, liste automatiche) senza che nessuno pubblichi: non possono restare in
 * cache quanto le altre pagine. Qui scadono da sole, senza purge periodici:
 * - cache HTTP (Varnish): s-maxage di Cache-Control ridotto a HttpTtl;
 * - view cache di eZ: cache_ttl = ViewCacheTtl, altrimenti alla scadenza Varnish
 *   riprenderebbe la stessa pagina vecchia.
 * Nel caso peggiore le due durate si sommano (Varnish copia una pagina che eZ
 * aveva già da ViewCacheTtl secondi), più il grace di Varnish.
 *
 * Il purge alla pubblicazione non cambia. Le pagine no-cache restano no-cache: si
 * riduce solo un s-maxage già presente e più lungo, e il cache_ttl impostato da un
 * template (per esempio 0) vince perché viene valutato dopo.
 *
 * Configurazione: openpa.ini [FrontpageCacheTtl].
 */
class OpenPAFrontpageCacheTtl
{
    /** @var int|null nodo della vista content/view in corso */
    private static $nodeId;

    /**
     * Listener content/view: gira anche quando la pagina arriva dalla view cache.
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
     * Listener content/pre_rendering: gira solo quando eZ genera la pagina. Il kernel
     * salva cache_ttl insieme alla pagina e lo controlla a ogni lettura.
     *
     * @param eZContentObjectTreeNode $node
     * @param eZTemplate $tpl
     */
    public static function onContentPreRendering($node, $tpl)
    {
        $ttl = self::setting('ViewCacheTtl');
        if ($ttl > 0 && self::isShortLived($node)) {
            $tpl->setVariable('cache_ttl', $ttl);
        }
    }

    /**
     * Listener response/output: riduce s-maxage e restituisce la pagina invariata.
     *
     * @param string $output
     * @return string
     */
    public static function onResponseOutput($output)
    {
        $ttl = self::setting('HttpTtl');
        if ($ttl <= 0 || !self::$nodeId || headers_sent()) {
            return $output;
        }
        $current = self::currentCacheControl(headers_list());
        $short = self::shortenSharedMaxAge($current, $ttl);
        if ($short !== $current && self::isShortLived(eZContentObjectTreeNode::fetch(self::$nodeId))) {
            header('Cache-Control: ' . $short);
        }

        return $output;
    }

    /**
     * @param string[] $headers come headers_list()
     * @return string valore di Cache-Control, vuoto se assente
     */
    public static function currentCacheControl(array $headers)
    {
        foreach ($headers as $header) {
            if (stripos($header, 'Cache-Control:') === 0) {
                return trim(substr($header, strlen('Cache-Control:')));
            }
        }

        return '';
    }

    /**
     * Riduce s-maxage a $ttl; non lo aggiunge se manca e non lo allunga mai.
     *
     * @param string $cacheControl
     * @param int $ttl
     * @return string
     */
    public static function shortenSharedMaxAge($cacheControl, $ttl)
    {
        return preg_replace_callback('/\bs-maxage=(\d+)/i', function ($match) use ($ttl) {
            return 's-maxage=' . min((int)$match[1], (int)$ttl);
        }, $cacheControl);
    }

    /**
     * Classi configurate e radice del sito, come faceva cronjobs/clear_frontpages_cache.php.
     *
     * @param mixed $node
     * @return bool
     */
    private static function isShortLived($node)
    {
        if (!$node instanceof eZContentObjectTreeNode) {
            return false;
        }

        return in_array(
            $node->attribute('class_identifier'),
            (array)eZINI::instance('openpa.ini')->variable('FrontpageCacheTtl', 'ClassIdentifiers'),
            true
        ) || (int)$node->attribute('node_id') === (int)eZINI::instance('content.ini')->variable('NodeSettings', 'RootNode');
    }

    /**
     * @param string $name
     * @return int
     */
    private static function setting($name)
    {
        return (int)eZINI::instance('openpa.ini')->variable('FrontpageCacheTtl', $name);
    }
}
