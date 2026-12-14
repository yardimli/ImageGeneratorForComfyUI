<?php

namespace App\Console\Commands;

use App\Models\VectorRun;
use App\Services\VectorEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VectorWork extends Command
{
    protected $signature = 'vector:work {--once}';

    protected $description = 'Render queued vector projects in a dedicated process';

    public function handle(VectorEngine $engine): int
    {
        do {
            VectorRun::where('status', 'running')->where('updated_at', '<', now()->subMinutes(20))
                ->update(['status' => 'failed', 'error' => 'Worker interrupted. Resume from the last saved step.']);
            $run = DB::transaction(function () {
                $run = VectorRun::where('status', 'queued')->oldest('id')->lockForUpdate()->first();
                $run?->update(['status' => 'running']);

                return $run;
            });
            if ($run) {
                $engine->process($run);
            } elseif (! $this->option('once')) {
                sleep(2);
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
