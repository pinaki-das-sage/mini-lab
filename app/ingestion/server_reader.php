<?php
/**
 * Purpose: Runs the Team 2 Python reader (tools/reader/reader.py) on a stored upload, and decides when a browser
 * reading is unclear and which of two readings is better.
 *
 * The web server runs in a sealed environment that cannot see the system Python, so the reader runs with the portable
 * Python inside the project folder (tools/python, created by tools/setup_reader.sh). One reading runs at a time
 * (each uses about 600 MB of memory), with a time limit.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

/** The portable Python or the reader is not installed (run tools/setup_reader.sh). */
final class ServerReaderUnavailableException extends RuntimeException {}
/** Another server reading is running and did not finish in time; the caller may retry shortly. */
final class ServerReaderBusyException extends RuntimeException {}
/** The reader ran but did not produce a usable result; the message is safe to show. */
final class ServerReaderFailedException extends RuntimeException {}

final class ServerReader
{
    private const MAX_OUTPUT_BYTES = 2_000_000;
    private const MAX_ERROR_BYTES = 65_536;

    public function __construct(
        private string $python,
        private string $script,
        private int $timeoutSeconds = 90,
        private int $lockWaitSeconds = 30,
        private ?string $lockFile = null,
    ) {
    }

    /**
     * Settings: INTELLIFLOW_READER_PYTHON, INTELLIFLOW_READER_SCRIPT, INTELLIFLOW_READER_TIMEOUT (seconds, default 90),
     * INTELLIFLOW_READER_LOCK (lock file, default storage/uploads/.server-reader.lock, else the system temp folder).
     */
    public static function fromEnvironment(string $projectRoot): self
    {
        $timeout = intelliFlowEnv('INTELLIFLOW_READER_TIMEOUT') ?: '90';
        return new self(
            intelliFlowEnv('INTELLIFLOW_READER_PYTHON') ?: $projectRoot . '/tools/python/bin/python3',
            intelliFlowEnv('INTELLIFLOW_READER_SCRIPT') ?: $projectRoot . '/tools/reader/reader.py',
            ctype_digit($timeout) && (int) $timeout >= 5 && (int) $timeout <= 600 ? (int) $timeout : 90,
            30,
            // The upload folder is known to be writable by the web server; the system temp folder may not be in its sandbox.
            intelliFlowEnv('INTELLIFLOW_READER_LOCK') ?: (is_writable($projectRoot . '/storage/uploads') ? $projectRoot . '/storage/uploads/.server-reader.lock' : null),
        );
    }

    public function isAvailable(): bool
    {
        return function_exists('proc_open') && is_file($this->python) && is_executable($this->python) && is_file($this->script);
    }

    /**
     * Reads one stored file. Only one reading runs at a time on this web host; others wait up to the lock wait time.
     *
     * Pages of a PDF are separated by a form feed (\f) in the text. $firstPage/$lastPage limit a PDF to a page range
     * (one bill of a multi-bill PDF).
     *
     * @return array{text: string, source: string, confidence: ?float, pages: int, read_ms: int, engine: string, warnings: list<string>}
     */
    public function read(string $file, bool $forceOcr = false, ?int $firstPage = null, ?int $lastPage = null): array
    {
        if (!$this->isAvailable()) {
            throw new ServerReaderUnavailableException('Server reading is not set up on this server (run tools/setup_reader.sh).');
        }
        $lockPath = $this->lockFile ?? sys_get_temp_dir() . '/intelliflow-server-reader.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the server reader lock file.');
        }
        try {
            $deadline = microtime(true) + $this->lockWaitSeconds;
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new ServerReaderBusyException('The server is busy reading another document. Please try again in a moment.');
                }
                usleep(250_000);
            }
            try {
                return $this->run($file, $forceOcr, $firstPage, $lastPage);
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    private function run(string $file, bool $forceOcr, ?int $firstPage, ?int $lastPage): array
    {
        $command = [$this->python, $this->script, $file];
        if ($forceOcr) {
            $command[] = '--force-ocr';
        }
        if ($firstPage !== null) {
            array_push($command, '--first-page', (string) $firstPage);
        }
        if ($lastPage !== null) {
            array_push($command, '--last-page', (string) $lastPage);
        }
        $environment = [
            'PATH' => '/usr/bin:/bin',
            'HOME' => sys_get_temp_dir(),
            'PYTHONNOUSERSITE' => '1',
            'PYTHONDONTWRITEBYTECODE' => '1',
            'OMP_NUM_THREADS' => '2', // be a good neighbour on the shared server
        ];
        $started = microtime(true);
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($this->script), $environment);
        if (!is_resource($process)) {
            throw new ServerReaderFailedException('The server reader could not be started.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $errors = '';
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while ($open !== []) {
            $remaining = $this->timeoutSeconds - (microtime(true) - $started);
            if ($remaining <= 0) {
                proc_terminate($process, 9);
                foreach ($open as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
                throw new ServerReaderFailedException("The server reading took longer than {$this->timeoutSeconds} seconds and was stopped.");
            }
            $read = array_values($open);
            $write = $except = null;
            if (@stream_select($read, $write, $except, (int) ceil($remaining)) === false) {
                break;
            }
            foreach ($read as $pipe) {
                $chunk = fread($pipe, 65536);
                $index = $pipe === ($open[1] ?? null) ? 1 : 2;
                if ($chunk === '' || $chunk === false) {
                    if (feof($pipe)) {
                        fclose($pipe);
                        unset($open[$index]);
                    }
                    continue;
                }
                if ($index === 1 && strlen($output) < self::MAX_OUTPUT_BYTES) {
                    $output .= $chunk;
                } elseif ($index === 2 && strlen($errors) < self::MAX_ERROR_BYTES) {
                    $errors .= $chunk;
                }
            }
        }
        $exitCode = proc_close($process);
        $elapsedMs = (int) round((microtime(true) - $started) * 1000);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $line) => $line !== ''));
        $result = $lines === [] ? null : json_decode(end($lines), true);
        if (!is_array($result)) {
            // stderr may hold engine warnings and tracebacks: log a short tail only, never document text.
            error_log("Server reader exit {$exitCode} without JSON output. stderr tail: " . substr(trim($errors), -1000));
            throw new ServerReaderFailedException('The server reader stopped unexpectedly.');
        }
        if (($result['ok'] ?? false) !== true) {
            $message = is_string($result['error'] ?? null) ? $result['error'] : 'unknown error';
            error_log("Server reader failed (exit {$exitCode}): {$message}");
            throw new ServerReaderFailedException('The server could not read this document: ' . mb_substr($message, 0, 200));
        }
        return self::validate($result, $elapsedMs);
    }

    private static function validate(array $result, int $elapsedMs): array
    {
        $text = $result['text'] ?? null;
        $source = $result['source'] ?? null;
        $confidence = $result['confidence'] ?? null;
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || !in_array($source, ['pdf_text', 'ocr'], true)
            || !($confidence === null || ((is_int($confidence) || is_float($confidence)) && $confidence >= 0 && $confidence <= 100))) {
            throw new ServerReaderFailedException('The server reader returned an invalid result.');
        }
        $warnings = array_values(array_filter($result['warnings'] ?? [], 'is_string'));
        return [
            'text' => $text,
            'source' => $source,
            'confidence' => $confidence === null ? null : round((float) $confidence, 2),
            'pages' => is_int($result['pages'] ?? null) ? $result['pages'] : 1,
            'read_ms' => $elapsedMs,
            'engine' => is_string($result['engine'] ?? null) ? mb_substr($result['engine'], 0, 60) : 'server reader',
            'warnings' => array_map(static fn (string $warning) => mb_substr($warning, 0, 200), $warnings),
        ];
    }
}

/** Decides when a reading is unclear, and which of two readings is better. */
final class ReadingQuality
{
    public const LOW_CONFIDENCE = 60.0;
    public const MIN_LETTERS = 20;
    /** Two or more of these missing makes a reading unclear (a total without subtotal and tax counts as one missing). */
    public const KEY_FIELDS = ['vendor.name', 'invoice_number', 'invoice_date', 'total'];
    /** Counted when comparing readings. */
    private const SCORED_FIELDS = ['vendor.name', 'invoice_number', 'invoice_date', 'currency', 'subtotal', 'tax', 'total'];

    /**
     * Reasons a reading needs another try on the server; an empty list means it is clear enough.
     *
     * @param ?array $extraction Normalized contract, or null when extraction failed.
     * @param ?float $confidence OCR confidence 0-100; null for a PDF text layer (exact text).
     * @return list<string>
     */
    public static function unclearReasons(?array $extraction, ?float $confidence, string $text, ?string $source): array
    {
        if ($extraction === null) {
            return ['The values could not be extracted from the text.'];
        }
        $reasons = [];
        if ($source === 'ocr' && $confidence !== null && $confidence < self::LOW_CONFIDENCE) {
            $reasons[] = 'OCR confidence is low (' . (int) round($confidence) . '%).';
        }
        if (preg_match_all('/\S/u', $text) < self::MIN_LETTERS) {
            $reasons[] = 'Very little text was found.';
        }
        $missing = array_values(array_filter(self::KEY_FIELDS, static fn (string $field) => self::value($extraction, $field) === null));
        // A total with neither subtotal nor tax cannot be checked; with one more key value missing the reading is unclear.
        if (self::value($extraction, 'total') !== null && self::value($extraction, 'subtotal') === null && self::value($extraction, 'tax') === null) {
            $missing[] = 'subtotal/tax';
        }
        if (count($missing) >= 2) {
            $reasons[] = 'Key values are missing: ' . implode(', ', array_map(static fn (string $field) => str_replace(['vendor.name', '_'], ['vendor', ' '], $field), $missing)) . '.';
        }
        foreach ($extraction['issues'] ?? [] as $issue) {
            if (($issue['field'] ?? '') === 'total' && ($issue['severity'] ?? '') === 'error' && str_contains($issue['message'] ?? '', 'subtotal plus tax')) {
                $reasons[] = 'The totals do not add up.';
                break;
            }
        }
        return $reasons;
    }

    /**
     * True when the server reading should be used instead of the browser's: more values found, then fewer errors,
     * then clearly higher confidence (a PDF text layer counts as 100%).
     */
    public static function serverIsBetter(?array $browser, ?float $browserConfidence, ?array $server, ?float $serverConfidence): bool
    {
        if ($server === null) {
            return false;
        }
        if ($browser === null) {
            return true;
        }
        $browserScore = self::score($browser);
        $serverScore = self::score($server);
        if ($serverScore !== $browserScore) {
            return $serverScore > $browserScore;
        }
        return ($serverConfidence ?? 100.0) > ($browserConfidence ?? 100.0) + 5.0;
    }

    /** @return array{0: int, 1: int} Values found, and minus the number of errors. */
    public static function score(array $extraction): array
    {
        $found = count(array_filter(self::SCORED_FIELDS, static fn (string $field) => self::value($extraction, $field) !== null));
        $found += ($extraction['lines'] ?? []) === [] ? 0 : 1;
        $errors = count(array_filter($extraction['issues'] ?? [], static fn ($issue) => ($issue['severity'] ?? '') === 'error'));
        return [$found, -$errors];
    }

    private static function value(array $extraction, string $field)
    {
        return $field === 'vendor.name' ? ($extraction['vendor']['name'] ?? null) : ($extraction[$field] ?? null);
    }
}
