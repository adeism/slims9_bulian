<?php
/**
 * Chatbot plugin — `chatbot:log`
 *
 * Reads the conversation log the chat writes under `files/chatbot/`. Useful
 * for the weekly review: what people asked, what never got answered, which
 * answers were marked as unhelpful.
 *
 *   php index.php chatbot:log
 *   php index.php chatbot:log --days=7 --unanswered
 *   php index.php chatbot:log --q=jam --limit=20
 *   php index.php chatbot:log --stage=llm --surface=whatsapp
 *   php index.php chatbot:log --days=30 --csv=/tmp/chat.csv
 *   php index.php chatbot:log --prune
 *   php index.php chatbot:log --json
 *
 * Read-only apart from `--prune`, which removes monthly files older than
 * `log.retention_days`.
 *
 * @license GPLv3
 */

namespace Commands;

use Chatbot\Config;
use Chatbot\Lang;
use Chatbot\LogStore;
use Commands\Support\CliAnythingCommand;

class ChatbotLog extends CliAnythingCommand
{
    protected string $signature = 'chatbot:log {--days=7} {--unanswered} {--feedback=} {--stage=} {--surface=} {--role=} {--q=} {--limit=50} {--csv=} {--prune} {--json}';

    protected string $description = 'Review the chatbot conversation log (questions, misses, feedback)';

    protected function handle()
    {
        require_once SB . 'plugins/chatbot/bootstrap.php';

        if (!class_exists(LogStore::class)) {
            $this->error('Chatbot plugin not found in plugins/chatbot.');

            return 2;
        }

        $config = Config::all();
        $locale = Lang::locale($config);
        $log = new LogStore($config);

        if ($this->flag('prune')) {
            $removed = $log->prune();
            $this->success(sprintf('Removed %d file(s) older than the retention window.', $removed));

            return 0;
        }

        if (!$log->enabled()) {
            $this->error(Lang::t($locale, 'history_disabled'));

            return 1;
        }

        $days = max(1, (int)$this->option('days'));
        $filters = [
            'since' => time() - $days * 86400,
            'limit' => max(1, (int)$this->option('limit')),
        ];

        if ($this->flag('unanswered')) {
            $filters['answered'] = false;
        }

        if (trim((string)$this->option('feedback')) !== '') {
            $filters['feedback'] = trim((string)$this->option('feedback'));
        }

        if (trim((string)$this->option('q')) !== '') {
            $filters['q'] = trim((string)$this->option('q'));
        }

        // "Which WhatsApp questions failed to reach the model?" was two
        // greps over the JSON files before; the log already knows.
        foreach (['stage', 'surface', 'role'] as $key) {
            $value = trim((string)$this->option($key));

            if ($value !== '') {
                $filters[$key] = $value;
            }
        }

        $summary = $log->summary(array_intersect_key($filters, array_flip(['since', 'until', 'stage', 'surface', 'role'])));
        $rows = $log->records($filters);

        if ($this->wantsJson()) {
            $this->output(json_encode([
                'ok' => true,
                'directory' => $log->directory(),
                'days' => $days,
                'summary' => $summary,
                'records' => $rows,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return 0;
        }

        $csv = trim((string)$this->option('csv'));

        if ($csv !== '') {
            $written = $this->writeCsv($csv, $rows);

            if ($written === false) {
                $this->error('Could not write ' . $csv);

                return 1;
            }

            $this->success(sprintf('Wrote %d row(s) to %s', $written, $csv));
        }

        $this->info('Log directory: ' . $log->directory());
        $this->info(sprintf(
            'Last %d day(s): %s, %s, %s, %s',
            $days,
            Lang::t($locale, 'history_total', ['count' => $summary['total']]),
            Lang::t($locale, 'history_answered', ['pct' => $summary['answered_pct']]),
            Lang::t($locale, 'history_unanswered', ['count' => $summary['unanswered']]),
            Lang::t($locale, 'history_latency', ['p50' => $summary['p50_ms'], 'p95' => $summary['p95_ms']])
        ));

        if (!empty($summary['tokens_total'])) {
            $this->info(sprintf(
                'Model tokens: %s in, %s out (%s per answer, high bound estimate)',
                number_format((int)$summary['tokens_in']),
                number_format((int)$summary['tokens_out']),
                number_format((int)$summary['tokens_avg'])
            ));
        }
        $this->newLine();

        if (!empty($summary['top_unanswered'])) {
            $this->info(Lang::t($locale, 'history_misses') . ':');

            foreach ($summary['top_unanswered'] as $miss) {
                $this->output('  ' . str_pad((string)$miss['count'], 4, ' ', STR_PAD_LEFT) . 'x  ' . ($miss['q'] !== '' ? $miss['q'] : '(not stored)'));
            }

            $this->newLine();
        }

        if (empty($rows)) {
            $this->info(Lang::t($locale, 'history_none'));

            return 0;
        }

        $table = [];

        foreach ($rows as $row) {
            $table[] = [
                (string)($row['ts'] ?? ''),
                (string)($row['surface'] ?? ''),
                (string)($row['role'] ?? ''),
                (string)($row['intent'] ?? 'none'),
                (string)($row['faq_id'] ?? ''),
                (string)($row['feedback'] ?? ''),
                (string)($row['q'] ?? ''),
            ];
        }

        $this->table(['Time', 'Surface', 'Role', 'Intent', 'FAQ', 'Feedback', 'Question'], $table);

        return 0;
    }

    /**
     * Spreadsheet copy of exactly the rows on screen.
     *
     * Written with fputcsv and its explicit escape argument: the default
     * backslash escape corrupts fields that end in one, and PHP 8.4 deprecates
     * relying on it.
     *
     * @param string $path
     * @param array  $rows
     * @return int|false rows written
     */
    private function writeCsv(string $path, array $rows)
    {
        $handle = @fopen($path, 'wb');

        if ($handle === false) {
            return false;
        }

        $columns = ['ts', 'req', 'surface', 'role', 'intent', 'faq_id', 'stage', 'feedback', 'ms', 'q'];
        fputcsv($handle, $columns, ',', '"', '');

        $written = 0;

        foreach ($rows as $row) {
            $line = [];

            foreach ($columns as $column) {
                $line[] = (string)($row[$column] ?? '');
            }

            fputcsv($handle, $line, ',', '"', '');
            $written++;
        }

        fclose($handle);

        return $written;
    }
}
