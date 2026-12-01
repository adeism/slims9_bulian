<?php
/**
 * CLI-Anything for SLiMS 9 Bulian — `clianything:reserve:list`
 *
 * Read-only reservations. The booking rules (member type `enable_reserve`,
 * `reserve_limit`) stay in the GUI on purpose: placing a hold on someone's
 * behalf is a staff decision with a paper trail, not something an agent should
 * do from a chat message in the first release.
 *
 * @license GPLv3
 */

namespace Commands;

use Commands\Support\CliAnythingCommand;

class CliAnythingReserveList extends CliAnythingCommand
{
    protected string $signature = 'clianything:reserve:list {--status=active} {--member=} {--biblio=} {--item=} {--limit=20} {--offset=0} {--json}';

    protected string $description = 'List reservations (active|recent|expired|all)';

    protected function handle()
    {
        try {
            return $this->respond('reserve.list', $this->service()->reserveList(
                (string)$this->option('status'),
                (string)$this->option('member'),
                (int)$this->option('biblio'),
                (string)$this->option('item'),
                (int)$this->option('limit'),
                (int)$this->option('offset')
            ));
        } catch (\Throwable $error) {
            return $this->fail($error);
        }
    }
}
