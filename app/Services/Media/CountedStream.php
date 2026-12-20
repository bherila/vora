<?php

namespace App\Services\Media;

/** Sends a stream to the client in chunks and says how many bytes went out. */
final class CountedStream
{
    /** @param resource $stream */
    public static function send($stream): int
    {
        $sent = 0;
        while (! feof($stream) && ! connection_aborted()) {
            $chunk = fread($stream, 65536);
            if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                break;
            }
            echo $chunk;
            $sent += strlen($chunk);
            if (! app()->runningUnitTests()) {
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }

        return $sent;
    }
}
