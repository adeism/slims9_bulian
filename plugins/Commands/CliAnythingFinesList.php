<?php
/**
 * CLI-Anything for SLiMS 9 Bulian — `clianything:fines:list`
 *
 * Read-only fine rows. `member:get` reports one balance; this answers "what is
 * this fine for" without opening phpMyAdmin.
 *
 * @license GPLv3
 */

namespace Commands;

use Commands\Support\CliAnythingCommand;

class CliAnythingFinesList extends CliAnythingCommand
{
    protected string $signature = 'clianything:fines:list {--member=} {--from=} {--to=} {--limit=20} {--offset=0} {--json}';

    protected string $description = 'List fine rows, optionally for one member and a date range';

    protected function handle()
    {
        try {
            return $this->respond('fines.list', $this->service()->finesList(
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
