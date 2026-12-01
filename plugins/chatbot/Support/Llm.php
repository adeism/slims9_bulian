<?php
/**
 * Connection to a local model or an OpenAI-compatible API
 *
 * One shape covers Ollama (`/v1`), LM Studio, llama.cpp server, vLLM,
 * LocalAI, OpenRouter and OpenAI itself: `POST {base}/chat/completions` and
 * `GET {base}/models`.
 *
 * This class only speaks HTTP. It does not decide *when* the model is used;
 * the engine stays deterministic and the model is opt-in. Being wrong here
 * must never break a reply, so every failure is a return value, not an
 * exception.
 *
 * Settings live in `config/chatbot.php` and, when an administrator saves the
 * page, in `files/chatbot/llm.php` (0600, PHP guard, outside git):
 *
 *   base_url, model, api_key, timeout, max_tokens, temperature,
 *   verify_tls, allow_remote, max_calls_per_minute
 *
 * @license GPLv3
 */

namespace Chatbot;

final class Llm
{
    /** File written by the staff page, inside files/chatbot. */
    const NAME = 'llm.php';

    /** Same staff audit trail as the FAQ overlay. */
    const AUDIT = 'audit.ndjson.php';

    /** A reply larger than this is refused before it is parsed. */
    const MAX_RESPONSE = 262144;

    /** Longest single message sent to the model. */
    const MAX_MESSAGE = 4000;

    /** Longest answer accepted from the model, in characters. */
    const MAX_ANSWER = 600;

    /** @var callable|null test seam: replaces the network */
    private static $transport = null;

    /** @var array<int,string> values the last sanitise() had to change */
    private static $problems = [];

    /** @var array<int,string>|null cached `llm.allow_hosts` */
    private static $allowHosts = null;

    /** @var callable|null test seam: replaces DNS */
    private static $resolver = null;

    /** @var array resolved configuration */
    private $config;

    /** @var string settings file */
    private $path;

    /** @var array */
    private $settings;

    /**
     * @param array       $config
     * @param string|null $path settings file override (tests)
     */
    public function __construct(array $config = [], ?string $path = null)
    {
        $this->config = $config === [] ? Config::all() : array_merge(Config::defaults(), $config);
        $this->path = is_null($path) ? self::file($this->config) : $path;
        $this->settings = self::sanitise(self::merge($this->config, $this->path));
    }

    // -----------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------

    /**
     * Shipped defaults.
     *
     * @return array
     */
    public static function defaults(): array
    {
        $defaults = Config::defaults();
        $llm = isset($defaults['llm']) && is_array($defaults['llm']) ? $defaults['llm'] : [];

        return array_merge([
            'enabled' => false,
            'provider' => 'openai',
            'base_url' => 'http://127.0.0.1:11434/v1',
            'model' => '',
            'api_key' => '',
            'timeout' => 15,
            'max_tokens' => 256,
            'temperature' => 0.2,
            'verify_tls' => true,
            'allow_remote' => false,
            'max_calls_per_minute' => 6,
            'max_calls_per_hour' => 60,
            'use_for_answers' => true,
            'label_replies' => true,
            'allow_hosts' => [],
            'circuit_failures' => 3,
            'circuit_cooldown' => 300,
        ], $llm);
    }

    /**
     * Default location of the settings file.
     *
     * @return string
     */
    public static function defaultPath(): string
    {
        return LogStore::defaultDir() . DIRECTORY_SEPARATOR . self::NAME;
    }

    /**
     * @param array $config
     * @return string
     */
    public static function file(array $config = []): string
    {
        $file = trim((string)($config['llm']['file'] ?? ''));

        return $file !== '' ? $file : self::defaultPath();
    }

    /**
     * config.php <- files/chatbot/llm.php
     *
     * @param array  $config
     * @param string $path
     * @return array
     */
    public static function merge(array $config, string $path): array
    {
        $values = self::defaults();
        $block = isset($config['llm']) && is_array($config['llm']) ? $config['llm'] : [];
        $values = array_merge($values, $block);

        if ($path !== '' && is_file($path)) {
            try {
                $saved = include $path;
            } catch (\Throwable $error) {
                $saved = null;
            }

            if (is_array($saved)) {
                $values = array_merge($values, $saved);
            }
        }

        return $values;
    }

    /**
     * Repair settings: a URL that is not http(s), a timeout of zero or a
     * temperature of 40 would each turn into a confusing failure later.
     *
     * @param array $values
     * @return array
     */
    public static function sanitise(array $values): array
    {
        self::$problems = [];

        $values['enabled'] = self::flag($values['enabled'] ?? false, 'enabled');
        $values['verify_tls'] = self::flag($values['verify_tls'] ?? true, 'verify_tls');
        $values['allow_remote'] = self::flag($values['allow_remote'] ?? false, 'allow_remote');

        $provider = strtolower(trim((string)($values['provider'] ?? 'openai')));
        $values['provider'] = $provider === '' ? 'openai' : Str::slice($provider, 0, 32);

        $values['base_url'] = self::url((string)($values['base_url'] ?? ''));
        $values['model'] = trim(Str::slice((string)($values['model'] ?? ''), 0, 120));
        $values['api_key'] = trim(Str::slice((string)($values['api_key'] ?? ''), 0, 400));
        $values['timeout'] = self::number($values['timeout'] ?? 15, 3, 120, 15, 'timeout', true);
        $values['max_tokens'] = self::number($values['max_tokens'] ?? 256, 16, 4096, 256, 'max_tokens', true);
        $values['temperature'] = self::number($values['temperature'] ?? 0.2, 0.0, 2.0, 0.2, 'temperature', false);
        $values['max_calls_per_minute'] = self::number($values['max_calls_per_minute'] ?? 6, 1, 60, 6, 'max_calls_per_minute', true);
        $values['max_calls_per_hour'] = self::number($values['max_calls_per_hour'] ?? 60, 1, 3000, 60, 'max_calls_per_hour', true);
        $values['use_for_answers'] = self::flag($values['use_for_answers'] ?? true, 'use_for_answers');
        $values['label_replies'] = self::flag($values['label_replies'] ?? true, 'label_replies');
        $values['allow_hosts'] = self::allowList($values['allow_hosts'] ?? []);
        $values['circuit_failures'] = self::number($values['circuit_failures'] ?? 3, 1, 20, 3, 'circuit_failures', true);
        $values['circuit_cooldown'] = self::number($values['circuit_cooldown'] ?? 300, 30, 3600, 300, 'circuit_cooldown', true);

        self::$problems = array_values(array_unique(self::$problems));

        return $values;
    }

    /**
     * @return array<int,string>
     */
    public static function problems(): array
    {
        return self::$problems;
    }

    /**
     * @return array
     */
    public function settings(): array
    {
        return $this->settings;
    }

    /**
     * @return string
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return bool
     */
    public function enabled(): bool
    {
        return !empty($this->settings['enabled']);
    }

    /**
     * Enough to attempt a call?
     *
     * @return bool
     */
    public function configured(): bool
    {
        return $this->enabled()
            && trim((string)$this->settings['base_url']) !== ''
            && trim((string)$this->settings['model']) !== '';
    }

    /**
     * Is the configured host allowed to receive a request?
     *
     * `hostAllowed()` alone matches the text of the URL. A name that resolves
     * to a private address, a trailing dot, or an IPv4-mapped IPv6 literal
     * would slip past it, so the resolved addresses are checked too.
     *
     * @return bool
     */
    public function reachable(): bool
    {
        $host = (string)parse_url((string)$this->settings['base_url'], PHP_URL_HOST);
        $allowRemote = !empty($this->settings['allow_remote']);
        $trusted = array_values((array)$this->settings['allow_hosts']);

        return self::hostAllowed($host, $allowRemote, $trusted)
            && self::addressesAllowed($host, $allowRemote, $trusted);
    }

    /**
     * Do every address `$host` resolves to pass the same policy?
     *
     * Only names can resolve; a literal needs nothing more. Resolution that
     * fails or returns nothing is refused (fail closed): an operator who
     * wants an internal name lists it in `allow_hosts`.
     *
     * @param string             $host
     * @param bool               $allowRemote
     * @param array<int,string>|null $trusted the settings in hand; null = read config
     * @return bool
     */
    public static function addressesAllowed(string $host, bool $allowRemote, ?array $trusted = null): bool
    {
        $host = self::normaliseHost($host);

        if ($host === '' || self::isLiteral($host)) {
            return true;
        }

        if (self::trusted($host, $trusted) && !self::metadataName($host)) {
            return true;
        }

        $addresses = self::resolve($host);

        if ($addresses === []) {
            return false;
        }

        foreach ($addresses as $address) {
            if (!self::hostAllowed($address, $allowRemote, $trusted) || !self::publicAddress($address, $allowRemote)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A resolved address must not be link-local, or sit in a range that only
     * exists inside a network (metadata, CGNAT). The allow-list is checked
     * before this, so an internal model server stays reachable by name.
     *
     * @param string $address
     * @param bool   $allowRemote
     * @return bool
     */
    private static function publicAddress(string $address, bool $allowRemote): bool
    {
        if (strpos($address, '169.254.') === 0) {
            return false;
        }

        if (preg_match('/^(10\.|127\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $address)) {
            return true;
        }

        if (preg_match('/^100\.(6[4-9]|[7-9]\d|1[0-1]\d|12[0-7])\./', $address)) {
            // 100.64/10, carrier grade NAT: never where a model server lives.
            return false;
        }

        if (strpos($address, ':') !== false) {
            if ($address === '::1' || preg_match('/^f[cd][0-9a-f]{2}:/', $address)) {
                return true;
            }

            if (preg_match('/^(fe[89ab][0-9a-f]:|ff[0-9a-f]{2}:)/', $address)) {
                return false;
            }
        }

        return $allowRemote;
    }

    /**
     * Lowercase the host and drop the characters that make a literal mean
     * something else (`[::1]` and `::1`, `example.com.` and `example.com`).
     *
     * @param string $host
     * @return string
     */
    public static function normaliseHost(string $host): string
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]"));

        while (substr($host, -1) === '.') {
            $host = substr($host, 0, -1);
        }

        return $host;
    }

    /**
     * Hosts the operator explicitly trusts, from `llm.allow_hosts`.
     *
     * A model server reached by name (`host.docker.internal`, `ollama.lan`)
     * is a normal setup, and "contains no dot" is not a policy. A literal
     * entry wins over everything, including the private-range rule.
     *
     * @param string $host
     * @return bool
     */
    public static function listed(string $host): bool
    {
        $host = self::normaliseHost($host);

        if ($host === '') {
            return false;
        }

        $list = self::$allowHosts;

        if ($list === null) {
            // The staff page writes `allow_hosts` to `files/chatbot/llm.php`.
            // Reading only the config block would make the field a no-op.
            $list = (new self(Config::all()))->settings['allow_hosts'];
            self::$allowHosts = is_array($list) ? $list : [];
            $list = self::$allowHosts;
        }

        return in_array($host, $list, true);
    }

    /**
     * @param mixed $value comma separated string or list
     * @return array<int,string>
     */
    public static function allowList($value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $hosts = [];

        foreach ($value as $entry) {
            $host = self::normaliseHost((string)$entry);

            // An allow-list entry skips DNS, so it must never name a cloud
            // metadata endpoint, and it must look like a host and not a URL.
            if ($host === '' || strpos($host, '/') !== false || substr($host, 0, 1) === '-') {
                continue;
            }

            if (self::metadataName($host)) {
                continue;
            }

            if (preg_match('/^[a-z0-9.:_-]+$/', $host)) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * Is `$host` on the list the caller is holding?
     *
     * A caller with settings in hand passes them, so a saved page value and
     * a config-only value can never disagree. A caller without them (a static
     * check, a command) falls back to the installed configuration.
     *
     * @param string                 $host
     * @param array<int,string>|null $trusted
     * @return bool
     */
    private static function trusted(string $host, ?array $trusted): bool
    {
        if (is_null($trusted)) {
            return self::listed($host);
        }

        return in_array(self::normaliseHost($host), $trusted, true);
    }

    /**
     * Forget the cached allow-list (staff page saves, tests).
     *
     * @param array<int,string>|null $hosts
     * @return void
     */
    public static function useAllowHosts(?array $hosts = null): void
    {
        self::$allowHosts = $hosts;
    }

    /**
     * Replace DNS (tests) or restore it.
     *
     * @param callable|null $resolver function(string $host): array
     * @return void
     */
    public static function setResolver(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * Names that every cloud answers with instance credentials. They are
     * refused before the allow-list so an operator cannot open them by typo.
     *
     * @param string $host
     * @return bool
     */
    public static function metadataName(string $host): bool
    {
        $host = self::normaliseHost($host);

        if ($host === '' || strpos($host, '169.254.') === 0) {
            return $host !== '';
        }

        return in_array($host, ['metadata', 'metadata.google.internal', 'metadata.goog', 'instance-data'], true);
    }

    /**
     * @param string $host
     * @return bool
     */
    private static function isLiteral(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        // An IPv6 literal that IPv4-mapping rewrote may still look numeric.
        return (bool)preg_match('/^[0-9a-f:]+$/', $host) && strpos($host, ':') !== false;
    }

    /**
     * Resolve a name to its addresses, IPv4 and IPv6, with a bounded wait.
     *
     * @param string $host
     * @return array<int,string>
     */
    private static function resolve(string $host): array
    {
        if (!is_null(self::$resolver)) {
            $fake = call_user_func(self::$resolver, $host);

            return is_array($fake) ? array_values(array_map('strval', $fake)) : [];
        }

        $addresses = [];

        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $addresses = $v4;
        }

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ipv6'])) {
                        $addresses[] = (string)$record['ipv6'];
                    }
                }
            }
        }

        $clean = [];

        foreach ($addresses as $address) {
            $address = (string)$address;

            if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $clean[] = strtolower($address);
            }
        }

        // A host with no A/AAAA record is either a typo or a name only the
        // host itself knows; both are refused by the caller.
        return array_values(array_unique($clean));
    }

    /**
     * A summary that is safe to render: never the key itself.
     *
     * @return array
     */
    public function status(): array
    {
        $host = (string)parse_url((string)$this->settings['base_url'], PHP_URL_HOST);

        return [
            'enabled' => $this->enabled(),
            'configured' => $this->configured(),
            'provider' => (string)$this->settings['provider'],
            'base_url' => (string)$this->settings['base_url'],
            'host' => $host,
            'allowed' => $this->reachable(),
            'allow_remote' => !empty($this->settings['allow_remote']),
            'model' => (string)$this->settings['model'],
            'has_key' => (string)$this->settings['api_key'] !== '',
            'key' => self::mask((string)$this->settings['api_key']),
            'timeout' => (int)$this->settings['timeout'],
            'max_tokens' => (int)$this->settings['max_tokens'],
            'temperature' => (float)$this->settings['temperature'],
            'verify_tls' => !empty($this->settings['verify_tls']),
            'max_calls_per_minute' => (int)$this->settings['max_calls_per_minute'],
            'max_calls_per_hour' => (int)$this->settings['max_calls_per_hour'],
            'use_for_answers' => !empty($this->settings['use_for_answers']),
            'label_replies' => !empty($this->settings['label_replies']),
            'allow_hosts' => (array)$this->settings['allow_hosts'],
            'circuit_failures' => (int)$this->settings['circuit_failures'],
            'circuit_cooldown' => (int)$this->settings['circuit_cooldown'],
            'problems' => self::problems(),
        ];
    }

    /**
     * `sk-abcd…` becomes `••••wxyz`.
     *
     * @param string $key
     * @return string
     */
    public static function mask(string $key): string
    {
        $key = trim($key);

        if ($key === '') {
            return '';
        }

        if (Str::length($key) <= 4) {
            return '••••';
        }

        return '••••' . Str::slice($key, -4);
    }

    // -----------------------------------------------------------------
    // Address policy
    // -----------------------------------------------------------------

    /**
     * @param string $url
     * @return string normalised URL, or '' when it is not usable
     */
    private static function url(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return '';
        }

        if (preg_match('/[\s<>"\']/', $url)) {
            self::$problems[] = 'base_url';

            return '';
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            self::$problems[] = 'base_url';

            return '';
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            self::$problems[] = 'base_url';

            return '';
        }

        $path = rtrim((string)($parts['path'] ?? ''), '/');
        $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';

        return $scheme . '://' . $host . $port . $path;
    }

    /**
     * Local addresses are fine by default; the rest needs an explicit yes.
     * Cloud metadata endpoints are never allowed.
     *
     * @param string $host
     * @param bool   $allowRemote
     * @return bool
     */
    public static function hostAllowed(string $host, bool $allowRemote, ?array $trusted = null): bool
    {
        $host = self::normaliseHost($host);

        if ($host === '') {
            return false;
        }

        // An operator who names a host accepts the consequences, including a
        // model server on a private address. Metadata is the one exception.
        if (self::trusted($host, $trusted) && !self::metadataName($host)) {
            return true;
        }

        // `::ffff:169.254.169.254` and `::ffff:10.0.0.1` are the IPv4
        // addresses wearing an IPv6 coat; cloud metadata lives at the first.
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $host, $match)) {
            $host = $match[1];
        }

        $mapped = self::mappedV4($host);

        if ($mapped !== '') {
            $host = $mapped;
        }

        if (in_array($host, ['metadata.google.internal', 'metadata', 'instance-data', 'metadata.goog'], true)
            || $host === '169.254.169.254' || $host === '0.0.0.0' || $host === '::') {
            return false;
        }

        if (preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $host)) {
            if (strpos($host, '169.254.') === 0) {
                return false;
            }

            if (preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host)) {
                return true;
            }

            return $allowRemote;
        }

        if (preg_match('/^[0-9a-f:.]+$/', $host) && strpos($host, ':') !== false) {
            // Any other IPv6 literal: loopback and ULA are local, link-local
            // is never allowed, the rest follows the operator's choice.
            if ($host === '::1' || preg_match('/^f[cd][0-9a-f]{2}:/', $host)) {
                return true;
            }

            if (preg_match('/^fe[89ab][0-9a-f]:/', $host)) {
                return false;
            }

            return $allowRemote;
        }

        if ($host === 'localhost' || substr($host, -6) === '.local' || strpos($host, '.') === false) {
            return true;
        }

        return $allowRemote;
    }

    /**
     * `::ffff:a9fe:a9fe` (the hexadecimal spelling) back to `169.254.169.254`.
     *
     * @param string $host
     * @return string '' when the host is not an IPv4-mapped IPv6 address
     */
    private static function mappedV4(string $host): string
    {
        if (strpos($host, ':') === false || strpos($host, '::ffff:') !== 0) {
            return '';
        }

        $packed = @inet_pton($host);

        if (!is_string($packed) || strlen($packed) !== 16) {
            return '';
        }

        $bytes = substr($packed, 12);

        return (string)inet_ntop($bytes);
    }

    // -----------------------------------------------------------------
    // Calls
    // -----------------------------------------------------------------

    /**
     * @param string $suffix
     * @return string
     */
    public function endpoint(string $suffix): string
    {
        return rtrim((string)$this->settings['base_url'], '/') . '/' . ltrim($suffix, '/');
    }

    /**
     * `GET /models`: does the server answer, how fast, and with which models?
     *
     * @return array{ok:bool,error?:string,message?:string,ms:int,models:array<int,string>,status?:int}
     */
    public function test(): array
    {
        if (!$this->enabled()) {
            return ['ok' => false, 'error' => 'DISABLED', 'ms' => 0, 'models' => []];
        }

        if (trim((string)$this->settings['base_url']) === '') {
            return ['ok' => false, 'error' => 'INVALID_URL', 'ms' => 0, 'models' => []];
        }

        if (!$this->reachable()) {
            return ['ok' => false, 'error' => 'REMOTE_BLOCKED', 'ms' => 0, 'models' => []];
        }

        $started = microtime(true);
        $response = $this->request('GET', $this->endpoint('models'), $this->headers(), null, min(20, (int)$this->settings['timeout']));
        $ms = (int)round((microtime(true) - $started) * 1000);

        if ($response['error'] !== '') {
            return ['ok' => false, 'error' => $response['error'], 'ms' => $ms, 'models' => []];
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            return [
                'ok' => false,
                'error' => $this->statusCode($response['status']),
                'status' => $response['status'],
                'message' => $this->scrub(Str::slice(trim($response['body']), 0, 200)),
                'ms' => $ms,
                'models' => [],
            ];
        }

        $models = [];
        $decoded = json_decode($response['body'], true);

        if (isset($decoded['data']) && is_array($decoded['data'])) {
            foreach (array_slice($decoded['data'], 0, 40) as $row) {
                $id = is_array($row) ? (string)($row['id'] ?? '') : (string)$row;

                if ($id !== '') {
                    $models[] = $id;
                }
            }
        }

        return ['ok' => true, 'ms' => $ms, 'models' => $models, 'status' => $response['status']];
    }

    /**
     * One chat completion. Never throws; on failure the caller keeps the
     * deterministic answer.
     *
     * @param array $messages list of ['role' => 'user', 'content' => '...']
     * @param array $options  model, max_tokens, temperature
     * @return array{ok:bool,text?:string,error?:string,message?:string,ms:int,model?:string,usage?:array}
     */
    public function chat(array $messages, array $options = []): array
    {
        if (!$this->enabled()) {
            return ['ok' => false, 'error' => 'DISABLED', 'ms' => 0];
        }

        if (!$this->configured()) {
            return ['ok' => false, 'error' => 'NOT_CONFIGURED', 'ms' => 0];
        }

        if (!$this->reachable()) {
            return ['ok' => false, 'error' => 'REMOTE_BLOCKED', 'ms' => 0];
        }

        $model = trim((string)($options['model'] ?? $this->settings['model']));
        $maxTokens = (int)($options['max_tokens'] ?? $this->settings['max_tokens']);
        $temperature = (float)($options['temperature'] ?? $this->settings['temperature']);

        $body = json_encode([
            'model' => $model,
            'messages' => self::messages($messages),
            'max_tokens' => max(16, min(4096, $maxTokens)),
            'temperature' => max(0.0, min(2.0, $temperature)),
            'stream' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (!is_string($body)) {
            return ['ok' => false, 'error' => 'BAD_REQUEST', 'ms' => 0];
        }

        $started = microtime(true);
        $response = $this->request('POST', $this->endpoint('chat/completions'), $this->headers(), $body, (int)$this->settings['timeout']);
        $ms = (int)round((microtime(true) - $started) * 1000);

        if ($response['error'] !== '') {
            return ['ok' => false, 'error' => $response['error'], 'ms' => $ms];
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            return [
                'ok' => false,
                'error' => $this->statusCode($response['status']),
                'message' => $this->scrub(Str::slice(trim($response['body']), 0, 200)),
                'ms' => $ms,
            ];
        }

        $decoded = json_decode($response['body'], true);

        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'BAD_RESPONSE', 'ms' => $ms];
        }

        $text = '';

        if (isset($decoded['choices'][0]['message']['content'])) {
            $content = $decoded['choices'][0]['message']['content'];
            $text = is_string($content) ? $content : '';
        } elseif (isset($decoded['choices'][0]['text'])) {
            $text = (string)$decoded['choices'][0]['text'];
        }

        $text = trim(str_replace("\r\n", "\n", $text));

        if ($text === '') {
            return ['ok' => false, 'error' => 'EMPTY_CHOICE', 'ms' => $ms];
        }

        return [
            'ok' => true,
            'text' => $text,
            'model' => (string)($decoded['model'] ?? $model),
            'usage' => is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [],
            'ms' => $ms,
        ];
    }

    /**
     * The whole prompt: one instruction and the question, nothing else.
     *
     * No catalogue rows, no FAQ text, no member id — the model is not a
     * database and is not given data it could invent around. Shared with
     * `chatbot:llm --ask` so the shell exercises the same prompt.
     *
     * @param string $question
     * @param string $locale
     * @return array
     */
    public static function prompt(string $question, string $locale = 'id'): array
    {
        return [
            [
                'role' => 'system',
                'content' => Lang::t($locale, 'llm_system', [
                    'language' => $locale === 'id' ? 'Bahasa Indonesia' : 'English',
                ]),
            ],
            ['role' => 'user', 'content' => trim(Str::slice($question, 0, Engine::PROMPT_MESSAGE_LIMIT))],
        ];
    }

    /**
     * @param array $messages
     * @return array
     */
    private static function messages(array $messages): array
    {
        $clean = [];

        foreach (array_slice($messages, 0, 8) as $message) {
            if (!is_array($message)) {
                continue;
            }

            $role = strtolower(trim((string)($message['role'] ?? 'user')));

            if (!in_array($role, ['system', 'user', 'assistant'], true)) {
                continue;
            }

            $content = trim(Str::slice((string)($message['content'] ?? ''), 0, self::MAX_MESSAGE));

            if ($content === '') {
                continue;
            }

            $clean[] = ['role' => $role, 'content' => $content];
        }

        return $clean;
    }

    /**
     * @return array<int,string>
     */
    private function headers(): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];

        $key = (string)$this->settings['api_key'];

        if ($key !== '') {
            $headers[] = 'Authorization: Bearer ' . $key;
        }

        return $headers;
    }

    /**
     * A provider error body can quote the key back at us. Never repeat it.
     *
     * @param string $text
     * @return string
     */
    private function scrub(string $text): string
    {
        $key = (string)$this->settings['api_key'];

        if ($key !== '' && strpos($text, $key) !== false) {
            $text = str_replace($key, self::mask($key), $text);
        }

        return $text;
    }

    /**
     * @param int $status
     * @return string
     */
    private function statusCode(int $status): string
    {
        if ($status === 401 || $status === 403) {
            return 'UNAUTHORISED';
        }

        if ($status === 404) {
            return 'NOT_FOUND';
        }

        if ($status === 429) {
            return 'RATE_LIMITED';
        }

        if ($status >= 500) {
            return 'SERVER_ERROR';
        }

        return 'HTTP_' . $status;
    }

    /**
     * Inject a fake transport (tests) or restore the real one.
     *
     * @param callable|null $transport function(string $method, string $url, array $headers, ?string $body, int $timeout): array
     * @return void
     */
    public static function setTransport(?callable $transport): void
    {
        self::$transport = $transport;
    }

    /**
     * @param string      $method
     * @param string      $url
     * @param array       $headers
     * @param string|null $body
     * @param int         $timeout
     * @return array{status:int,body:string,error:string}
     */
    private function request(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $timeout = max(3, min(120, $timeout));

        if (!is_null(self::$transport)) {
            return self::response(call_user_func(self::$transport, $method, $url, $headers, $body, $timeout));
        }

        return function_exists('curl_init')
            ? $this->withCurl($method, $url, $headers, $body, $timeout)
            : $this->withStream($method, $url, $headers, $body, $timeout);
    }

    /**
     * @param mixed $result
     * @return array{status:int,body:string,error:string}
     */
    private static function response($result): array
    {
        if (!is_array($result)) {
            return ['status' => 0, 'body' => '', 'error' => 'TRANSPORT_ERROR'];
        }

        $body = is_string($result['body'] ?? null) ? $result['body'] : '';

        if (strlen($body) > self::MAX_RESPONSE) {
            return ['status' => 0, 'body' => '', 'error' => 'RESPONSE_TOO_LARGE'];
        }

        $error = (string)($result['error'] ?? '');

        // A transport may report its own words ("connection refused",
        // "Operation timed out"). Callers branch on a small set of codes.
        if ($error !== '' && !in_array($error, ['CONNECTION_FAILED', 'TRANSPORT_ERROR', 'TIMEOUT', 'RESPONSE_TOO_LARGE'], true)) {
            $error = stripos($error, 'timed out') !== false || stripos($error, 'timeout') !== false
                ? 'TIMEOUT'
                : 'CONNECTION_FAILED';
        }

        return [
            'status' => (int)($result['status'] ?? 0),
            'body' => $body,
            'error' => $error,
        ];
    }

    /**
     * @param string      $method
     * @param string      $url
     * @param array       $headers
     * @param string|null $body
     * @param int         $timeout
     * @return array{status:int,body:string,error:string}
     */
    private function withCurl(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $handle = curl_init($url);

        if ($handle === false) {
            return ['status' => 0, 'body' => '', 'error' => 'TRANSPORT_ERROR'];
        }

        $verify = !empty($this->settings['verify_tls']);

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'SLiMS-Chatbot/1.0',
        ]);

        if (!is_null($body)) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($handle);
        $error = (string)curl_error($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($raw === false) {
            return ['status' => 0, 'body' => '', 'error' => $error === '' ? 'TRANSPORT_ERROR' : 'CONNECTION_FAILED'];
        }

        $raw = (string)$raw;

        if (strlen($raw) > self::MAX_RESPONSE) {
            return ['status' => 0, 'body' => '', 'error' => 'RESPONSE_TOO_LARGE'];
        }

        return ['status' => $status, 'body' => $raw, 'error' => ''];
    }

    /**
     * Fallback when curl is not compiled in: plain streams, same limits.
     *
     * @param string      $method
     * @param string      $url
     * @param array       $headers
     * @param string|null $body
     * @param int         $timeout
     * @return array{status:int,body:string,error:string}
     */
    private function withStream(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $verify = !empty($this->settings['verify_tls']);
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => is_null($body) ? '' : $body,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context, 0, self::MAX_RESPONSE + 1);

        if ($raw === false) {
            return ['status' => 0, 'body' => '', 'error' => 'CONNECTION_FAILED'];
        }

        if (strlen($raw) > self::MAX_RESPONSE) {
            return ['status' => 0, 'body' => '', 'error' => 'RESPONSE_TOO_LARGE'];
        }

        $status = 0;
        $lines = self::responseHeaders();

        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\d\.\d\s+(\d{3})#', (string)$line, $match)) {
                $status = (int)$match[1];
            }
        }

        return ['status' => $status, 'body' => (string)$raw, 'error' => ''];
    }

    /**
     * Response headers of the last http wrapper call.
     *
     * The magic `$http_response_header` variable is deprecated in PHP 8.5;
     * `http_get_last_response_headers()` exists since 8.4. Both are absent
     * when the call never happened, and a missing header list is harmless.
     *
     * @return array<int,string>
     */
    private static function responseHeaders(): array
    {
        $lines = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : null;

        // PHP 8.5 deprecates the variable itself, so it is only read on the
        // versions that have no replacement.
        if (!is_array($lines) && PHP_VERSION_ID < 80500 && isset($GLOBALS['http_response_header'])) {
            $lines = $GLOBALS['http_response_header'];
        }

        return is_array($lines) ? $lines : [];
    }

    /**
     * @param mixed  $value
     * @param int    $min
     * @param int    $max
     * @param mixed  $default
     * @param string $label
     * @param bool   $integer
     * @return float|int
     */
    private static function number($value, $min, $max, $default, string $label, bool $integer)
    {
        if (is_bool($value) || !is_numeric($value)) {
            self::$problems[] = $label;

            return $default;
        }

        $number = $integer ? (int)$value : (float)$value;
        $clamped = max($min, min($max, $number));

        if ($integer ? $clamped !== $number : abs($clamped - $number) > 0.000001) {
            self::$problems[] = $label;
        }

        return $integer ? (int)$clamped : round($clamped, 2);
    }

    /**
     * @param mixed  $value
     * @param string $label
     * @return bool
     */
    private static function flag($value, string $label): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int)$value !== 0;
        }

        $text = strtolower(trim((string)$value));

        if (in_array($text, ['1', 'true', 'on', 'yes', 'y'], true)) {
            return true;
        }

        if (in_array($text, ['0', 'false', 'off', 'no', 'n', ''], true)) {
            return false;
        }

        self::$problems[] = $label;

        return false;
    }

    // -----------------------------------------------------------------
    // Saving
    // -----------------------------------------------------------------

    /**
     * Save what the staff page submitted. A blank key keeps the old one, so
     * the page never has to send the secret back to the browser.
     *
     * @param array $values
     * @param array $audit
     * @return bool
     */
    public function save(array $values, array $audit = []): bool
    {
        $merged = array_merge($this->settings, $values);

        if (trim((string)($values['api_key'] ?? '')) === '') {
            $merged['api_key'] = (string)$this->settings['api_key'];
        }

        $clean = self::sanitise($merged);

        if (trim((string)$clean['base_url']) === '' && trim((string)($values['base_url'] ?? '')) !== '') {
            return false;
        }

        if (!LogStore::ensureDir(dirname($this->path))) {
            return false;
        }

        $export = [
            'enabled' => (bool)$clean['enabled'],
            'provider' => (string)$clean['provider'],
            'base_url' => (string)$clean['base_url'],
            'model' => (string)$clean['model'],
            'api_key' => (string)$clean['api_key'],
            'timeout' => (int)$clean['timeout'],
            'max_tokens' => (int)$clean['max_tokens'],
            'temperature' => (float)$clean['temperature'],
            'verify_tls' => (bool)$clean['verify_tls'],
            'allow_remote' => (bool)$clean['allow_remote'],
            'max_calls_per_minute' => (int)$clean['max_calls_per_minute'],
            'max_calls_per_hour' => (int)$clean['max_calls_per_hour'],
            'use_for_answers' => (bool)$clean['use_for_answers'],
            'label_replies' => (bool)$clean['label_replies'],
            'allow_hosts' => array_values((array)$clean['allow_hosts']),
            'circuit_failures' => (int)$clean['circuit_failures'],
            'circuit_cooldown' => (int)$clean['circuit_cooldown'],
            'updated_at' => gmdate('c'),
        ];

        $body = "<?php\n/**\n * Chatbot LLM connection, written by System -> Chatbot LLM.\n"
            . " * Generated " . $export['updated_at'] . ". Delete this file to fall back to config/chatbot.php.\n"
            . " * Contains an API key: PHP-only, 0600, outside git.\n */\n\nreturn "
            . var_export($export, true) . ";\n";

        $temp = $this->path . '.tmp-' . substr(sha1(uniqid('', true)), 0, 8);
        $handle = @fopen($temp, 'wb');

        if (!is_resource($handle)) {
            return false;
        }

        $written = @fwrite($handle, $body);
        @fflush($handle);
        @fclose($handle);

        if ($written !== strlen($body)) {
            @unlink($temp);

            return false;
        }

        @chmod($temp, 0600);

        if (is_file($this->path)) {
            @copy($this->path, $this->path . '.bak');
            @chmod($this->path . '.bak', 0600);
        }

        if (!@rename($temp, $this->path)) {
            @unlink($temp);

            return false;
        }

        @chmod($this->path, 0600);

        $this->settings = $clean;

        if ($audit !== []) {
            $this->appendAudit($export, $audit);
        }

        return true;
    }

    /**
     * Who changed the connection, when, and to which host. Never the key.
     *
     * @param array $settings
     * @param array $audit
     * @return void
     */
    private function appendAudit(array $settings, array $audit): void
    {
        $path = dirname($this->path) . DIRECTORY_SEPARATOR . self::AUDIT;
        $handle = @fopen($path, 'ab');

        if (!is_resource($handle)) {
            return;
        }

        $row = [
            'ts' => gmdate('c'),
            'action' => (string)($audit['action'] ?? 'llm.save'),
            'target' => (string)parse_url((string)$settings['base_url'], PHP_URL_HOST) . '/' . (string)$settings['model'],
            'detail' => !empty($settings['enabled']) ? 'enabled' : 'disabled',
            'actor' => Str::slice((string)($audit['actor'] ?? ''), 0, 60),
            'version' => 0,
            'hash' => substr(sha1(json_encode($settings)), 0, 16),
        ];

        if (@flock($handle, LOCK_EX)) {
            if ((int)@filesize($path) === 0) {
                @fwrite($handle, "<?php exit; ?>\n");
            }

            @fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            @flock($handle, LOCK_UN);
        }

        @fclose($handle);
    }
}
