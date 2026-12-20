<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Optional virus scan of uploads through a ClamAV daemon (clamd INSTREAM
 * protocol over TCP), configured in config/boqs.php "clamav". Disabled by
 * default; no package is needed, only a reachable clamd.
 */
final class VirusScanner
{
    private const CHUNK = 8192;

    /**
     * @throws ValidationException when the file is infected, or the scanner is
     *                             unreachable and clamav.fail_closed is on
     */
    public static function assertClean(string $path, string $attribute = 'file'): void
    {
        $config = config('boqs.clamav', []);
        if (empty($config['enabled'])) {
            return;
        }

        $result = self::scan($path, (string) $config['host'], (int) $config['port'], (int) ($config['timeout'] ?? 30));

        if ($result === null) {
            report(new \RuntimeException('ClamAV scanner could not be reached; upload '.(! empty($config['fail_closed']) ? 'refused' : 'allowed').'.'));
            if (! empty($config['fail_closed'])) {
                throw ValidationException::withMessages([$attribute => __('The file could not be checked for viruses. Try again in a few minutes.')]);
            }

            return;
        }

        if ($result !== 'OK') {
            throw ValidationException::withMessages([$attribute => __('The file was refused because the virus scan flagged it.')]);
        }
    }

    /** "OK", the threat name, or null when the scanner could not be used. */
    public static function scan(string $path, string $host, int $port, int $timeout = 30): ?string
    {
        try {
            $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $error, $timeout);
            if (! $socket) {
                return null;
            }
            stream_set_timeout($socket, $timeout);
            fwrite($socket, "zINSTREAM\0");

            $file = fopen($path, 'rb');
            while (! feof($file)) {
                $chunk = fread($file, self::CHUNK);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                fwrite($socket, pack('N', strlen($chunk)).$chunk);
            }
            fclose($file);
            fwrite($socket, pack('N', 0));

            $reply = trim((string) stream_get_contents($socket), "\0\r\n ");
            fclose($socket);

            if ($reply === '') {
                return null;
            }
            if (str_ends_with($reply, 'OK') && ! str_contains($reply, 'FOUND')) {
                return 'OK';
            }
            if (str_contains($reply, 'FOUND')) {
                return trim(str_replace(['stream:', 'FOUND'], '', $reply));
            }

            return null; // ERROR replies (e.g. size limit) are treated as "not scanned"
        } catch (Throwable) {
            return null;
        }
    }
}
