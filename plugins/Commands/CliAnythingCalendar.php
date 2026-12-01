<?php
/**
 * CLI-Anything for SLiMS 9 Bulian — `clianything:calendar`
 *
 * Closed days from the `holiday` table. The due-date engine already honours
 * them; an agent answering "are you open on the 17th" had to guess.
 *
 * @license GPLv3
 */

namespace Commands;

use Commands\Support\CliAnythingCommand;

class CliAnythingCalendar extends CliAnythingCommand
{
    protected string $signature = 'clianything:calendar {--from=} {--to=} {--json}';

    protected string $description = 'List closed days (holidays) in a date range';

    protected function handle()
    {
        try {
            return $this->respond('calendar.list', $this->service()->calendarList(
                (string)$this->option('from'),
                (string)$this->option('to')
            ));
        } catch (\Throwable $error) {
            return $this->fail($error);
        }
    }
}
