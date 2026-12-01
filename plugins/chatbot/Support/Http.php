<?php
/**
 * JSON endpoint shared by the OPAC page and the staff page
 *
 * Both surfaces post `{message, confirm, csrf_token}` here and receive the
 * Engine response. The endpoint intentionally does *not* live in the
 * `custom_api_route` bridge: it must run inside the normal SLiMS session
 * (memberArea or admin) so the role comes from the session cookie, not
 * from a token in the request body.
 *
 * `process()` is pure with respect to output (it returns the payload), so
 * the whole request pipeline can be unit tested; `handle()` is the thin
 * wrapper that writes JSON and exits.
 *
 * @license GPLv3
 */

namespace Chatbot;

final class Http
{
    const CSRF_KEY = 'chatbot_csrf';

    /** Largest request body accepted, in bytes (256 KB). */
    const MAX_BODY = 262144;

    /**
     * Is this request for the chat endpoint? (`?action=ask`)
     *
     * @return bool
     */
    public static function isAsk(): bool
    {
        return isset($_GET['action']) && $_GET['action'] === 'ask';
    }

    /**
     * Full request handling: parse, validate, answer, exit.
     *
     * @param array       $actor
     * @param string      $surface opac|admin
     * @param object|null $service
     * @return void
     */
    public static function handle(array $actor, string $surface = 'opac', $service = null)
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string)$_SERVER['REQUEST_METHOD']) : 'POST';

        if ($method !== 'POST') {
            self::respond([
                'ok' => false,
                'error' => [
                    'code' => 'METHOD_NOT_ALLOWED',
                    'message' => 'The chat endpoint only accepts POST.',
                ],
            ], 405);
        }

        $payload = self::process(self::readInput(), $actor, $surface, $service);

        self::respond($payload, $payload['ok'] ? 200 : 422);
    }

    /**
     * Validate a request and run the engine.
     *
     * @param array       $input
     * @param array       $actor
     * @param string      $surface
     * @param object|null $service
     * @param array       $config
     * @return array
     */
    public static function process(array $input, array $actor, string $surface = 'opac', $service = null, array $config = []): array
    {
        $config = $config === [] ? Config::all() : array_merge(Config::defaults(), $config);
        $locale = Lang::locale($config);

        $surfaceKey = $surface === 'admin' ? 'admin' : 'opac';

        if (empty($config['enabled']) || empty($config[$surfaceKey])) {
            return [
                'ok' => false,
                'error' => [
                    'code' => 'CHATBOT_DISABLED',
                    'message' => Lang::t($locale, 'ui_disabled'),
                ],
            ];
        }

        $csrf = (string)($input['csrf_token'] ?? '');

        if (!self::validCsrf($csrf)) {
            return [
                'ok' => false,
                'error' => [
                    'code' => 'CSRF_FAILED',
                    'message' => Lang::t($locale, 'ui_session_expired'),
                ],
            ];
        }

        $message = isset($input['message']) ? (string)$input['message'] : '';
        $confirm = isset($input['confirm']) ? (string)$input['confirm'] : null;

        // Thumbs up/down: a separate POST that never runs the engine, so it
        // cannot be used to smuggle a question past the rate limit.
        if (isset($input['feedback'])) {
            $log = new LogStore($config);
            $req = (string)($input['req'] ?? '');
            $value = in_array($input['feedback'], ['up', 'down'], true) ? (string)$input['feedback'] : '';

            if ($value === '' || !LogStore::validReq($req) || !$log->feedback($req, $value, [
                'surface' => $surfaceKey,
                'role' => (string)($actor['role'] ?? 'guest'),
                'actor_id' => (string)($actor['member_id'] ?? ($actor['id'] ?? '')),
            ])) {
                return [
                    'ok' => false,
                    'error' => [
                        'code' => 'FEEDBACK_INVALID',
                        'message' => Lang::t($locale, 'feedback_invalid'),
                    ],
                ];
            }

            return ['ok' => true, 'feedback' => $value, 'meta' => ['request' => $req]];
        }

        if (trim($message) === '' && ($confirm === null || $confirm === '')) {
            return [
                'ok' => false,
                'error' => [
                    'code' => 'EMPTY_MESSAGE',
                    'message' => Lang::t($locale, 'not_understood', [
                        'examples' => Lang::t($locale, 'examples_' . Intent::normaliseRole((string)($actor['role'] ?? 'guest'))),
                    ]),
                ],
            ];
        }

        $started = microtime(true);
        $req = LogStore::reqId();

        // Continuation across requests: the browser has a session, so the
        // pointer to the last list lives there (ids and offsets only).
        $engine = new Engine($actor, $config, $service);
        $engine->seed(self::context());

        $response = $engine->handle($message, $confirm);
        $response['surface'] = $surface;

        if (empty($confirm)) {
            self::rememberContext($engine->context());
        }

        $intent = (string)($response['meta']['intent'] ?? Intent::NONE);
        $confirmState = '';

        if (!empty($response['pending'])) {
            $confirmState = 'planned';
        } elseif (!empty($response['meta']['confirmed'])) {
            $confirmState = 'committed';
        }

        $log = new LogStore($config);
        $log->record([
            'req' => $req,
            'surface' => $surfaceKey,
            'role' => (string)($actor['role'] ?? 'guest'),
            'actor_id' => (string)($actor['member_id'] ?? ($actor['id'] ?? '')),
            'locale' => $locale,
            'q' => $message,
            'intent' => $intent,
            'faq_id' => (string)($response['meta']['faq_id'] ?? ''),
            'stage' => (string)($response['meta']['stage'] ?? ''),
            'ms' => (int)round((microtime(true) - $started) * 1000),
            'write' => Policy::isWrite($intent),
            'confirm' => $confirmState,
            'guard' => (string)($response['meta']['guard'] ?? ''),
            'err' => $response['ok'] ? '' : (string)($response['error']['code'] ?? ''),
            'tokens_in' => (int)($response['meta']['llm']['usage']['prompt_tokens'] ?? 0),
            'tokens_out' => (int)($response['meta']['llm']['usage']['completion_tokens'] ?? 0),
        ]);

        $response['meta']['request'] = $req;

        return $response;
    }

    /**
     * The follow-up pointer kept in the session, if any.
     *
     * @return array
     */
    private static function context(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return [];
        }

        $context = isset($_SESSION['chatbot_context']) ? $_SESSION['chatbot_context'] : null;

        return is_array($context) ? $context : [];
    }

    /**
     * @param array $context
     * @return void
     */
    private static function rememberContext(array $context)
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        if (empty($context['ids'])) {
            unset($_SESSION['chatbot_context']);

            return;
        }

        $_SESSION['chatbot_context'] = [
            'ids' => array_slice(array_map('intval', (array)$context['ids']), 0, 20),
            'offset' => max(0, (int)($context['offset'] ?? 0)),
            'total' => max(0, (int)($context['total'] ?? 0)),
            'q' => (string)($context['q'] ?? ''),
            'sort' => (string)($context['sort'] ?? 'relevance'),
        ];
    }

    /**
     * Read the request body: JSON first, then form encoded.
     *
     * @return array
     */
    public static function readInput(): array
    {
        $body = self::body();

        if (!empty($body['data'])) {
            return $body['data'];
        }

        return isset($_POST) && is_array($_POST) ? $_POST : [];
    }

    /**
     * Read the request body once, with a ceiling.
     *
     * The chat endpoint and the channel webhook are reachable without a login,
     * so an unbounded `file_get_contents('php://input')` lets one request ask
     * for as much memory as it likes. Anything above the ceiling is reported
     * and never decoded; the caller decides whether that is a 413 or an empty
     * message.
     *
     * @param int $limit bytes
     * @return array{raw:string,data:array,too_large:bool}
     */
    public static function body(int $limit = self::MAX_BODY): array
    {
        $raw = '';

        if (isset($_SERVER['REQUEST_METHOD'])) {
            $handle = @fopen('php://input', 'rb');

            if ($handle !== false) {
                $read = @stream_get_contents($handle, $limit + 1);
                $raw = is_string($read) ? $read : '';
                @fclose($handle);
            }
        }

        return self::decodeBody($raw, $limit);
    }

    /**
     * Decode a body that was already read. Kept separate so the limits can be
     * exercised without a real request.
     *
     * @param string $raw
     * @param int    $limit
     * @return array{raw:string,data:array,too_large:bool}
     */
    public static function decodeBody(string $raw, int $limit = self::MAX_BODY): array
    {
        if ($limit > 0 && strlen($raw) > $limit) {
            return ['raw' => '', 'data' => [], 'too_large' => true];
        }

        if ($raw === '') {
            return ['raw' => '', 'data' => [], 'too_large' => false];
        }

        $decoded = json_decode($raw, true, 32);

        if (is_array($decoded)) {
            return ['raw' => $raw, 'data' => $decoded, 'too_large' => false];
        }

        // Form posts and the older gateways that send `phone=..&message=..`.
        $parsed = [];
        parse_str($raw, $parsed);

        return ['raw' => $raw, 'data' => is_array($parsed) ? $parsed : [], 'too_large' => false];
    }

    /**
     * The token embedded in the rendered page. Stable for the session so a
     * long conversation keeps working.
     *
     * @return string
     */
    public static function token(): string
    {
        if (empty($_SESSION[self::CSRF_KEY]) || !is_string($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(16));
        }

        return $_SESSION[self::CSRF_KEY];
    }

    /**
     * @param string $submitted
     * @return bool
     */
    public static function validCsrf(string $submitted): bool
    {
        $stored = isset($_SESSION[self::CSRF_KEY]) ? (string)$_SESSION[self::CSRF_KEY] : '';

        if ($stored === '' || $submitted === '') {
            return false;
        }

        return hash_equals($stored, $submitted);
    }

    /**
     * Emit JSON and stop the request before the template renders.
     *
     * @param array $payload
     * @param int   $status
     * @return void
     */
    public static function respond(array $payload, int $status = 200)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
        }

        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
