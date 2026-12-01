<?php
/**
 * Messaging channels (WhatsApp, Telegram, generic gateways)
 *
 * The same engine, reached from a webhook instead of a browser. Three things
 * differ, and only three:
 *
 *   1. **Identity.** A chat app knows a phone number or a chat id, not a
 *      SLiMS session. The mapping is an explicit allow-list in
 *      `config/chatbot.php`; nothing is matched automatically, so a spoofed
 *      phone number cannot become a member account.
 *   2. **Confirmation.** There is no cookie to bind a token to, so the
 *      pending action is stored server-side per sender (`ChannelStore`) and
 *      the user confirms by replying "YA".
 *   3. **Formatting.** Replies are plain text: facts as `Label: value`,
 *      records as bullets, notices prefixed with a marker.
 *
 * Everything else — the role matrix, the write gates, the audit trail, the
 * masking — is the engine from the browser version.
 *
 * @license GPLv3
 */

namespace Chatbot;

final class Channel
{
    /** Hard ceiling for one reply (SMS/WhatsApp friendly). */
    const MAX_REPLY = 1400;

    /**
     * Channel configuration merged over the defaults.
     *
     * @param array $config
     * @return array
     */
    public static function config(array $config = []): array
    {
        $defaults = Config::defaults();
        $defaults = isset($defaults['channel']) && is_array($defaults['channel']) ? $defaults['channel'] : [];
        $provided = isset($config['channel']) && is_array($config['channel']) ? $config['channel'] : [];

        return array_merge($defaults, $provided);
    }

    /**
     * Handle one webhook payload.
     *
     * @param array       $payload raw JSON body (native or normalized)
     * @param array       $config  chatbot configuration
     * @param object|null $service CLI-Anything service (tests inject a fake)
     * @param array       $headers request headers
     * @param int|null    $now     clock override
     * @return array{ok:bool,status:int,role:string,reply:string,pending:bool,intent:?string,error?:array}
     */
    public static function handle(array $payload, array $config = [], $service = null, array $headers = [], ?int $now = null): array
    {
        $now = is_null($now) ? time() : $now;
        $config = $config === [] ? Config::all() : array_merge(Config::defaults(), $config);
        $channelConfig = self::config($config);
        $locale = Lang::locale($config);

        if (empty($channelConfig['enabled'])) {
            return self::failure('CHATBOT_DISABLED', Lang::t($locale, 'ui_disabled'), 404);
        }

        if (trim((string)($channelConfig['token'] ?? '')) === '' || !self::authorized($headers, (string)$channelConfig['token'])) {
            return self::failure('UNAUTHORIZED', Lang::t($locale, 'channel_unauthorized'), 401);
        }

        // Meta signs the raw body with the app secret; when the operator sets
        // `signature_secret`, an unsigned request is refused before anything
        // is parsed. Off by default: a local gateway that only knows the
        // shared token keeps working.
        $signature = self::signature($headers);

        if (!self::signatureValid($signature, (string)($channelConfig['signature_secret'] ?? ''), (string)($payload['__raw'] ?? ''))) {
            return self::failure('UNAUTHORIZED', Lang::t($locale, 'channel_unauthorized'), 401);
        }

        // Retries are normal: Meta redelivers until it gets a 200. A message
        // already answered must not be answered twice (two checkouts), so the
        // provider's message id, when present, is the dedupe key.
        $dedupe = self::messageId($payload);

        if ($dedupe !== '') {
            $seen = new ChannelStore($channelConfig);
            $key = self::dedupeKey($dedupe);

            if (!$seen->markOnce($key, 600, $now)) {
                return self::answer('guest', Lang::t($locale, 'channel_duplicate'), false, null);
            }
        }

        $message = self::normalize($payload);

        if ($message['text'] === '') {
            return self::failure('EMPTY_MESSAGE', Lang::t($locale, 'channel_missing'), 422);
        }

        $actor = self::identity($message['channel'], $message['from'], $channelConfig);
        $key = $message['channel'] . '|' . $message['from'];
        $store = new ChannelStore($channelConfig);
        $started = microtime(true);
        $committed = false;

        try {
            if (!$store->allow($key, 'messages', (int)($config['rate_limit_per_minute'] ?? 20), 60, $now)) {
                return self::failure('RATE_LIMITED', Lang::t($locale, 'rate_limited'), 429);
            }

            $engine = new Engine($actor, $config, $service, true, $store);
            $response = null;
            $pending = false;

            if (self::isConfirm($message['text'], $channelConfig)) {
                $action = $store->takeAction($key, $now);

                if (is_null($action)) {
                    return self::answer($actor['role'], Lang::t($locale, 'channel_expired'), false, null);
                }

                if (!$store->allow($key, 'writes', (int)($config['max_writes_per_hour'] ?? 5), 3600, $now)) {
                    return self::failure('RATE_LIMITED', Lang::t($locale, 'rate_limited'), 429);
                }

                $response = $engine->commitWrite([
                    'name' => (string)($action['intent'] ?? ''),
                    'params' => (array)($action['params'] ?? []),
                ]);
                $committed = true;
            } elseif (self::isCancel($message['text'], $channelConfig)) {
                $store->takeAction($key, $now);

                return self::answer($actor['role'], Lang::t($locale, 'channel_cancelled'), false, null);
            } elseif (($verdict = self::feedbackWord($message['text'], $channelConfig)) !== '') {
                // Text thumbs up/down: marks the previous answer, answers
                // nothing. A channel has no buttons, and without this the
                // feedback queue only ever hears from OPAC visitors.
                $req = $store->lastReq($key, $now);
                $log = new LogStore($config);

                if ($req === '' || !$log->feedback($req, $verdict, [
                    'surface' => (string)$message['channel'],
                    'role' => (string)$actor['role'],
                    'actor_id' => (string)($actor['member_id'] ?? ($actor['id'] ?? '')),
                ])) {
                    return self::answer($actor['role'], Lang::t($locale, 'feedback_invalid'), false, Intent::NONE);
                }

                return self::answer($actor['role'], Lang::t($locale, 'channel_feedback_thanks'), false, Intent::NONE);
            } else {
                // Continuation: "yang kedua" / "lihat lainnya" only makes
                // sense with the list the sender saw a moment ago.
                $engine->seed($store->context($key, $now));
                $response = $engine->handle($message['text']);

                $context = $engine->context();

                if (!empty($context)) {
                    $store->putContext($key, $context, 900, $now);
                }

                if (!empty($response['pending']['action'])) {
                    $store->putAction($key, (array)$response['pending']['action'], (int)($config['confirm_ttl'] ?? 180), $now);
                    $pending = true;
                }
            }

            $req = self::logMessage($message, $actor, $config, $locale, $response, $pending, $committed, $started);

            if ($req !== '') {
                $store->putLastReq($key, $req, 900, $now);
            }

            // A failed answer keeps its error code: the webhook caller (and
            // the log) can then tell "nothing found" from "the service is
            // down" instead of seeing an empty, successful-looking reply.
            return self::answer(
                (string)($response['role'] ?? $actor['role']),
                self::render($response, $locale, $pending),
                $pending,
                (string)($response['meta']['intent'] ?? null),
                (bool)($response['ok'] ?? true),
                isset($response['error']['code']) ? (string)$response['error']['code'] : null
            );
        } catch (\Throwable $error) {
            return self::failure('UNEXPECTED_ERROR', Lang::t($locale, 'error_generic'), 500);
        }
    }

    /**
     * One row in the conversation log, with the channel as the surface.
     *
     * @param array  $message
     * @param array  $actor
     * @param array  $config
     * @param string $locale
     * @param array  $response
     * @param bool   $pending
     * @param bool   $committed
     * @param float  $started
     * @return void
     */
    private static function logMessage(
        array $message,
        array $actor,
        array $config,
        string $locale,
        array $response,
        bool $pending,
        bool $committed,
        float $started
    ): string {
        $intent = (string)($response['meta']['intent'] ?? Intent::NONE);
        $req = LogStore::reqId();

        $log = new LogStore($config);
        $log->record([
            'req' => $req,
            'surface' => substr((string)$message['channel'], 0, 20),
            'role' => (string)($response['role'] ?? $actor['role'] ?? 'guest'),
            'actor_id' => (string)($actor['member_id'] ?? ($actor['id'] ?? '')),
            'locale' => $locale,
            'q' => (string)$message['text'],
            'intent' => $intent,
            'faq_id' => (string)($response['meta']['faq_id'] ?? ''),
            'stage' => (string)($response['meta']['stage'] ?? ''),
            'ms' => (int)round((microtime(true) - $started) * 1000),
            'write' => Policy::isWrite($intent),
            'confirm' => $committed ? 'committed' : ($pending ? 'planned' : ''),
            'guard' => (string)($response['meta']['guard'] ?? ''),
            'err' => !empty($response['ok']) ? '' : (string)($response['error']['code'] ?? ''),
            'tokens_in' => (int)($response['meta']['llm']['usage']['prompt_tokens'] ?? 0),
            'tokens_out' => (int)($response['meta']['llm']['usage']['completion_tokens'] ?? 0),
        ]);

        return $req;
    }

    /**
     * Did this message read like a thumbs up/down?
     *
     * Only when the operator configured the words: someone asking "apakah
     * ini membantu?" would otherwise mark the previous answer by accident,
     * so the match is on the whole message, not a substring.
     *
     * @param string $text
     * @param array  $channelConfig
     * @return string up|down|''
     */
    private static function feedbackWord(string $text, array $channelConfig): string
    {
        $words = $channelConfig['feedback_words'] ?? [];

        if (!is_array($words) || empty($words)) {
            return '';
        }

        $clean = self::cleanWord($text);

        foreach (['up', 'down'] as $verdict) {
            $list = is_array($words[$verdict] ?? null) ? $words[$verdict] : [];

            if (in_array($clean, self::words($list), true)) {
                return $verdict;
            }
        }

        return '';
    }

    /**
     * Normalize Telegram, WhatsApp Cloud API, common Indonesian gateways,
     * and our own `{channel, from, text}` shape.
     *
     * @param array $payload
     * @return array{channel:string,from:string,text:string}
     */
    public static function normalize(array $payload): array
    {
        $channel = strtolower(trim((string)($payload['channel'] ?? '')));
        $from = trim((string)($payload['from'] ?? ''));
        $text = trim((string)($payload['text'] ?? ''));

        // Telegram: {"message": {"chat": {"id": …}, "text": "…"}}
        if ($text === '' && isset($payload['message']) && is_array($payload['message'])) {
            $channel = $channel === '' ? 'telegram' : $channel;
            $from = $from === '' ? trim((string)($payload['message']['chat']['id'] ?? '')) : $from;
            $text = trim((string)($payload['message']['text'] ?? ''));
        }

        // WhatsApp Cloud API: entry[0].changes[0].value.messages[0]
        if ($text === '' && isset($payload['entry'][0]['changes'][0]['value']['messages'][0])) {
            $incoming = $payload['entry'][0]['changes'][0]['value']['messages'][0];
            $channel = $channel === '' ? 'whatsapp' : $channel;
            $from = $from === '' ? trim((string)($incoming['from'] ?? '')) : $from;
            $text = trim((string)($incoming['text']['body'] ?? ''));
        }

        // Wablas / Fonnte / most local gateways: {"phone": "…", "message": "…"}
        if ($text === '' && isset($payload['phone'], $payload['message']) && is_string($payload['message'])) {
            $channel = $channel === '' ? 'whatsapp' : $channel;
            $from = $from === '' ? trim((string)$payload['phone']) : $from;
            $text = trim((string)$payload['message']);
        }

        return [
            'channel' => $channel === '' ? 'generic' : $channel,
            'from' => $from,
            'text' => $text,
        ];
    }

    /**
     * @param array  $headers
     * @param string $expected
     * @return bool
     */
    /**
     * The raw-body signature header, lower-cased name lookup included.
     *
     * Meta sends `X-Hub-Signature-256: sha256=<hex>`; some gateways send
     * `X-Chatbot-Signature` with the same layout.
     *
     * @param array $headers
     * @return string
     */
    public static function signature(array $headers): string
    {
        foreach ($headers as $name => $value) {
            $name = strtolower((string)$name);

            if (in_array($name, ['x-hub-signature-256', 'x-chatbot-signature', 'x-signature'], true)) {
                return trim((string)$value);
            }
        }

        foreach (['HTTP_X_HUB_SIGNATURE_256', 'HTTP_X_CHATBOT_SIGNATURE'] as $serverKey) {
            if (isset($_SERVER[$serverKey]) && $_SERVER[$serverKey] !== '') {
                return trim((string)$_SERVER[$serverKey]);
            }
        }

        return '';
    }

    /**
     * @param string $header signature header as received
     * @param string $secret configured secret; empty disables the check
     * @param string $body   raw request body
     * @return bool
     */
    public static function signatureValid(string $header, string $secret, string $body): bool
    {
        if ($secret === '') {
            return true;
        }

        if ($header === '' || $body === '') {
            return false;
        }

        $provided = $header;

        if (stripos($provided, 'sha256=') === 0) {
            $provided = substr($provided, 7);
        }

        $expected = hash_hmac('sha256', $body, $secret);

        return hash_equals($expected, $provided);
    }

    /**
     * Provider message id, when the payload carries one.
     *
     * @param array $payload
     * @return string
     */
    public static function messageId(array $payload): string
    {
        $candidates = [
            $payload['message_id'] ?? null,
            $payload['messageId'] ?? null,
            $payload['id'] ?? null,
            $payload['message']['message_id'] ?? null,
            $payload['entry'][0]['changes'][0]['value']['messages'][0]['id'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $value = trim((string)$candidate);

            if ($value !== '' && strlen($value) <= 120 && preg_match('/^[A-Za-z0-9._:\-]+$/', $value)) {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param string $messageId
     * @return string
     */
    private static function dedupeKey(string $messageId): string
    {
        return 'id|' . substr(sha1($messageId), 0, 32);
    }

    /**
     * @param array $headers
     * @param string $expected
     * @return bool
     */
    public static function authorized(array $headers, string $expected): bool
    {
        if ($expected === '') {
            return false;
        }

        $provided = '';

        foreach ($headers as $name => $value) {
            $name = strtolower((string)$name);

            if ($name === 'x-chatbot-token') {
                $provided = trim((string)$value);
                break;
            }

            if ($name === 'authorization' && preg_match('/^Bearer\s+(.+)$/i', trim((string)$value), $match)) {
                $provided = trim($match[1]);
            }
        }

        if ($provided === '' && isset($_SERVER['HTTP_X_CHATBOT_TOKEN'])) {
            $provided = trim((string)$_SERVER['HTTP_X_CHATBOT_TOKEN']);
        }

        return $provided !== '' && hash_equals($expected, $provided);
    }

    /**
     * Resolve a sender to a role. Unknown senders are guests.
     *
     * @param string $channel
     * @param string $from
     * @param array  $channelConfig
     * @return array
     */
    public static function identity(string $channel, string $from, array $channelConfig): array
    {
        $key = strtolower($channel) . ':' . strtolower(trim($from));

        $maps = [
            'staff' => self::identityMap($channelConfig['staff'] ?? []),
            'members' => self::identityMap($channelConfig['members'] ?? []),
        ];

        if (isset($maps['staff'][$key]) && $maps['staff'][$key] !== '') {
            return Actor::make(Policy::STAFF, (string)$maps['staff'][$key], 'Channel');
        }

        if (isset($maps['members'][$key]) && $maps['members'][$key] !== '') {
            return Actor::make(Policy::MEMBER, (string)$maps['members'][$key], '');
        }

        return Actor::anonymous(Policy::GUEST);
    }

    /**
     * Render an engine response as messaging text.
     *
     * @param array  $response
     * @param string $locale
     * @param bool   $pending
     * @return string
     */
    public static function render(array $response, string $locale, bool $pending = false): string
    {
        $lines = [];
        $text = trim((string)($response['reply']['text'] ?? ''));

        if ($text !== '') {
            $lines[] = $text;
        }

        $markers = [
            'info' => '[i]',
            'warn' => '[!]',
            'success' => '[ok]',
            'error' => '[x]',
        ];

        foreach ((array)($response['reply']['blocks'] ?? []) as $block) {
            $type = (string)($block['type'] ?? '');

            if ($type === 'notice' && !empty($block['text'])) {
                $body = trim((string)$block['text']);

                if ($body === $text) {
                    continue;
                }

                $lines[] = ($markers[(string)($block['tone'] ?? 'info')] ?? '[i]') . ' ' . $body;
            }

            if ($type === 'facts') {
                foreach ((array)($block['items'] ?? []) as $fact) {
                    $lines[] = trim((string)($fact['label'] ?? '')) . ': ' . trim((string)($fact['value'] ?? '-'));
                }
            }

            if ($type === 'list') {
                foreach ((array)($block['items'] ?? []) as $item) {
                    $line = '• ' . trim((string)($item['title'] ?? '-'));
                    $meta = trim((string)($item['meta'] ?? ''));

                    if ($meta !== '') {
                        $line .= "\n  " . $meta;
                    }

                    if (!empty($item['badge'])) {
                        $line .= ' [' . trim((string)$item['badge']) . ']';
                    }

                    $lines[] = $line;
                }
            }

            if ($type === 'link' && !empty($block['href'])) {
                $lines[] = trim((string)($block['label'] ?? '')) . ': ' . (string)$block['href'];
            }
        }

        $output = implode("\n", $lines);

        if ($pending) {
            $output .= "\n\n" . Lang::t($locale, 'channel_confirm_hint');
        }

        if (Str::length($output) > self::MAX_REPLY) {
            $output = Str::slice($output, 0, self::MAX_REPLY - 1) . '…';
        }

        return $output;
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    /**
     * @param string $text
     * @param array  $channelConfig
     * @return bool
     */
    private static function isConfirm(string $text, array $channelConfig): bool
    {
        return in_array(self::cleanWord($text), self::words($channelConfig['confirm_words'] ?? []), true);
    }

    /**
     * @param string $text
     * @param array  $channelConfig
     * @return bool
     */
    private static function isCancel(string $text, array $channelConfig): bool
    {
        return in_array(self::cleanWord($text), self::words($channelConfig['cancel_words'] ?? []), true);
    }

    /**
     * @param string $text
     * @return string
     */
    private static function cleanWord(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', Str::lower($text)));
    }

    /**
     * @param mixed $words
     * @return array
     */
    private static function words($words): array
    {
        $out = [];

        foreach ((array)$words as $word) {
            $out[] = self::cleanWord((string)$word);
        }

        return $out;
    }

    /**
     * @param mixed $map
     * @return array
     */
    private static function identityMap($map): array
    {
        $out = [];

        foreach ((array)$map as $key => $value) {
            $normalized = strtolower(str_replace('|', ':', trim((string)$key)));
            $out[$normalized] = $value;
        }

        return $out;
    }

    /**
     * @param string      $role
     * @param string      $reply
     * @param bool        $pending
     * @param string|null $intent
     * @param bool        $ok
     * @return array
     */
    private static function answer(string $role, string $reply, bool $pending, ?string $intent, bool $ok = true, ?string $code = null): array
    {
        $response = [
            'ok' => $ok,
            'status' => $ok ? 200 : 422,
            'role' => Intent::normaliseRole($role),
            'reply' => $reply,
            'pending' => $pending,
            'intent' => $intent === '' ? null : $intent,
        ];

        if (!$ok && $code !== null && $code !== '') {
            $response['error'] = ['code' => $code, 'message' => $reply];
        }

        return $response;
    }

    /**
     * @param string $code
     * @param string $message
     * @param int    $status
     * @return array
     */
    private static function failure(string $code, string $message, int $status): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'role' => Policy::GUEST,
            'reply' => $message,
            'pending' => false,
            'intent' => null,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
