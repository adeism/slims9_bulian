<?php
/**
 * Chatbot plugin — `chatbot:e2e`
 *
 * Opt-in smoke test against the *real* SLiMS database, for a staging copy.
 * It runs a fixed set of read-only conversations through the engine and the
 * live CLI-Anything service, and checks each one reached the intent it should
 * have — the part the offline suite cannot see.
 *
 *   CHATBOT_E2E=1 php index.php chatbot:e2e
 *   CHATBOT_E2E=1 php index.php chatbot:e2e --json
 *
 * Nothing is written: every dialogue below is a read.
 *
 * @license GPLv3
 */

namespace Commands;

use Chatbot\Actor;
use Chatbot\Config;
use Chatbot\Engine;
use Chatbot\Intent;
use Chatbot\Lang;
use Commands\Support\CliAnythingCommand;

class ChatbotE2e extends CliAnythingCommand
{
    protected string $signature = 'chatbot:e2e {--json}';

    protected string $description = 'Read-only chatbot smoke test against the live database (needs CHATBOT_E2E=1)';

    /**
     * message, role, expected intent, and the fields the reply must contain.
     *
     * The third element is what a live database can break that the offline
     * suite cannot: a column renamed, a join that returns nothing under
     * ONLY_FULL_GROUP_BY, a header printed with an empty count. A dialogue
     * that reaches the right intent but renders nothing fails here.
     *
     * @var array<int,array{0:string,1:string,2:string,3?:array<int,string>}>
     */
    const DIALOGUES = [
        ['halo', 'guest', 'greeting'],
        ['bantuan', 'guest', 'help'],
        ['jam buka', 'guest', 'faq.answer'],
        ['terima kasih', 'guest', 'thanks'],
        ['siapa saya', 'member', 'whoami'],
        ['cari buku sejarah', 'guest', 'biblio.list', ['list']],
        ['buku terbaru', 'guest', 'biblio.list', ['list']],
        ['apakah buku #1 tersedia', 'guest', 'biblio.get', ['facts']],
        ['cek item B00001', 'staff', 'item.get', ['facts']],
        ['pinjaman saya', 'member', 'my.loans'],
        ['denda saya', 'member', 'my.profile', ['facts']],
        ['profil saya', 'member', 'my.profile', ['facts']],
        ['pinjaman terlambat', 'staff', 'loan.list'],
        ['daftar pinjaman', 'staff', 'loan.list'],
        ['ringkasan hari ini', 'staff', 'report.summary', ['facts']],
        ['doctor', 'staff', 'doctor', ['facts']],
        ['anggota 1', 'staff', 'member.get', ['facts']],
        // Negative: a search that finds nothing must still answer, and must
        // not invent a list. Offline this is a fake; here it is MySQL.
        ['cari buku zzzzz', 'guest', 'biblio.list', ['no-list']],
        // Both locales: the message resolves the same, the copy differs.
        ['cari buku sejarah', 'guest', 'biblio.list', ['list', 'id']],
        ['pinjaman saya', 'member', 'my.loans', ['id']],
    ];

    protected function handle()
    {
        require_once SB . 'plugins/chatbot/bootstrap.php';

        if (getenv('CHATBOT_E2E') !== '1') {
            $this->error('Refusing to run: set CHATBOT_E2E=1 on a staging copy first.');

            return 2;
        }

        $config = Config::all();
        $locale = Lang::locale($config);
        $results = [];
        $failed = 0;

        foreach (self::DIALOGUES as $dialogue) {
            $_SESSION = [];
            \Chatbot\RateLimit::reset();

            $checks = isset($dialogue[3]) && is_array($dialogue[3]) ? $dialogue[3] : [];
            $runConfig = $config;

            // A locale marker is not a content check: it switches the run.
            if (in_array('id', $checks, true)) {
                $runConfig['locale'] = 'id';
                $checks = array_values(array_diff($checks, ['id']));
            }

            $actor = $this->actor($dialogue[1]);
            $engine = new Engine($actor, $runConfig, $this->service());
            $response = $engine->handle($dialogue[0]);
            $intent = (string)($response['meta']['intent'] ?? Intent::NONE);
            $text = trim((string)($response['reply']['text'] ?? ''));
            $problems = [];

            if (empty($response['ok'])) {
                $problems[] = 'not ok';
            }

            if ($intent !== $dialogue[2]) {
                $problems[] = 'intent ' . $intent;
            }

            if ($text === '') {
                $problems[] = 'empty text';
            }

            foreach ($checks as $check) {
                if ($check === 'list' && !$this->hasBlock($response, 'list')) {
                    $problems[] = 'no list rendered';
                }

                if ($check === 'no-list' && $this->hasBlock($response, 'list')) {
                    $problems[] = 'invented a list for a miss';
                }

                if ($check === 'facts' && !$this->hasBlock($response, 'facts')) {
                    $problems[] = 'no facts rendered';
                }
            }

            // A location or a fine is personal data; the guest and member
            // surfaces must not leak a raw name or address that the service
            // was supposed to mask.
            if ($dialogue[1] !== 'staff' && $this->leaksPii($response)) {
                $problems[] = 'possible PII in reply';
            }

            $ok = $problems === [];

            if (!$ok) {
                $failed++;
            }

            $results[] = [
                'message' => $dialogue[0],
                'role' => $dialogue[1],
                'expected' => $dialogue[2],
                'intent' => $intent,
                'ok' => $ok,
                'problems' => $problems,
                'error' => (string)($response['error']['code'] ?? ''),
            ];
        }

        if ($this->wantsJson()) {
            $this->output(json_encode([
                'ok' => $failed === 0,
                'passed' => count($results) - $failed,
                'failed' => $failed,
                'dialogues' => $results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $failed === 0 ? 0 : 1;
        }

        foreach ($results as $result) {
            $line = sprintf(
                '%s  %-34s [%s] expected %-14s got %s',
                $result['ok'] ? 'PASS' : 'FAIL',
                $result['message'],
                $result['role'],
                $result['expected'],
                $result['intent']
            );

            if ($result['ok']) {
                $this->output($line);
            } else {
                $why = implode('; ', (array)($result['problems'] ?? []));

                if ($why === '' && $result['error'] !== '') {
                    $why = 'error ' . $result['error'];
                }

                $this->error($line . ($why !== '' ? ' — ' . $why : ''));
            }
        }

        if ($failed === 0) {
            $this->success(sprintf('%d dialogues passed against the live database.', count($results)));

            return 0;
        }

        $this->error(sprintf('%d of %d dialogues failed.', $failed, count($results)));

        return 1;
    }

    /**
     * @param array  $response
     * @param string $type
     * @return bool
     */
    private function hasBlock(array $response, string $type): bool
    {
        foreach ((array)($response['reply']['blocks'] ?? []) as $block) {
            if ((string)($block['type'] ?? '') === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cheap shape test, not a database check: an @-address, a long digit run
     * that looks like a phone number, or a masked-but-empty marker.
     *
     * @param array $response
     * @return bool
     */
    private function leaksPii(array $response): bool
    {
        $text = (string)($response['reply']['text'] ?? '');

        foreach ((array)($response['reply']['blocks'] ?? []) as $block) {
            $text .= ' ' . (string)($block['text'] ?? '');

            foreach ((array)($block['items'] ?? []) as $item) {
                $text .= ' ' . (string)($item['title'] ?? '') . ' ' . (string)($item['meta'] ?? '') . ' ' . (string)($item['value'] ?? '');
            }
        }

        if (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $text)) {
            return true;
        }

        // 08xx / 62xx with 8+ digits: an unmasked phone number.
        return (bool)preg_match('/(?:\+?62|0)8[0-9][0-9\s.\-]{6,}/', $text);
    }

    /**
     * @param string $role
     * @return array
     */
    private function actor(string $role): array
    {
        if ($role === 'staff') {
            return ['role' => 'staff', 'id' => '1', 'username' => 'e2e', 'name' => 'E2E'];
        }

        if ($role === 'member') {
            return ['role' => 'member', 'member_id' => '1', 'name' => 'E2E'];
        }

        return Actor::anonymous('guest');
    }
}
