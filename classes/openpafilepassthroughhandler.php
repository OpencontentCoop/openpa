<?php

/**
 * Download dei file (content/download) con ETag, Last-Modified, risposte 304
 * e parti di file corrette. Sostituisce eZFilePassthroughHandler
 * (file.ini [BinaryFileSettings] Handler): stesse intestazioni del kernel per
 * tipo, nome e disposizione del file; la durata in cache non cambia.
 * Logica in OpenPAHttpDownload.
 */
class OpenPAFilePassthroughHandler extends eZFilePassthroughHandler
{
    function handleFileDownload($contentObject, $contentObjectAttribute, $type, $fileInfo)
    {
        $fileName = $fileInfo['filepath'];
        $file = eZClusterFileHandler::instance($fileName);

        if ($fileName == '' || !$file->exists()) {
            return eZBinaryFileHandler::RESULT_UNAVAILABLE;
        }

        $fileSize = (int)$file->size();
        $mtime = (int)$file->mtime();
        $etag = OpenPAHttpDownload::etag($fileName, $mtime, $fileSize);
        $protocol = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';

        // stop output buffering, and stop the session so that browsing can be continued while downloading
        eZSession::stop();
        ob_end_clean();

        if (OpenPAHttpDownload::isNotModified($_SERVER, $etag, $mtime)) {
            header($protocol . ' 304 Not Modified');
            self::sendValidators($etag, $mtime);
            eZExecution::cleanExit();
        }

        $range = OpenPAHttpDownload::range($_SERVER, $etag, $mtime, $fileSize);
        if ($range === false) {
            header($protocol . ' 416 Range Not Satisfiable');
            header("Content-Range: bytes */$fileSize");
            self::sendValidators($etag, $mtime);
            eZExecution::cleanExit();
        }

        list($offset, $length) = $range === null ? array(0, $fileSize) : $range;
        eZFile::downloadHeaders(
            $fileName,
            self::dispositionType($fileInfo['mime_type']) === 'attachment',
            false,
            $offset,
            $length,
            $fileSize
        );
        if ($range !== null) {
            // il kernel manda 206 solo se la parte non parte da 0
            header('Content-Length: ' . $length);
            header('Content-Range: bytes ' . $offset . '-' . ($offset + $length - 1) . '/' . $fileSize);
            header($protocol . ' 206 Partial Content');
        }
        self::sendValidators($etag, $mtime);

        try {
            $file->passthrough($offset, $range === null ? false : $length);
        } catch (eZClusterFileHandlerNotFoundException $e) {
            eZDebug::writeError($e->getMessage(), __METHOD__);
            header($protocol . ' 500 Internal Server Error');
        } catch (eZClusterFileHandlerGeneralException $e) {
            eZDebug::writeError($e->getMessage(), __METHOD__);
            header($protocol . ' 404 Not Found');
        }

        eZExecution::cleanExit();
    }

    private static function sendValidators($etag, $mtime)
    {
        header('ETag: ' . $etag);
        if ($mtime > 0) {
            header('Last-Modified: ' . OpenPAHttpDownload::httpDate($mtime));
        }
    }
}
