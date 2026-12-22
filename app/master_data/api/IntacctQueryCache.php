<?php
declare(strict_types=1);

final class IntacctQueryCache
{
    private const TTL_SECONDS = 300;

    public static function remember(string $key, bool $refresh, callable $load, callable $canStore): array
    {
        $file = self::openLocked($key);
        if ($file === null) {
            return $load();
        }
        try {
            if ($refresh) {
                @ftruncate($file, 0);
            } else {
                $contents = stream_get_contents($file);
                $entry = is_string($contents) ? json_decode($contents) : null;
                if (is_int($entry->expires ?? null) && $entry->expires > time() && is_object($entry->records ?? null)) {
                    return get_object_vars($entry->records);
                }
            }
            $records = $load();
            if ($canStore($records)) {
                $entry = json_encode(['expires' => time() + self::TTL_SECONDS, 'records' => (object) $records]);
                if (is_string($entry) && rewind($file) && @ftruncate($file, 0)) {
                    if (@fwrite($file, $entry) !== strlen($entry) || !@fflush($file)) {
                        @ftruncate($file, 0);
                    }
                }
            } else {
                @ftruncate($file, 0);
            }
            return $records;
        } finally {
            fclose($file);
        }
    }

    public static function invalidate(string $key): void
    {
        $file = self::openLocked($key);
        if ($file === null) { return; }
        try {
            if (!@ftruncate($file, 0) || !@fflush($file)) {
                error_log('Unable to invalidate the Sage Intacct query cache.');
            }
        } finally {
            fclose($file);
        }
    }

    /** @return resource|null */
    private static function openLocked(string $key)
    {
        $directory = dirname(__DIR__, 3) . '/storage/cache/master-data';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return null;
        }
        $file = @fopen($directory . '/' . $key . '.json', 'c+b');
        if ($file === false) { return null; }
        if (!flock($file, LOCK_EX)) {
            fclose($file);
            return null;
        }
        return $file;
    }
}
