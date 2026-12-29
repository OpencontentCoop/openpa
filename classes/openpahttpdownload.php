<?php

/**
 * Logica pura dei download dei file (content/download): impronta, data,
 * richieste condizionali e richieste di una parte del file.
 *
 * Il kernel eZ svuota Last-Modified e non manda ETag sui download
 * (eZFile::downloadHeaders): un crawler o un browser non può chiedere
 * "è cambiato?" e riscarica sempre il file intero. Qui:
 * - ETag = impronta di percorso, data e dimensione del file nel cluster:
 *   cambia appena il file viene sostituito, senza leggerne il contenuto;
 * - Last-Modified = data del file nel cluster (metadati già letti per
 *   controllare che il file esista, nessuna chiamata in più);
 * - If-None-Match / If-Modified-Since -> 304, If-Range rispettato,
 *   Range con la lunghezza giusta (RFC 7232, RFC 7233).
 *
 * Non richiede il kernel eZ: si prova con tests/test_httpdownload.php.
 */
class OpenPAHttpDownload
{
    /**
     * @param string $path percorso del file nel cluster
     * @param int $mtime
     * @param int $size
     * @return string ETag forte, tra virgolette
     */
    public static function etag($path, $mtime, $size)
    {
        return '"' . md5($path . '|' . (int)$mtime . '|' . (int)$size) . '"';
    }

    /**
     * @param int $timestamp
     * @return string data HTTP (RFC 7231)
     */
    public static function httpDate($timestamp)
    {
        return gmdate('D, d M Y H:i:s', (int)$timestamp) . ' GMT';
    }

    /**
     * Il client ha già questa versione del file? If-None-Match prevale su
     * If-Modified-Since (RFC 7232, 6).
     *
     * @param array $server $_SERVER
     * @param string $etag
     * @param int $mtime 0 se la data non è nota
     * @return bool
     */
    public static function isNotModified(array $server, $etag, $mtime)
    {
        if (isset($server['HTTP_IF_NONE_MATCH'])) {
            return self::etagMatches($server['HTTP_IF_NONE_MATCH'], $etag);
        }
        if ($mtime > 0 && isset($server['HTTP_IF_MODIFIED_SINCE'])) {
            $since = strtotime($server['HTTP_IF_MODIFIED_SINCE']);

            return $since !== false && $since >= $mtime;
        }

        return false;
    }

    /**
     * Confronto debole, come chiede If-None-Match (RFC 7232, 3.2).
     *
     * @param string $header valore di If-None-Match
     * @param string $etag
     * @return bool
     */
    public static function etagMatches($header, $etag)
    {
        $header = trim($header);
        if ($header === '*') {
            return true;
        }
        $wanted = preg_replace('#^W/#', '', $etag);
        foreach (explode(',', $header) as $candidate) {
            if (preg_replace('#^W/#', '', trim($candidate)) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parte del file da inviare.
     *
     * @param array $server $_SERVER
     * @param string $etag
     * @param int $mtime
     * @param int $size
     * @return array|null|false array(offset, lunghezza); null = file intero
     *                          (nessun Range, Range non valido o di più parti,
     *                          If-Range non corrispondente); false = 416
     */
    public static function range(array $server, $etag, $mtime, $size)
    {
        if (!isset($server['HTTP_RANGE'])) {
            return null;
        }
        if (isset($server['HTTP_IF_RANGE']) && !self::ifRangeMatches($server['HTTP_IF_RANGE'], $etag, $mtime)) {
            return null;
        }
        // una sola parte; sintassi sconosciuta o più parti: si ignora (RFC 7233, 3.1)
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($server['HTTP_RANGE']), $matches)
            || ($matches[1] === '' && $matches[2] === '')) {
            return null;
        }
        $size = (int)$size;
        if ($matches[1] === '') {
            // ultimi N byte
            $suffix = (int)$matches[2];
            if ($suffix === 0 || $size === 0) {
                return false;
            }
            $start = max(0, $size - $suffix);
            $end = $size - 1;
        } else {
            $start = (int)$matches[1];
            if ($start >= $size) {
                return false;
            }
            $end = $matches[2] === '' ? $size - 1 : min((int)$matches[2], $size - 1);
            if ($end < $start) {
                return null;
            }
        }

        return array($start, $end - $start + 1);
    }

    /**
     * If-Range: confronto forte con l'ETag, oppure data uguale a Last-Modified
     * (RFC 7233, 3.2).
     *
     * @param string $value
     * @param string $etag
     * @param int $mtime
     * @return bool
     */
    public static function ifRangeMatches($value, $etag, $mtime)
    {
        $value = trim($value);
        if (strpos($value, 'W/') === 0) {
            return false;
        }
        if (strpos($value, '"') === 0) {
            return $value === $etag;
        }
        $date = strtotime($value);

        return $date !== false && $mtime > 0 && $date === (int)$mtime;
    }

    /**
     * Intestazione Range da chiedere a S3. $length è una lunghezza, non la
     * posizione finale (come in eZDFSFileHandler::passthrough).
     *
     * @param int|false $startOffset
     * @param int|false $length
     * @return string|null null = tutto il file
     */
    public static function s3Range($startOffset, $length)
    {
        $start = (int)$startOffset;
        if ($length === false || $length === null) {
            return $start > 0 ? "bytes={$start}-" : null;
        }
        $length = (int)$length;
        if ($length <= 0) {
            return null;
        }

        return 'bytes=' . $start . '-' . ($start + $length - 1);
    }
}
