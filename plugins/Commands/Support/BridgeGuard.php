<?php
/**
 * CLI-Anything for SLiMS 9 Bulian — HTTP transport guard
 *
 * Three jobs that belong to the *transport*, not to any one endpoint, so they
 * are testable without a database and cannot be forgotten by a new route:
 *
 *   - refuse an oversized body before it is read into memory;
 *   - count requests per caller so a leaked token cannot be used as a free
 *     database oracle;
 *   - keep internal error text (table names, SQL fragments, patron values)
 *     inside the server.
 *
 * The chatbot webhook already had the first and the third; the bridge did
 * not, and it is the surface with the widest reach.
 *
 * @license GPLv3
 */

namespace Commands\Support;

class BridgeGuard
{
    /** Bytes of request body accepted; larger is refused, not truncated. */
    const MAX_BODY = 1048576;

    /** Requests allowed per window, per caller. */
    const RATE_LIMIT = 60;

    /** Length of the rate window, in seconds. */
    const RATE_WINDOW = 60;

    /**
     * File that holds the counters.
     *
     * @var string
     */
    private $statePath;

    /**
     * Seconds since the epoch; injectable so the suite can move time.
     *
     * @var int
     */
    private $now;

    /**
     * @param string $statePath where the per-caller buckets live
     * @param int    $now       defaults to time()
     */
    public function __construct(string $statePath = '', ?int $now = null)
    {
        $this->statePath = $statePath;
        $this->now = is_null($now) ? time() : $now;
    }

    /**
     * Default location for the counters: next to the chatbot log when the
     * plugin is present, otherwise the system temp directory.
     *
     * @return string
     */
    public static function defaultPath(): string
    {
        $base = function_exists('SB') ? rtrim((string)constant('SB'), '/\\') : dirname(__DIR__, 3);

        return $base . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . 'chatbot' . DIRECTORY_SEPARATOR . 'cli-anything-rate.json';
    }

    /**
     * How large a body this request may carry.
     *
     * Content-Length is trustworthy enough here: PHP has already buffered the
     * body by the time a route runs, so the header is a cheap first check and
     * readBody() enforces the real limit after the fact.
     *
     * @param array $server usually $_SERVER
     * @return bool
     */
    public function bodyAllowed(array $server = []): bool
    {
        $declared = $server['CONTENT_LENGTH'] ?? null;

        if (is_null($declared) || $declared === '') {
            return true;
        }

        return (int)$declared <= self::MAX_BODY;
    }

    /**
     * Read the raw body, refusing anything above the limit instead of
     * silently parsing half a document.
     *
     * @param callable|null $reader defaults to php://input
     * @return array{ok:bool,raw:string,too_large:bool}
     */
    public function readBody(?callable $reader = null): array
    {
        $raw = is_null($reader) ? (string)file_get_contents('php://input') : (string)call_user_func($reader);

        if (strlen($raw) > self::MAX_BODY) {
            // Read then discarded: nothing downstream sees a truncated body
            // that might still parse into a valid-looking half request.
            return ['ok' => false, 'raw' => '', 'too_large' => true];
        }

        return ['ok' => true, 'raw' => $raw, 'too_large' => false];
    }

    /**
     * Spend one request from this caller's bucket.
     *
     * A caller is identified by the *token fingerprint*, not the IP: an agent
     * behind a gateway shares an IP with everything else on that host, and
     * the token is the thing worth limiting. The fingerprint is a hash, so no
     * secret is written to disk.
     *
     * @param string      $fingerprint sha1 of the presented token
     * @param string|null $ip          optional extra discriminator
     * @return array{allowed:bool,remaining:int,retry_after:int}
     */
    public function allow(string $fingerprint, ?string $ip = null): array
    {
        $key = substr(sha1($fingerprint . '|' . (string)$ip), 0, 20);

        if ($this->statePath === '') {
            // No storage: fail open for reads rather than turning a missing
            // directory into an outage, but say so through `remaining`.
            return ['allowed' => true, 'remaining' => self::RATE_LIMIT, 'retry_after' => 0];
        }

        $state = $this->read($this->statePath);
        $entry = $state['buckets'][$key] ?? ['start' => $this->now, 'count' => 0];

        if (($this->now - (int)($entry['start'] ?? 0)) >= self::RATE_WINDOW) {
            $entry = ['start' => $this->now, 'count' => 0];
        }

        $allowed = (int)($entry['count'] ?? 0) < self::RATE_LIMIT;

        if ($allowed) {
            $entry['count'] = (int)$entry['count'] + 1;
        }

        $state['buckets'][$key] = $entry;
        $this->write($this->statePath, $state);

        $retry = $allowed ? 0 : max(1, self::RATE_WINDOW - ($this->now - (int)$entry['start']));

        return [
            'allowed' => $allowed,
            'remaining' => max(0, self::RATE_LIMIT - (int)$entry['count']),
            'retry_after' => $retry,
        ];
    }

    /**
     * Which message may leave the server for this failure?
     *
     * `debug` is an explicit operator decision, not a default: the envelope
     * always keeps the code so a caller can react, and the detail goes to the
     * server log.
     *
     * @param \Throwable $error
     * @param bool       $debug
     * @return array
     */
    public static function envelope(\Throwable $error, bool $debug = false): array
    {
        $code = $error instanceof CliAnythingException ? $error->errorCode() : 'UNEXPECTED_ERROR';

        if ($error instanceof CliAnythingException) {
            return $error->toArray($debug);
        }

        return [
            'ok' => false,
            'schema' => CliAnything::SCHEMA_VERSION,
            'error' => [
                'code' => $code,
                'message' => $debug
                    ? $error->getMessage()
                    : CliAnythingException::generic($code),
                'context' => [],
            ],
        ];
    }

    /**
     * Drop buckets whose window is over, so the file cannot grow forever.
     *
     * @param array $state
     * @param int   $now
     * @return array
     */
    public static function prune(array $state, int $now): array
    {
        foreach ((array)($state['buckets'] ?? []) as $key => $bucket) {
            $start = (int)($bucket['start'] ?? 0);

            if ($start <= 0 || ($now - $start) >= self::RATE_WINDOW * 2) {
                unset($state['buckets'][$key]);
            }
        }

        return $state;
    }

    /**
     * @param string $path
     * @return array
     */
    private function read(string $path): array
    {
        if (!is_file($path)) {
            return ['buckets' => []];
        }

        $raw = @file_get_contents($path);
        $state = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($state)) {
            return ['buckets' => []];
        }

        $state['buckets'] = (array)($state['buckets'] ?? []);

        return self::prune($state, $this->now);
    }

    /**
     * @param string $path
     * @param array  $state
     * @return void
     */
    private function write(string $path, array $state): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return;
        }

        $handle = @fopen($path, 'c+b');

        if (!is_resource($handle)) {
            return;
        }

        if (@flock($handle, LOCK_EX)) {
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string)json_encode($state, JSON_UNESCAPED_SLASHES));
            fflush($handle);
            flock($handle, LOCK_UN);
        }

        fclose($handle);
    }
}
