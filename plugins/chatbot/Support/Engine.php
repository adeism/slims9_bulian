<?php
/**
 * Chat engine
 *
 * Turns a message into an intent (Intent), checks the role (Policy), calls
 * the CLI-Anything service, and renders the answer as text + blocks that
 * the browser paints with `textContent` (so a title from the database can
 * never inject markup).
 *
 * The important property: this class owns no SQL and no business rule. It
 * is a mouth in front of `Commands\Support\CliAnything`, the same service
 * behind `php index.php clianything:*` and the HTTP bridge. Gates, audit,
 * PII masking and loan rules therefore behave identically in all three.
 *
 * @license GPLv3
 */

namespace Chatbot;

final class Engine
{
    /** @var array */
    private $config;

    /** @var string */
    private $role;

    /** @var array */
    private $actor;

    /** @var string */
    private $locale;

    /** @var object|null */
    private $service;

    /** @var int */
    private $ttl;

    /** @var bool hand the raw action to the caller instead of a browser token */
    private $stateless;

    /** @var ChannelStore|null counter storage for the stateless surfaces */
    private $channelStore;

    /** @var string the message being answered (shared with the model prompt) */
    private $lastMessage = '';

    /**
     * Last answer the follow-up can point back at: intent, the page it came
     * from, the ids on that page and how many rows the query had in total.
     * Ids only — never the question text, never patron data — so it stays
     * safe to keep next to a session or a channel file.
     *
     * @var array
     */
    private $followUp = [];

    /** Longest question the prompt keeps; the rest is cut and flagged. */
    const PROMPT_MESSAGE_LIMIT = 500;

    /** How many rows a catalogue page shows, and therefore how much "lihat lainnya" advances by. */
    const PAGE_SIZE = 5;

    /**
     * @param array       $actor   from Actor::fromOpac()/fromAdmin()
     * @param array       $config  defaults to Config::all()
     * @param object|null $service anything with the CliAnything method set
     */
    public function __construct(array $actor, array $config = [], $service = null, bool $stateless = false, ?ChannelStore $channelStore = null)
    {
        $this->actor = array_merge(Actor::anonymous(), $actor);
        $this->role = Intent::normaliseRole((string)$this->actor['role']);
        $this->config = $config === [] ? Config::all() : array_merge(Config::defaults(), $config);
        $this->locale = Lang::locale($this->config);
        $this->service = $service;
        $this->ttl = max(30, min(900, (int)($this->config['confirm_ttl'] ?? 180)));
        $this->stateless = $stateless;

        // A webhook has no session, so the per-session counter is empty on
        // every request. The sender's store file is the only place a limit
        // can live there; the caller already owns one and passes it in.
        $this->channelStore = $channelStore;
    }

    /**
     * Handle one message (or one confirmation).
     *
     * @param string      $message
     * @param string|null $confirmToken token returned by a previous reply
     * @return array
     */
    public function handle(string $message, ?string $confirmToken = null): array
    {
        $message = trim($message);
        $max = max(40, (int)($this->config['max_message_length'] ?? 500));

        if (Str::length($message) > $max) {
            return $this->plain(Lang::t($this->locale, 'too_long', ['max' => $max]), 'warn');
        }

        if (!RateLimit::hit(RateLimit::MESSAGES, (int)($this->config['rate_limit_per_minute'] ?? 20), 60)) {
            return $this->plain(Lang::t($this->locale, 'rate_limited'), 'warn');
        }

        $this->lastMessage = $message;

        if (!is_null($confirmToken) && $confirmToken !== '') {
            return $this->handleConfirm($confirmToken);
        }

        // Whatever the library decided the bot must not discuss is refused
        // here, before the rule table, the catalogue or the service.
        $blocked = Guard::question($message, $this->config);

        if (!is_null($blocked)) {
            return $this->guarded($blocked);
        }

        $intent = Intent::resolve($message, $this->role);

        // A FAQ is not a command: try it only where the rule table is unsure
        // (fallback search or no match at all), so "pinjaman saya" is never
        // answered with the opening hours.
        if ($this->faqApplies($intent)) {
            $faq = Faq::match($message, $this->config, $this->locale);

            if (!is_null($faq)) {
                return $this->renderFaq($faq);
            }
        }

        if (!Policy::allows($this->role, $intent['name'])) {
            return $this->denied($intent);
        }

        return $this->dispatch($intent);
    }

    /**
     * Seed the follow-up memory from a previous request (a channel passes
     * its store here; the browser keeps it in the session).
     *
     * Only shape is trusted: ids are ints, offsets are bounded, the query
     * is cut short, and anything else (a member id, a name) is dropped.
     *
     * @param array $context ids|offset|total|q|sort
     * @return void
     */
    public function seed(array $context)
    {
        $ids = array_slice(array_values(array_filter(array_map('intval', (array)($context['ids'] ?? [])))), 0, 20);

        if (empty($ids)) {
            return;
        }

        $this->followUp = [
            'intent' => Intent::BIBLIO_LIST,
            'ids' => $ids,
            'offset' => max(0, (int)($context['offset'] ?? 0)),
            'total' => max(count($ids), (int)($context['total'] ?? count($ids))),
            'q' => Str::slice((string)($context['q'] ?? ''), 0, 120),
            'sort' => (string)($context['sort'] ?? 'relevance'),
        ];
    }

    /**
     * What the next message may point back at, for a caller that has
     * somewhere to keep it. Empty when nothing listable was answered.
     *
     * @return array
     */
    public function context(): array
    {
        return $this->followUp;
    }

    /**
     * @return string
     */
    public function role(): string
    {
        return $this->role;
    }

    /**
     * @return string
     */
    public function locale(): string
    {
        return $this->locale;
    }

    // -----------------------------------------------------------------
    // Dispatch
    // -----------------------------------------------------------------

    /**
     * @param array $intent
     * @return array
     */
    private function dispatch(array $intent): array
    {
        switch ($intent['name']) {
            case Intent::GREETING:
                return $this->greeting();

            case Intent::THANKS:
                return $this->plain(Lang::t($this->locale, 'greet_' . $this->role, $this->greetingPlaceholders()));

            case Intent::HELP:
                return $this->help();

            case Intent::WHOAMI:
                return $this->whoami();

            case Intent::FOLLOW_UP:
                return $this->followUp((array)$intent['params']);

            case Intent::NONE:
                return $this->notUnderstood();
        }

        $params = Policy::scope($this->role, $intent['name'], (array)$intent['params'], $this->actor, $this->config);

        if (Policy::isWrite($intent['name'])) {
            return $this->writeFlow($intent['name'], $params);
        }

        return $this->readFlow($intent['name'], $params, $intent);
    }

    /**
     * @return array
     */
    private function greeting(): array
    {
        $text = Lang::t($this->locale, 'greet_' . $this->role, $this->greetingPlaceholders());

        return $this->plain($text);
    }

    /**
     * @return array
     */
    private function help(): array
    {
        $blocks = [
            $this->block('text', ['text' => Lang::t($this->locale, 'help')]),
            $this->block('list', [
                'title' => Lang::t($this->locale, 'ui_chips'),
                'items' => array_map(function ($line) {
                    return ['title' => $line];
                }, Intent::chips($this->role, $this->locale)),
            ]),
        ];

        $faqTopics = Faq::topics($this->config, $this->locale, 6);

        if (!empty($faqTopics)) {
            $blocks[] = $this->block('list', [
                'title' => Lang::t($this->locale, 'faq_topics'),
                'items' => array_map(function ($question) {
                    return ['title' => $question];
                }, $faqTopics),
            ]);
        }

        if ($this->role === Policy::GUEST) {
            $blocks[] = $this->loginLink();
        }

        return $this->respond(Lang::t($this->locale, 'help'), $blocks);
    }

    /**
     * @return array
     */
    private function whoami(): array
    {
        if ($this->role === Policy::MEMBER) {
            return $this->readFlow(Intent::MY_PROFILE, ['member' => (string)$this->actor['member_id'], 'limit' => 5], [
                'name' => Intent::MY_PROFILE,
                'confidence' => 1.0,
            ]);
        }

        if ($this->role === Policy::STAFF) {
            $items = [
                ['label' => Lang::t($this->locale, 'ui_role_staff'), 'value' => (string)($this->actor['name'] ?: $this->actor['id'])],
                ['label' => 'uid', 'value' => (string)$this->actor['id']],
            ];

            return $this->respond(Lang::t($this->locale, 'ui_role_staff'), [
                $this->block('facts', ['items' => $items]),
                $this->block('notice', ['tone' => 'info', 'text' => Lang::t($this->locale, 'ui_powered')]),
            ]);
        }

        return $this->denied(['name' => Intent::WHOAMI, 'params' => [], 'confidence' => 1.0]);
    }

    /**
     * @return array
     */
    private function notUnderstood(): array
    {
        $meta = [];
        $answer = $this->modelAnswer($meta);

        if (!is_null($answer)) {
            return $answer;
        }

        return $this->plain(Lang::t($this->locale, 'not_understood', [
            'examples' => Lang::t($this->locale, 'examples_' . $this->role),
        ]), 'info', [], $meta);
    }

    /**
     * Ask the optional model, but only here: the engine has already failed to
     * recognise the message and the FAQ has already said no. Commands,
     * searches, loans and every write keep their deterministic answers.
     *
     * Failures are silent to the visitor and visible to the operator: the
     * circuit breaker records the code and the page shows it.
     *
     * @param array $meta filled with what happened, for the conversation log
     * @return array|null
     */
    private function modelAnswer(array &$meta): ?array
    {
        if (trim($this->lastMessage) === '') {
            return null;
        }

        // One object decides whether the model is on: it merges the file the
        // staff page writes over the config block. Reading `enabled` from the
        // raw config first made the page switch a no-op.
        $llm = new Llm($this->config);
        $settings = $llm->settings();

        if (!$llm->enabled() || empty($settings['use_for_answers'])) {
            return null;
        }

        if (!$llm->configured() || !$llm->reachable()) {
            return null;
        }

        $perMinute = max(1, (int)($settings['max_calls_per_minute'] ?? 6));

        if (!$this->spendModelCall($perMinute)) {
            $meta['stage'] = 'llm-throttled';

            return null;
        }

        $perHour = max(1, (int)($settings['max_calls_per_hour'] ?? 60));

        if (!$this->spendModelCallPerHour($perHour)) {
            $meta['stage'] = 'llm-budget';

            return null;
        }

        $breaker = new LlmBreaker($this->logDir(), $this->config);

        if ($breaker->blocked()) {
            $meta['stage'] = 'llm-circuit';
            $meta['llm_error'] = $breaker->state()['last_error'];

            return null;
        }

        $asked = $this->lastMessage;
        $truncated = Str::length($asked) > self::PROMPT_MESSAGE_LIMIT;

        $result = $llm->chat(Llm::prompt($asked, $this->locale));

        if (empty($result['ok'])) {
            $code = (string)($result['error'] ?? 'UNKNOWN');
            $breaker->fail($code);
            $meta['stage'] = 'llm-error';
            $meta['llm_error'] = $code;

            return null;
        }

        $text = trim(preg_replace('/\s+/', ' ', (string)($result['text'] ?? '')));
        $text = Str::slice($text, 0, Llm::MAX_ANSWER);

        if ($text === '') {
            $breaker->fail('EMPTY_CHOICE');
            $meta['stage'] = 'llm-error';
            $meta['llm_error'] = 'EMPTY_CHOICE';

            return null;
        }

        $breaker->succeed();

        $meta['stage'] = 'llm';
        $meta['intent'] = 'llm.answer';
        $meta['llm'] = [
            'model' => (string)($result['model'] ?? ''),
            'ms' => (int)($result['ms'] ?? 0),
        ];

        // The provider reports tokens; the log keeps them so "how many did
        // this month cost" has an answer instead of an estimate.
        $usage = isset($result['usage']) && is_array($result['usage']) ? $result['usage'] : [];
        $prompt = (int)($usage['prompt_tokens'] ?? 0);
        $completion = (int)($usage['completion_tokens'] ?? 0);

        if ($prompt > 0 || $completion > 0) {
            $meta['llm']['usage'] = [
                'prompt_tokens' => $prompt,
                'completion_tokens' => $completion,
                'total_tokens' => (int)($usage['total_tokens'] ?? ($prompt + $completion)),
            ];
        }

        if ($truncated) {
            // A long question reached the model cut short; say so in the log
            // instead of silently answering a different question.
            $meta['llm']['truncated'] = true;
        }

        $blocks = [];

        // The visitor is told that this is an automatic answer, so a reply
        // about opening hours or fines is not mistaken for staff policy.
        if (!empty($this->config['llm']['label_replies'])) {
            $blocks[] = $this->block('notice', [
                'tone' => 'info',
                'text' => Lang::t($this->locale, 'llm_reply_notice'),
            ]);
        }

        // respond() still screens this text with the answer guard, exactly
        // like every other reply.
        return $this->plain($text, 'info', $blocks, $meta);
    }

    /**
     * One model call, counted where the surface keeps its counters.
     *
     * A browser has a session, so the per-minute bucket is a session bucket.
     * A webhook does not: writing to $_SESSION there creates a value that
     * dies with the request and limits nothing. Its sender store does.
     *
     * @param int $limit
     * @return bool
     */
    private function spendModelCall(int $limit): bool
    {
        if ($this->stateless) {
            $store = $this->channelStore();

            if (!is_null($store)) {
                return $store->allow($this->actorKey(), 'llm', $limit, 60);
            }
        }

        return RateLimit::hit(RateLimit::LLM, $limit, 60);
    }

    /**
     * A ceiling for the whole installation, not per visitor: 100 sessions
     * must not mean 100 times the bill. Shared by the web chat and every
     * channel, stored next to the log.
     *
     * @param int $limit calls per hour
     * @return bool
     */
    private function spendModelCallPerHour(int $limit): bool
    {
        $store = $this->channelStore();

        if (!is_null($store)) {
            return $store->allow('llm', 'global-hourly', $limit, 3600);
        }

        // Storage in the plugin's own directory: one file, however many
        // senders or browsers there are. A site without the channel block
        // enabled still gets the ceiling.
        $dir = $this->logDir();

        if (!LogStore::ensureDir($dir)) {
            return true;
        }

        $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'llm-budget.json';
        $handle = @fopen($path, 'c+b');

        if (!is_resource($handle)) {
            return true;
        }

        $allowed = true;

        if (@flock($handle, LOCK_EX)) {
            $raw = (string)stream_get_contents($handle);
            $state = json_decode($raw, true);
            $now = time();

            if (!is_array($state) || (int)($state['start'] ?? 0) > $now || ($now - (int)($state['start'] ?? 0)) >= 3600) {
                $state = ['start' => $now, 'count' => 0];
            }

            if ((int)($state['count'] ?? 0) >= $limit) {
                $allowed = false;
            } else {
                $state['count'] = (int)($state['count'] ?? 0) + 1;
            }

            @ftruncate($handle, 0);
            @rewind($handle);
            @fwrite($handle, (string)json_encode($state));
            @fflush($handle);
            @flock($handle, LOCK_UN);
        }

        @fclose($handle);

        return $allowed;
    }

    /**
     * The sender store for a stateless surface, created on first use.
     *
     * @return ChannelStore|null
     */
    private function channelStore(): ?ChannelStore
    {
        if (!is_null($this->channelStore)) {
            return $this->channelStore;
        }

        $channel = Channel::config($this->config);

        if (empty($channel['enabled'])) {
            return null;
        }

        $this->channelStore = new ChannelStore($channel);

        return $this->channelStore;
    }

    /**
     * Directory for the breaker state: next to the conversation log.
     *
     * @return string
     */
    private function logDir(): string
    {
        $dir = trim((string)($this->config['log']['dir'] ?? ''));

        return $dir !== '' ? $dir : LogStore::defaultDir();
    }

    /**
     * @param array $intent
     * @return array
     */
    private function denied(array $intent): array
    {
        $reason = Policy::denialReason($this->role, $intent['name']);
        $blocks = [];

        if ($reason === 'need_login') {
            $blocks[] = $this->loginLink();
        }

        return $this->plain(Lang::t($this->locale, $reason), $reason === 'need_login' ? 'info' : 'warn', $blocks);
    }

    // -----------------------------------------------------------------
    // FAQ
    // -----------------------------------------------------------------

    /**
     * Should this message be tried against the FAQ?
     *
     * Only when the rule table fell back to a catalogue search (confidence
     * 0.4) or found nothing at all. An explicit "cari …" (0.85) stays a
     * search, and every other intent keeps its own handler.
     *
     * @param array $intent
     * @return bool
     */
    private function faqApplies(array $intent): bool
    {
        $name = (string)($intent['name'] ?? Intent::NONE);

        if (!in_array($name, [Intent::BIBLIO_LIST, Intent::NONE], true)) {
            return false;
        }

        return (float)($intent['confidence'] ?? 1.0) < 0.8;
    }

    /**
     * @param array $faq
     * @return array
     */
    private function renderFaq(array $faq): array
    {
        $blocks = [];

        $alternatives = array_slice(
            (array)($faq['alternatives'] ?? []),
            0,
            max(0, (int)($faq['topics'] ?? 0))
        );

        if (!empty($alternatives)) {
            $blocks[] = $this->block('list', [
                'title' => Lang::t($this->locale, 'faq_other'),
                'items' => array_map(function ($entry) {
                    return ['title' => (string)($entry['question'] ?? '')];
                }, $alternatives),
            ]);
        }

        if (!empty($faq['link'])) {
            $blocks[] = $this->block('link', [
                'label' => Lang::t($this->locale, 'faq_more'),
                'href' => (string)$faq['link'],
            ]);
        }

        return $this->respond((string)($faq['answer'] ?? ''), $blocks, [
            'intent' => Intent::FAQ,
            'faq_id' => (string)($faq['id'] ?? ''),
        ]);
    }

    // -----------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------

    /**
     * @param string     $name
     * @param array      $params
     * @param array|null $intent
     * @return array
     */
    private function readFlow(string $name, array $params, ?array $intent = null): array
    {
        $missing = $this->missingParameter($name, $params);

        if (!is_null($missing)) {
            return $this->plain(Lang::t($this->locale, $missing), 'info');
        }

        $result = $this->runIntent($name, $params, false);

        if (!$result['ok']) {
            return $this->failure($result['error']);
        }

        return $this->renderRead($name, $result['data'], $params, $intent);
    }

    /**
     * @param string $name
     * @param array  $params
     * @return string|null language key of the question to ask
     */
    private function missingParameter(string $name, array $params)
    {
        switch ($name) {
            case Intent::BIBLIO_GET:
                return empty($params['id']) ? 'ask_biblio' : null;

            case Intent::ITEM_GET:
                return empty($params['code']) ? 'ask_item' : null;

            case Intent::MEMBER_GET:
                return empty($params['member']) ? 'ask_member' : null;
        }

        return null;
    }

    /**
     * @param string     $name
     * @param array      $data
     * @param array      $params
     * @param array|null $intent
     * @return array
     */
    private function renderRead(string $name, array $data, array $params, ?array $intent = null): array
    {
        $meta = [
            'intent' => $name,
            'confidence' => $intent['confidence'] ?? 1.0,
        ];

        if ((bool)($this->config['log_queries'] ?? false) && isset($params['q'])) {
            $meta['query'] = (string)$params['q'];
        }

        switch ($name) {
            case Intent::BIBLIO_LIST:
                return $this->renderBiblioList($data, $params, $meta);

            case Intent::BIBLIO_GET:
                return $this->renderBiblioDetail($data, $meta);

            case Intent::ITEM_GET:
                return $this->renderItem($data, $meta);

            case Intent::LOAN_LIST:
            case Intent::MY_LOANS:
                return $this->renderLoans($data, $name === Intent::MY_LOANS, $meta);

            case Intent::MEMBER_GET:
            case Intent::MY_PROFILE:
                return $this->renderMember($data, $meta);

            case Intent::REPORT_SUMMARY:
                return $this->renderReport($data, $meta);

            case Intent::DOCTOR:
                return $this->renderDoctor($data, $meta);
        }

        return $this->respond(Lang::t($this->locale, 'help'), []);
    }

    /**
     * @param array $data
     * @param array $params
     * @param array $meta
     * @return array
     */
    private function renderBiblioList(array $data, array $params, array $meta): array
    {
        $rows = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
        $query = trim((string)($params['q'] ?? ''));
        $stage = (string)($data['stage'] ?? 'exact');
        $sort = (string)($data['sort'] ?? ($params['sort'] ?? 'relevance'));

        if (empty($rows)) {
            // A search the rule table only guessed at, with nothing and no
            // "did you mean" to show, is the same dead end as an unrecognised
            // message. An explicit search (confidence 0.85) stays a search.
            if ((float)($meta['confidence'] ?? 1.0) <= 0.45 && empty($data['suggestions'])) {
                $llmMeta = [];
                $model = $this->modelAnswer($llmMeta);

                if (!is_null($model)) {
                    return $model;
                }

                $meta = array_merge($meta, $llmMeta);
            }

            return $this->respond(
                Lang::t($this->locale, 'no_results', ['query' => $query === '' ? '-' : $query]),
                [
                    $this->block('notice', ['tone' => 'info', 'text' => Lang::t($this->locale, 'search_tips')]),
                    $this->block('notice', ['tone' => 'info', 'text' => Lang::t($this->locale, 'examples_' . $this->role)]),
                ],
                $meta
            );
        }

        if ($stage === 'suggestion') {
            return $this->renderSuggestions($rows, (array)($data['suggestions'] ?? []), $query, $meta);
        }

        $items = [];
        foreach ($rows as $row) {
            $metaLine = array_filter([
                (string)($row['authors'] ?? ''),
                (string)($row['publish_year'] ?? ''),
                (string)($row['call_number'] ?? ''),
            ], function ($value) {
                return trim($value) !== '';
            });

            if ($sort === 'popular' && (int)($row['popularity'] ?? 0) > 0) {
                $metaLine[] = Lang::t($this->locale, 'label_borrowed', ['count' => (int)$row['popularity']]);
            }

            $available = (int)($row['available_count'] ?? 0);
            $total = (int)($row['item_count'] ?? 0);

            $items[] = [
                'title' => (string)($row['title'] ?? '-'),
                'meta' => implode(' · ', $metaLine),
                'badge' => $available . '/' . $total . ' ' . Lang::t($this->locale, 'label_available'),
                'tone' => $available > 0 ? 'ok' : 'muted',
                'href' => $this->opacBiblioLink((int)($row['biblio_id'] ?? 0)),
            ];
        }

        $blocks = [];

        // The exact stage found nothing and the shorter-token stage rescued
        // the query: say so, otherwise the list looks like a lucky guess.
        if ($stage === 'prefix') {
            $blocks[] = $this->block('notice', [
                'tone' => 'info',
                'text' => Lang::t($this->locale, 'search_approximate', ['query' => $query === '' ? '-' : $query]),
            ]);
        }

        $blocks[] = ['type' => 'list', 'items' => $items];

        $offset = (int)($data['offset'] ?? $params['offset'] ?? 0);
        $pageTotal = (int)($data['total'] ?? count($rows));
        $this->rememberPage($rows, $offset, $pageTotal, $query, $sort);

        // "5 of 39": a visitor who cannot see that there are more, never asks
        // for more. The chip carries the same message the CLI uses.
        $more = ($offset + count($rows)) < $pageTotal;

        if ($more) {
            $blocks[] = ['type' => 'notice', 'tone' => 'info', 'text' => Lang::t($this->locale, 'follow_more_hint')];
            $meta['more'] = [
                'offset' => $offset + count($rows),
                'total' => $pageTotal,
                'label' => Lang::t($this->locale, 'follow_more_label'),
            ];
        }

        if ($query === '') {
            $text = Lang::t($this->locale, $sort === 'popular' ? 'biblio_header_popular' : 'biblio_header_empty');
        } else {
            $text = Lang::t($this->locale, 'biblio_header', [
                'count' => (int)($data['count'] ?? count($rows)),
                'total' => (int)($data['total'] ?? count($rows)),
                'query' => $query,
            ]);
        }

        if ($query !== '') {
            if ($sort === 'popular') {
                $text .= ' ' . Lang::t($this->locale, 'search_sorted_popular');
            } elseif ($sort === 'newest') {
                $text .= ' ' . Lang::t($this->locale, 'search_sorted_newest');
            }
        }

        $response = $this->respond($text, $blocks, $meta);

        if ($more) {
            // chips are plain strings on the wire; the label is the message.
            $response['suggestions'][] = Lang::t($this->locale, 'follow_more_label');
        }

        return $response;
    }

    /**
     * "Did you mean …": a typo produced no exact or prefix match, so the
     * service returned the closest titles instead of a dead end.
     *
     * @param array  $rows
     * @param array  $suggestions
     * @param string $query
     * @param array  $meta
     * @return array
     */
    private function renderSuggestions(array $rows, array $suggestions, string $query, array $meta): array
    {
        $scores = [];
        foreach ($suggestions as $suggestion) {
            $scores[(int)($suggestion['biblio_id'] ?? 0)] = (float)($suggestion['similarity'] ?? 0);
        }

        $items = [];
        foreach ($rows as $row) {
            $id = (int)($row['biblio_id'] ?? 0);
            $score = (int)round(($scores[$id] ?? 0) * 100);

            $items[] = [
                'title' => (string)($row['title'] ?? '-'),
                'meta' => trim(implode(' · ', array_filter([
                    (string)($row['authors'] ?? ''),
                    (string)($row['publish_year'] ?? ''),
                ]))),
                'badge' => $score . '%',
                'tone' => $score >= 80 ? 'ok' : 'info',
                'href' => $this->opacBiblioLink($id),
            ];
        }

        return $this->respond(
            Lang::t($this->locale, 'search_did_you_mean', ['query' => $query === '' ? '-' : $query]),
            [
                ['type' => 'list', 'items' => $items],
                $this->block('notice', ['tone' => 'info', 'text' => Lang::t($this->locale, 'search_retry')]),
            ],
            $meta
        );
    }

    /**
     * @param array $data
     * @param array $meta
     * @return array
     */
    private function renderBiblioDetail(array $data, array $meta): array
    {
        $biblio = isset($data['biblio']) && is_array($data['biblio']) ? $data['biblio'] : [];
        $authors = [];
        foreach ((array)($data['authors'] ?? []) as $author) {
            if (!empty($author['author_name'])) {
                $authors[] = (string)$author['author_name'];
            }
        }

        $facts = [
            ['label' => Lang::t($this->locale, 'label_title'), 'value' => (string)($biblio['title'] ?? '-')],
            ['label' => Lang::t($this->locale, 'label_author'), 'value' => implode(', ', $authors)],
            ['label' => Lang::t($this->locale, 'label_call_number'), 'value' => (string)($biblio['call_number'] ?? '-')],
            ['label' => Lang::t($this->locale, 'label_isbn'), 'value' => (string)($biblio['isbn_issn'] ?? '-')],
        ];

        $publisher = trim(implode(' · ', array_filter([
            (string)($biblio['publisher_name'] ?? ''),
            (string)($biblio['publish_year'] ?? ''),
        ])));

        if ($publisher !== '') {
            $facts[] = ['label' => Lang::t($this->locale, 'label_year'), 'value' => $publisher];
        }

        $items = [];
        foreach ((array)($data['items'] ?? []) as $copy) {
            $loanable = !empty($copy['loanable']);
            $items[] = [
                'title' => (string)($copy['item_code'] ?? '-'),
                'meta' => trim(implode(' · ', array_filter([
                    (string)($copy['call_number'] ?? ''),
                    (string)($copy['location_name'] ?? ''),
                    (string)($copy['item_status_name'] ?? ''),
                ]))),
                'badge' => Lang::t($this->locale, $loanable ? 'item_available' : 'item_on_loan'),
                'tone' => $loanable ? 'ok' : 'warn',
            ];
        }

        $blocks = [$this->block('facts', ['items' => $facts])];

        if (!empty($items)) {
            $blocks[] = ['type' => 'list', 'title' => Lang::t($this->locale, 'label_items'), 'items' => $items];
        }

        return $this->respond(
            Lang::t($this->locale, 'biblio_detail', ['id' => (int)($biblio['biblio_id'] ?? 0)]),
            $blocks,
            $meta
        );
    }

    /**
     * @param array $data
     * @param array $meta
     * @return array
     */
    private function renderItem(array $data, array $meta): array
    {
        $item = isset($data['item']) && is_array($data['item']) ? $data['item'] : [];
        $loan = is_array($data['active_loan'] ?? null) ? $data['active_loan'] : null;

        $facts = [
            ['label' => Lang::t($this->locale, 'label_title'), 'value' => (string)($item['title'] ?? '-')],
            ['label' => Lang::t($this->locale, 'label_call_number'), 'value' => (string)($item['call_number'] ?? '-')],
            ['label' => 'item', 'value' => (string)($item['item_code'] ?? '-')],
        ];

        if (!empty($item['item_status_name'])) {
            $facts[] = ['label' => Lang::t($this->locale, 'label_status'), 'value' => (string)$item['item_status_name']];
        }

        $blocks = [$this->block('facts', ['items' => $facts])];

        if (!empty($item['loanable'])) {
            $blocks[] = $this->block('notice', [
                'tone' => 'success',
                'text' => Lang::t($this->locale, 'item_available'),
            ]);
        } elseif ($loan) {
            $text = Lang::t($this->locale, 'item_on_loan', ['due' => $this->date($loan['due_date'] ?? '')]);
            if ($this->role === Policy::STAFF && !empty($loan['member_name'])) {
                $text .= ' · ' . $loan['member_name'];
            }
            $blocks[] = $this->block('notice', ['tone' => 'warn', 'text' => $text]);
        } else {
            $blocks[] = $this->block('notice', [
                'tone' => 'warn',
                'text' => Lang::t($this->locale, 'item_not_loanable'),
            ]);
        }

        return $this->respond(
            Lang::t($this->locale, 'item_header', ['code' => (string)($item['item_code'] ?? '')]),
            $blocks,
            $meta
        );
    }

    /**
     * @param array $data
     * @param bool  $self
     * @param array $meta
     * @return array
     */
    private function renderLoans(array $data, bool $self, array $meta): array
    {
        $rows = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
        $total = (int)($data['total'] ?? count($rows));

        if ($total === 0) {
            return $this->respond(Lang::t($this->locale, 'loans_empty'), [], $meta);
        }

        $items = [];
        foreach ($rows as $row) {
            $badge = '';
            $tone = 'muted';
            $days = (int)($row['overdue_days'] ?? 0);

            if ($days > 0) {
                $badge = Lang::t($this->locale, 'loans_overdue_badge', ['days' => $days]);
                $tone = 'warn';
            } else {
                $badge = Lang::t($this->locale, 'label_due') . ' ' . $this->date($row['due_date'] ?? '');
                $tone = 'ok';
            }

            $metaLine = array_filter([
                (string)($row['item_code'] ?? ''),
                !$self && !empty($row['member_name']) ? (string)$row['member_name'] : '',
                (string)($row['loan_date'] ?? '') !== '' ? Lang::t($this->locale, 'label_loan_date') . ' ' . $this->date($row['loan_date']) : '',
            ], function ($value) {
                return trim($value) !== '';
            });

            $items[] = [
                'title' => (string)($row['title'] ?? $row['item_code'] ?? '-'),
                'meta' => implode(' · ', $metaLine),
                'badge' => $badge,
                'tone' => $tone,
            ];
        }

        $status = (string)($data['status'] ?? 'active');
        $headerKey = $status === 'overdue'
            ? 'loans_overdue_header'
            : ($status === 'returned' ? 'loans_returned_header' : 'loans_header');

        return $this->respond(
            Lang::t($this->locale, $headerKey, ['count' => $total]),
            [['type' => 'list', 'items' => $items]],
            $meta
        );
    }

    /**
     * @param array $data
     * @param array $meta
     * @return array
     */
    private function renderMember(array $data, array $meta): array
    {
        $member = isset($data['member']) && is_array($data['member']) ? $data['member'] : [];
        $summary = isset($data['summary']) && is_array($data['summary']) ? $data['summary'] : [];

        $facts = [
            ['label' => Lang::t($this->locale, 'label_member'), 'value' => (string)($member['member_name'] ?? $member['member_id'] ?? '-')],
            ['label' => 'ID', 'value' => (string)($member['member_id'] ?? '-')],
            ['label' => Lang::t($this->locale, 'label_type'), 'value' => (string)($member['member_type_name'] ?? '-')],
            ['label' => Lang::t($this->locale, 'label_expiry'), 'value' => $this->date($member['expire_date'] ?? '')],
            ['label' => Lang::t($this->locale, 'label_active_loans'), 'value' => (string)(int)($summary['active_loans'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_overdue_loans'), 'value' => (string)(int)($summary['overdue_loans'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_fines'), 'value' => $this->money((int)($summary['outstanding_fines'] ?? 0))],
        ];

        $blocks = [$this->block('facts', ['items' => $facts])];

        if (!empty($member['is_expired'])) {
            $blocks[] = $this->block('notice', ['tone' => 'warn', 'text' => 'membership expired']);
        } elseif (!empty($member['is_pending'])) {
            $blocks[] = $this->block('notice', ['tone' => 'warn', 'text' => 'membership pending']);
        }

        if (!empty($data['loans'])) {
            $loans = $this->renderLoans(['items' => $data['loans'], 'total' => count($data['loans'])], true, $meta);
            if (!empty($loans['reply']['blocks'])) {
                foreach ($loans['reply']['blocks'] as $block) {
                    $blocks[] = $block;
                }
            }
        }

        return $this->respond(
            Lang::t($this->locale, 'member_header', ['id' => (string)($member['member_id'] ?? '')]),
            $blocks,
            $meta
        );
    }

    /**
     * @param array $data
     * @param array $meta
     * @return array
     */
    private function renderReport(array $data, array $meta): array
    {
        $summary = isset($data['summary']) && is_array($data['summary']) ? $data['summary'] : [];
        $collection = (array)($summary['collection'] ?? []);
        $members = (array)($summary['members'] ?? []);
        $circulation = (array)($summary['circulation'] ?? []);
        $fines = (array)($summary['fines'] ?? []);

        $facts = [
            ['label' => Lang::t($this->locale, 'label_items_total'), 'value' => $this->number($collection['items'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_available_total'), 'value' => $this->number($collection['items_available'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_members_total'), 'value' => $this->number($members['total'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_loans_today'), 'value' => $this->number($circulation['loans_today'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_returns_today'), 'value' => $this->number($circulation['returns_today'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_overdue_total'), 'value' => $this->number($circulation['overdue'] ?? 0)],
            ['label' => Lang::t($this->locale, 'label_fines'), 'value' => $this->money((int)($fines['outstanding'] ?? 0))],
        ];

        return $this->respond(
            Lang::t($this->locale, 'report_header'),
            [$this->block('facts', ['items' => $facts])],
            $meta
        );
    }

    /**
     * @param array $data
     * @param array $meta
     * @return array
     */
    private function renderDoctor(array $data, array $meta): array
    {
        $instance = (array)($data['instance'] ?? []);
        $gates = (array)($data['gates'] ?? []);

        $facts = [
            ['label' => 'SLiMS', 'value' => (string)($instance['slims_version'] ?? '-')],
            ['label' => 'PHP', 'value' => (string)($instance['php_version'] ?? '-')],
            ['label' => 'DB', 'value' => (string)($instance['database'] ?? '-')],
            ['label' => Lang::t($this->locale, 'label_gate_write'), 'value' => !empty($gates['write_enabled']) ? 'on' : 'off'],
            ['label' => Lang::t($this->locale, 'label_gate_bulk'), 'value' => !empty($gates['bulk_enabled']) ? 'on' : 'off'],
        ];

        $checks = [];
        foreach ((array)($data['checks'] ?? []) as $check) {
            $checks[] = [
                'title' => (string)($check['name'] ?? '-'),
                'meta' => (string)($check['detail'] ?? ''),
                'badge' => !empty($check['ok']) ? 'ok' : 'check',
                'tone' => !empty($check['ok']) ? 'ok' : 'warn',
            ];
        }

        $blocks = [$this->block('facts', ['items' => $facts])];
        if (!empty($checks)) {
            $blocks[] = ['type' => 'list', 'items' => $checks];
        }

        return $this->respond(Lang::t($this->locale, 'doctor_header'), $blocks, $meta);
    }

    // -----------------------------------------------------------------
    // Writes (always two steps)
    // -----------------------------------------------------------------

    /**
     * @param string $name
     * @param array  $params
     * @return array
     */
    private function writeFlow(string $name, array $params): array
    {
        $missing = $this->missingWriteParameter($name, $params);

        if (!is_null($missing)) {
            return $this->plain(Lang::t($this->locale, $missing), 'info');
        }

        if ($name === Intent::MY_EXTEND) {
            $ownership = $this->assertOwnLoan($params);

            if (!is_null($ownership)) {
                return $this->plain(Lang::t($this->locale, $ownership), 'warn');
            }
        }

        $plan = $this->runIntent($name, $params, false);

        if (!$plan['ok']) {
            return $this->failure($plan['error']);
        }

        $blocks = $this->planBlocks($name, $plan['data']);
        $gateOpen = Policy::writeAllowed($this->role, $name, $this->config);

        if (!$gateOpen) {
            $key = $name === Intent::MY_EXTEND ? 'ui_member_write_off' : 'write_disabled';
            $blocks[] = $this->block('notice', ['tone' => 'info', 'text' => Lang::t($this->locale, $key)]);

            return $this->respond(Lang::t($this->locale, 'preview_header'), $blocks, [
                'intent' => $name,
                'confidence' => 1.0,
            ]);
        }

        $action = [
            'intent' => $name,
            'params' => $params,
            'role' => $this->role,
            'actor' => $this->actorKey(),
        ];

        $blocks[] = $this->block('notice', [
            'tone' => 'warn',
            'text' => Lang::t($this->locale, 'preview_hint', ['ttl' => $this->ttl]),
        ]);

        $intentMeta = [
            'intent' => $name,
            'confidence' => 1.0,
        ];

        // A browser gets a signed token; a messaging channel gets the raw
        // action and stores it server-side (it has no cookie to bind to).
        if ($this->stateless) {
            return $this->respond(Lang::t($this->locale, 'preview_header'), $blocks, $intentMeta, [
                'action' => $action,
                'intent' => $name,
                'expires_in' => $this->ttl,
            ]);
        }

        return $this->respond(Lang::t($this->locale, 'preview_header'), $blocks, $intentMeta, [
            'token' => Confirm::issue($action, $this->ttl),
            'intent' => $name,
            'expires_in' => $this->ttl,
        ]);
    }

    /**
     * @param string $name
     * @param array  $params
     * @return string|null
     */
    private function missingWriteParameter(string $name, array $params)
    {
        switch ($name) {
            case Intent::LOAN_CHECKOUT:
                if (empty($params['member']) && empty($params['items'])) {
                    return 'ask_items_and_member';
                }

                return empty($params['member']) ? 'ask_member' : (empty($params['items']) ? 'ask_item' : null);

            case Intent::LOAN_CHECKIN:
                return empty($params['loan_id']) && empty($params['item_code']) ? 'ask_loan' : null;

            case Intent::LOAN_EXTEND:
            case Intent::MY_EXTEND:
                return empty($params['loan_id']) && empty($params['item_code']) ? 'ask_loan' : null;
        }

        return null;
    }

    /**
     * A member may only renew a loan of their own account.
     *
     * @param array $params
     * @return string|null language key when refused
     */
    private function assertOwnLoan(array $params)
    {
        $memberId = (string)$this->actor['member_id'];

        if ($memberId === '') {
            return 'need_login';
        }

        $result = $this->runIntent(Intent::MY_LOANS, ['status' => 'all', 'member' => $memberId, 'limit' => 20], false);

        if (!$result['ok']) {
            return 'error_generic';
        }

        $loanId = (int)($params['loan_id'] ?? 0);
        $itemCode = strtoupper(trim((string)($params['item_code'] ?? '')));

        foreach ((array)($result['data']['items'] ?? []) as $loan) {
            $matches = $loanId > 0
                ? (int)$loan['loan_id'] === $loanId
                : strtoupper((string)$loan['item_code']) === $itemCode;

            if ($matches) {
                return null;
            }
        }

        return 'member_not_self';
    }

    /**
     * @param string $token
     * @return array
     */
    private function handleConfirm(string $token): array
    {
        $outcome = Confirm::consume($token);

        if (!$outcome['valid']) {
            $key = $outcome['reason'] === 'expired' ? 'confirm_expired' : 'confirm_invalid';

            return $this->plain(Lang::t($this->locale, $key), 'warn');
        }

        $action = (array)$outcome['payload']['action'];

        if (($action['role'] ?? '') !== $this->role || (string)($action['actor'] ?? '') !== $this->actorKey()) {
            return $this->plain(Lang::t($this->locale, 'confirm_invalid'), 'warn');
        }

        return $this->commitWrite([
            'name' => (string)($action['intent'] ?? ''),
            'params' => (array)($action['params'] ?? []),
        ]);
    }

    /**
     * Execute a write that has already been previewed.
     *
     * The browser reaches this through a confirmed token; the console
     * command reaches it with `--commit`, where the flag itself is the
     * confirmation. Gates are re-checked either way.
     *
     * @param array $intent name + params
     * @return array
     */
    public function commitWrite(array $intent): array
    {
        $name = (string)($intent['name'] ?? '');
        $params = (array)($intent['params'] ?? []);

        if (!Policy::allows($this->role, $name) || !Policy::writeAllowed($this->role, $name, $this->config)) {
            return $this->plain(Lang::t($this->locale, 'write_disabled'), 'warn');
        }

        if (!RateLimit::hit(RateLimit::WRITES, (int)($this->config['max_writes_per_hour'] ?? 5), 3600)) {
            return $this->plain(Lang::t($this->locale, 'rate_limited'), 'warn');
        }

        if ($name === Intent::MY_EXTEND) {
            $ownership = $this->assertOwnLoan($params);

            if (!is_null($ownership)) {
                return $this->plain(Lang::t($this->locale, $ownership), 'warn');
            }
        }

        $result = $this->runIntent($name, $params, true);

        if (!$result['ok']) {
            return $this->failure($result['error']);
        }

        $blocks = $this->planBlocks($name, $result['data']);
        $blocks[] = $this->block('notice', [
            'tone' => 'success',
            'text' => Lang::t($this->locale, 'committed'),
        ]);

        return $this->respond(Lang::t($this->locale, 'committed'), $blocks, [
            'intent' => $name,
            'confidence' => 1.0,
        ], ['committed' => true]);
    }

    /**
     * @param string $name
     * @param array  $data
     * @return array
     */
    private function planBlocks(string $name, array $data): array
    {
        $blocks = [];

        if ($name === Intent::LOAN_CHECKOUT) {
            $facts = [
                ['label' => Lang::t($this->locale, 'label_member'), 'value' => (string)($data['member_id'] ?? '-') . ' · ' . (string)($data['member_name'] ?? '')],
            ];

            $items = [];
            foreach ((array)($data['items'] ?? []) as $entry) {
                $items[] = [
                    'title' => (string)($entry['title'] ?? $entry['item_code'] ?? '-'),
                    'meta' => (string)($entry['item_code'] ?? '') . (!empty($entry['due_date']) ? ' · ' . Lang::t($this->locale, 'label_due') . ' ' . $this->date($entry['due_date']) : ''),
                    'badge' => (string)($entry['status'] ?? ''),
                    'tone' => !empty($entry['ready']) ? 'ok' : 'warn',
                ];
            }

            $blocks[] = $this->block('facts', ['items' => $facts]);
            if (!empty($items)) {
                $blocks[] = ['type' => 'list', 'items' => $items];
            }
            if (empty($data['ready'])) {
                $blocks[] = $this->block('notice', ['tone' => 'warn', 'text' => 'one or more items cannot be loaned; nothing will be written']);
            }
        } elseif ($name === Intent::LOAN_CHECKIN) {
            $plan = (array)($data['plan'] ?? []);
            $blocks[] = $this->block('facts', ['items' => [
                ['label' => Lang::t($this->locale, 'label_loan_id'), 'value' => '#' . (int)($plan['loan_id'] ?? 0)],
                ['label' => Lang::t($this->locale, 'label_title'), 'value' => (string)($plan['title'] ?? '-')],
                ['label' => 'item', 'value' => (string)($plan['item_code'] ?? '-')],
                ['label' => Lang::t($this->locale, 'label_due'), 'value' => $this->date($plan['due_date'] ?? '')],
                ['label' => Lang::t($this->locale, 'label_overdue_loans'), 'value' => (string)(int)($plan['overdue_days'] ?? 0)],
                ['label' => Lang::t($this->locale, 'label_fines'), 'value' => $this->money((int)($plan['fine_amount'] ?? 0))],
            ]]);
        } elseif ($name === Intent::LOAN_EXTEND || $name === Intent::MY_EXTEND) {
            $plan = (array)($data['plan'] ?? []);
            $blocks[] = $this->block('facts', ['items' => [
                ['label' => Lang::t($this->locale, 'label_loan_id'), 'value' => '#' . (int)($plan['loan_id'] ?? 0)],
                ['label' => Lang::t($this->locale, 'label_title'), 'value' => (string)($plan['title'] ?? '-')],
                ['label' => 'item', 'value' => (string)($plan['item_code'] ?? '-')],
                ['label' => Lang::t($this->locale, 'label_due'), 'value' => $this->date($plan['current_due_date'] ?? '') . ' → ' . $this->date($plan['projected_due_date'] ?? '')],
                ['label' => Lang::t($this->locale, 'label_renewed'), 'value' => (int)($plan['renewed'] ?? 0) . '/' . (int)($plan['reborrow_limit'] ?? 0)],
            ]]);

            if (empty($plan['renewable'])) {
                $messages = [];
                foreach ((array)($plan['blocked'] ?? []) as $blocked) {
                    $messages[] = (string)($blocked['message'] ?? '');
                }
                $blocks[] = $this->block('notice', [
                    'tone' => 'warn',
                    'text' => implode(' ', array_filter($messages)),
                ]);
            }
        }

        return $blocks;
    }

    // -----------------------------------------------------------------
    // Service access
    // -----------------------------------------------------------------

    /**
     * @return object
     */
    private function service()
    {
        if (is_null($this->service)) {
            $class = self::serviceClass();
            $this->service = $class::instance();
        }

        if (method_exists($this->service, 'actingAs')) {
            if ($this->role === Policy::MEMBER) {
                $this->service->actingAs('member', (string)$this->actor['member_id'], (string)$this->actor['name']);
            } else {
                $this->service->actingAs('staff', (string)($this->actor['id'] ?: '0'), (string)$this->actor['name']);
            }
        }

        return $this->service;
    }

    /**
     * @param string $name
     * @param array  $params
     * @param bool   $commit
     * @return array{ok:bool,data?:array,error?:array}
     */
    /**
     * Answer a pointer into the previous reply.
     *
     * There is no new query: either a row already on screen is opened by id,
     * or the same catalogue query is asked for the next page. The memory is
     * per Engine instance (one HTTP request, one channel message); the caller
     * that wants it across requests passes the array back in — see
     * `context()`. Ids only, so nothing here needs masking.
     *
     * @param array $params pick|more|page
     * @return array
     */
    private function followUp(array $params): array
    {
        $memory = $this->followUp;

        if (empty($memory) || empty($memory['ids'])) {
            return $this->plain(Lang::t($this->locale, 'follow_nothing'), 'info');
        }

        $ids = array_values(array_map('intval', (array)$memory['ids']));
        $count = count($ids);

        if (!empty($params['more'])) {
            $offset = (int)($memory['offset'] ?? 0) + $count;

            if ($offset >= (int)($memory['total'] ?? 0)) {
                return $this->plain(Lang::t($this->locale, 'follow_no_more'), 'info', [], [
                    'intent' => Intent::FOLLOW_UP,
                    'stage' => 'follow-exhausted',
                ]);
            }

            if (isset($params['page'])) {
                $offset = max(0, (int)$params['page']) * max(1, $count);
            }

            return $this->cataloguePage($offset);
        }

        $pick = (int)($params['pick'] ?? 0);

        if ($pick < 1 || $pick > $count) {
            return $this->plain(Lang::t($this->locale, 'follow_out_of_range', [
                'count' => $count,
            ]), 'info', [], [
                'intent' => Intent::FOLLOW_UP,
                'stage' => 'follow-out-of-range',
            ]);
        }

        $id = $ids[$pick - 1];

        try {
            $service = $this->service();
            $data = $service->biblioGet($id);
        } catch (\Throwable $error) {
            return $this->plain(Lang::t($this->locale, 'error_generic'), 'warn', [], [
                'intent' => Intent::FOLLOW_UP,
                'stage' => 'follow-error',
            ]);
        }

        // The list said "3 of 4 available"; the detail is the same record,
        // and the memory stays put so "lihat lainnya" still works afterwards.
        return $this->renderBiblioDetail($data, [
            'intent' => Intent::FOLLOW_UP,
            'stage' => 'follow-pick',
            'confidence' => 0.9,
        ]);
    }

    /**
     * The same catalogue query as last time, one page further on.
     *
     * @param int $offset
     * @return array
     */
    private function cataloguePage(int $offset): array
    {
        $memory = $this->followUp;
        $query = (string)($memory['q'] ?? '');
        $sort = (string)($memory['sort'] ?? 'relevance');

        try {
            $service = $this->service();
            $data = $service->biblioList(
                $query,
                self::PAGE_SIZE,
                max(0, $offset),
                $sort,
                $this->role === Policy::STAFF
            );
        } catch (\Throwable $error) {
            return $this->plain(Lang::t($this->locale, 'error_generic'), 'warn', [], [
                'intent' => Intent::FOLLOW_UP,
                'stage' => 'follow-error',
            ]);
        }

        return $this->renderBiblioList($data, ['q' => $query, 'sort' => $sort], [
            'intent' => Intent::FOLLOW_UP,
            'stage' => 'follow-more',
            'confidence' => 0.85,
        ]);
    }

    /**
     * Remember what is on screen now, so "yang kedua" and "lihat lainnya"
     * have something to point at.
     *
     * The search string is kept because "show more" has to re-run the same
     * query (see docs/plans/chatbot-cli-completeness.md C2); it is cut to
     * 120 characters and lives for 15 minutes next to the pending action,
     * in the same deny-all directory. No member id, no role, no answer text.
     *
     * @param array $rows
     * @param int   $offset
     * @param int   $total
     * @param string $query
     * @param string $sort
     * @return void
     */
    private function rememberPage(array $rows, int $offset, int $total, string $query = '', string $sort = 'relevance')
    {
        $ids = [];

        foreach ($rows as $row) {
            $id = (int)($row['biblio_id'] ?? 0);

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $this->followUp = [
            'intent' => Intent::BIBLIO_LIST,
            'ids' => $ids,
            'offset' => max(0, $offset),
            'total' => max(count($ids), $total),
            'q' => Str::slice($query, 0, 120),
            'sort' => $sort,
        ];
    }

    private function runIntent(string $name, array $params, bool $commit): array
    {
        try {
            $service = $this->service();
            $limit = (int)($params['limit'] ?? 5);

            switch ($name) {
                case Intent::BIBLIO_LIST:
                    $search = isset($this->config['search']) && is_array($this->config['search'])
                        ? $this->config['search']
                        : [];

                    $data = $service->biblioList(
                        (string)($params['q'] ?? ''),
                        $limit,
                        0,
                        (string)($params['sort'] ?? ($search['sort'] ?? 'relevance')),
                        $this->role === Policy::STAFF,
                        $search
                    );
                    break;

                case Intent::BIBLIO_GET:
                    $data = $service->biblioGet((int)($params['id'] ?? 0));
                    break;

                case Intent::ITEM_GET:
                    $data = $service->itemGet((string)($params['code'] ?? ''));
                    break;

                case Intent::LOAN_LIST:
                    $data = $service->loanList((string)($params['status'] ?? 'active'), (string)($params['member'] ?? ''), $limit);
                    break;

                case Intent::MEMBER_GET:
                    $data = $service->memberGet((string)($params['member'] ?? ''), true);
                    break;

                case Intent::MY_LOANS:
                    $data = $service->loanList((string)($params['status'] ?? 'active'), (string)$this->actor['member_id'], $limit);
                    break;

                case Intent::MY_PROFILE:
                    $data = $service->memberGet((string)$this->actor['member_id'], false);
                    break;

                case Intent::REPORT_SUMMARY:
                    $data = $service->reportSummary();
                    break;

                case Intent::DOCTOR:
                    $data = $service->doctor();
                    break;

                case Intent::LOAN_CHECKOUT:
                    $data = $service->loanCheckout((string)($params['member'] ?? ''), (array)($params['items'] ?? []), $commit);
                    break;

                case Intent::LOAN_CHECKIN:
                    $data = $service->loanCheckin(
                        !empty($params['loan_id']) ? (int)$params['loan_id'] : null,
                        !empty($params['item_code']) ? (string)$params['item_code'] : null,
                        $commit
                    );
                    break;

                case Intent::LOAN_EXTEND:
                case Intent::MY_EXTEND:
                    $data = $service->loanExtend(
                        !empty($params['loan_id']) ? (int)$params['loan_id'] : null,
                        $commit,
                        !empty($params['item_code']) ? (string)$params['item_code'] : null
                    );
                    break;

                default:
                    throw new \RuntimeException('Unsupported intent: ' . $name);
            }

            return ['ok' => true, 'data' => $data];
        } catch (\Throwable $error) {
            $code = 'UNEXPECTED_ERROR';

            if (class_exists('Commands\\Support\\CliAnythingException') && $error instanceof \Commands\Support\CliAnythingException) {
                $code = $error->errorCode();
            }

            return [
                'ok' => false,
                'error' => [
                    'code' => $code,
                    'message' => $error->getMessage(),
                ],
            ];
        }
    }

    // -----------------------------------------------------------------
    // Reply construction
    // -----------------------------------------------------------------

    /**
     * @param string $text
     * @param array  $blocks
     * @param array  $meta
     * @param array  $extra
     * @return array
     */
    private function respond(string $text, array $blocks = [], array $meta = [], array $extra = []): array
    {
        if (empty($meta['guard']) && Guard::enabled($this->config)) {
            $rule = Guard::answer($this->visibleText($text, $blocks), $this->config);

            if (!is_null($rule)) {
                return $this->hiddenAnswer($rule);
            }
        }

        $response = [
            'ok' => true,
            'schema' => $this->schema(),
            'role' => $this->role,
            'locale' => $this->locale,
            'reply' => [
                'text' => $text,
                'blocks' => array_values($blocks),
            ],
            'suggestions' => Intent::chips($this->role, $this->locale),
            'pending' => null,
            'meta' => array_merge([
                'writes_enabled' => Policy::writeAllowed($this->role, $this->role === Policy::MEMBER ? Intent::MY_EXTEND : Intent::LOAN_CHECKOUT, $this->config),
                'confirm_ttl' => $this->ttl,
            ], $meta),
        ];

        if (!empty($extra['token']) || !empty($extra['action'])) {
            $response['pending'] = [
                'intent' => (string)($extra['intent'] ?? ''),
                'expires_in' => (int)($extra['expires_in'] ?? $this->ttl),
                'label' => Lang::t($this->locale, 'ui_confirm'),
            ];

            if (!empty($extra['token'])) {
                $response['pending']['token'] = (string)$extra['token'];
            }

            if (!empty($extra['action'])) {
                $response['pending']['action'] = (array)$extra['action'];
            }
        }

        foreach ($extra as $key => $value) {
            if (!in_array($key, ['token', 'action'], true)) {
                $response['meta'][$key] = $value;
            }
        }

        return $response;
    }

    /**
     * Everything the browser would paint: the reply text and the visible
     * strings of its blocks. Answer rules must not be bypassed by a title
     * that arrives from the service.
     *
     * @param string $text
     * @param array  $blocks
     * @return string
     */
    private function visibleText(string $text, array $blocks): string
    {
        $parts = [$text];

        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }

            foreach (['text', 'label', 'title', 'value', 'badge', 'meta', 'href'] as $key) {
                if (isset($block[$key]) && is_scalar($block[$key])) {
                    $parts[] = (string)$block[$key];
                }
            }

            foreach ((array)($block['items'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }

                foreach (['title', 'label', 'value', 'badge', 'meta'] as $key) {
                    if (isset($item[$key]) && is_scalar($item[$key])) {
                        $parts[] = (string)$item[$key];
                    }
                }
            }
        }

        return implode("\n", $parts);
    }

    /**
     * A question a rule refused.
     *
     * @param array $rule
     * @return array
     */
    private function guarded(array $rule): array
    {
        $key = (string)($rule['action'] ?? 'refuse') === 'fallback' ? 'guard_offtopic' : 'guard_refuse';

        return $this->plain(Lang::t($this->locale, $key), 'warn', [], [
            'guard' => (string)($rule['id'] ?? ''),
            'guard_category' => (string)($rule['category'] ?? ''),
        ]);
    }

    /**
     * Build the replacement for an answer that an answer rule forbids. This
     * cannot go through `respond()`: that would run the guard again.
     *
     * @param array $rule
     * @return array
     */
    private function hiddenAnswer(array $rule): array
    {
        return [
            'ok' => true,
            'schema' => $this->schema(),
            'role' => $this->role,
            'locale' => $this->locale,
            'reply' => [
                'text' => Lang::t($this->locale, 'guard_answer_hidden'),
                'blocks' => [],
            ],
            'suggestions' => Intent::chips($this->role, $this->locale),
            'pending' => null,
            'meta' => [
                'writes_enabled' => Policy::writeAllowed($this->role, Policy::MEMBER === $this->role ? Intent::MY_EXTEND : Intent::LOAN_CHECKOUT, $this->config),
                'confirm_ttl' => $this->ttl,
                'tone' => 'warn',
                'guard' => (string)($rule['id'] ?? ''),
                'guard_category' => (string)($rule['category'] ?? ''),
            ],
        ];
    }

    /**
     * Short answer with an optional notice tone.
     *
     * @param string $text
     * @param string $tone
     * @param array  $blocks
     * @return array
     */
    private function plain(string $text, string $tone = '', array $blocks = [], array $extra = []): array
    {
        $response = $this->respond($text, $blocks, $extra);

        // The tone travels as metadata instead of a duplicated notice block:
        // the browser colours the bubble, the text is written once.
        if ($tone !== '') {
            $response['meta']['tone'] = $tone;
        }

        return $response;
    }

    /**
     * @param array $error
     * @return array
     */
    private function failure(array $error): array
    {
        $code = (string)($error['code'] ?? 'UNEXPECTED_ERROR');
        $message = (string)($error['message'] ?? '');

        // The exception text comes from the database layer: it can name
        // tables, SQL and sometimes the patron id that was asked about. Only
        // staff see it; everyone else gets the generic sentence and the code
        // stays in the payload for the log and for the operator.
        $response = $this->plain($this->role === Policy::STAFF
            ? Lang::t($this->locale, 'error_code', ['code' => $code, 'message' => $message])
            : Lang::t($this->locale, 'error_generic'), 'error');

        $response['ok'] = false;
        $response['error'] = ['code' => $code, 'message' => $message];

        return $response;
    }

    /**
     * @return array
     */
    private function loginLink(): array
    {
        $href = defined('SWB') ? SWB . 'index.php?p=member' : 'index.php?p=member';

        return $this->block('link', [
            'label' => Lang::t($this->locale, 'ui_login'),
            'href' => $href,
        ]);
    }

    /**
     * @param int $biblioId
     * @return string
     */
    private function opacBiblioLink(int $biblioId): string
    {
        if ($biblioId <= 0 || !defined('SWB')) {
            return '';
        }

        return SWB . 'index.php?p=show_detail&id=' . $biblioId;
    }

    /**
     * @param string $type
     * @param array  $data
     * @return array
     */
    private function block(string $type, array $data = []): array
    {
        return array_merge(['type' => $type], $data);
    }

    /**
     * @return array
     */
    private function greetingPlaceholders(): array
    {
        $name = trim((string)($this->actor['name'] ?? ''));

        return ['name' => $name === '' ? (string)($this->actor['member_id'] ?: 'there') : $name];
    }

    /**
     * @return string
     */
    private function actorKey(): string
    {
        $id = $this->role === Policy::MEMBER ? (string)$this->actor['member_id'] : (string)$this->actor['id'];

        return $this->role . ':' . $id;
    }

    /**
     * Locate the data service, in order of preference:
     *
     *   1. `Commands\Support\CliAnything` already loaded (Commands plugin).
     *   2. The same file at `plugins/Commands/Support/CliAnything.php`, even
     *      when that plugin is not activated -- the file alone is enough.
     *   3. The bundled copy in `Support/vendor/`, so a chatbot-only install
     *      on an untouched SLiMS 9 Bulian still has a data layer.
     *
     * Nothing here requires a modified core file, and no core file is loaded
     * twice when the Commands plugin is present.
     *
     * @return string fully qualified class name
     */
    public static function serviceClass(): string
    {
        $class = 'Commands\\Support\\CliAnything';

        if (class_exists($class)) {
            return $class;
        }

        $ds = DIRECTORY_SEPARATOR;
        $root = defined('SB') ? SB : dirname(__DIR__, 3) . $ds;

        $native = rtrim($root, '/\\') . $ds . 'plugins' . $ds . 'Commands' . $ds . 'Support' . $ds . 'CliAnything.php';
        if (is_file($native)) {
            require_once $native;
        }

        if (!class_exists($class)) {
            $vendored = __DIR__ . $ds . 'vendor' . $ds . 'CliAnything.php';
            if (is_file($vendored)) {
                require_once $vendored;
            }
        }

        if (!class_exists($class)) {
            throw new \RuntimeException(
                'The chatbot cannot reach a data service: Commands\Support\CliAnything is missing and the bundled copy is gone.'
            );
        }

        return $class;
    }

    /**
     * @return string
     */
    private function schema(): string
    {
        try {
            $class = self::serviceClass();

            return (string)$class::SCHEMA_VERSION;
        } catch (\Throwable $error) {
            return '1.0';
        }
    }
    /**
     * @param mixed $value
     * @return string
     */
    private function date($value): string
    {
        $value = trim((string)$value);

        if ($value === '' || strpos($value, '0000-00-00') === 0) {
            return '-';
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('d/m/Y', $timestamp);
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function number($value): string
    {
        return number_format((float)$value, 0, $this->locale === 'id' ? ',' : '.', $this->locale === 'id' ? '.' : ',');
    }

    /**
     * @param int $value
     * @return string
     */
    private function money(int $value): string
    {
        return $this->number($value);
    }
}
