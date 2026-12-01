<?php
/**
 * CLI-Anything for SLiMS 9 Bulian — `clianything:report`
 *
 * Read-only operational summary for dashboards and chatbots.
 *
 * @license GPLv3
 */

namespace Commands;

use Commands\Support\CliAnythingCommand;

class CliAnythingReport extends CliAnythingCommand
{
    protected string $signature = 'clianything:report {--from=} {--to=} {--json}';

    protected string $description = 'Collection, membership, circulation and fines summary (--from/--to for a range)';

    protected function handle()
    {
        try {
            return $this->respond('report.summary', $this->service()->reportSummary(
                (string)$this->option('from'),
                (string)$this->option('to')
            ));
        } catch (\Throwable $error) {
            return $this->fail($error);
        }
    }
}
