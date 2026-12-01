<?php
/**
 * CLI-Anything for SLiMS 9 Bulian — `clianything:loan:history`
 *
 * The archive table (`loan_history`), not the live `loan` queue:
 * `loan:list --status=returned` only sees rows that still exist there.
 *
 * @license GPLv3
 */

namespace Commands;

use Commands\Support\CliAnythingCommand;

class CliAnythingLoanHistory extends CliAnythingCommand
{
    protected string $signature = 'clianything:loan:history {--member=} {--from=} {--to=} {--limit=20} {--offset=0} {--json}';

    protected string $description = 'Read the loan archive (loan_history) by member and loan date';

    protected function handle()
    {
        try {
            return $this->respond('loan.history', $this->service()->loanHistory(
                (string)$this->option('member'),
                (string)$this->option('from'),
                (string)$this->option('to'),
                (int)$this->option('limit'),
                (int)$this->option('offset')
            ));
        } catch (\Throwable $error) {
            return $this->fail($error);
        }
    }
}
