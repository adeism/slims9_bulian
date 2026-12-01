<?php
/**
 * CLI-Anything for SLiMS 9 Bulian — `clianything:member:list`
 *
 * Search by id or name and filter by card state. PII stays masked unless
 * `--reveal` is passed *and* the installation allows it, exactly like
 * `member:get`.
 *
 * @license GPLv3
 */

namespace Commands;

use Commands\Support\CliAnythingCommand;

class CliAnythingMemberList extends CliAnythingCommand
{
    protected string $signature = 'clianything:member:list {--status=active} {--q=} {--limit=20} {--offset=0} {--reveal} {--json}';

    protected string $description = 'Search members by id or name (active|expired|pending|all)';

    protected function handle()
    {
        try {
            $reveal = $this->flag('reveal') && (bool)$this->service()->option('allow_pii_reveal', false);

            return $this->respond('member.list', $this->service()->memberList(
                (string)$this->option('status'),
                (string)$this->option('q'),
                (int)$this->option('limit'),
                (int)$this->option('offset'),
                $reveal ? false : (bool)$this->service()->option('redact_pii', true)
            ));
        } catch (\Throwable $error) {
            return $this->fail($error);
        }
    }
}
