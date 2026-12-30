<?php

namespace DreamFactory\Core\Alerts\Commands;

use DreamFactory\Core\Alerts\Support\Check;
use DreamFactory\Core\Alerts\Support\Health;
use Illuminate\Console\Command;

class CheckAlerts extends Command
{
    protected $signature = 'alerts:check';

    protected $description = 'Evaluate the alert rules that watch the request log and the change log';

    public function handle(): int
    {
        $count = Check::run();
        $this->info($count === null ? 'Nothing to check.' : "Checked, $count alert(s).");
        // Last: an API that does not answer must not hold up the rules.
        Health::run();

        return self::SUCCESS;
    }
}
