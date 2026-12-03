<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Pap;
use App\Models\PapStatus;
use App\Models\FiscalYear;

class UpdatePapStatuses extends Command
{
    protected $signature = 'paps:update-statuses';

    protected $description = 'Automatically update approved PAPs to ongoing when their fiscal year begins';

    public function handle()
    {
        $approvedStatus = PapStatus::where('name', 'Approved')->firstOrFail();
        $ongoingStatus = PapStatus::where('name', 'Ongoing')->firstOrFail();

        $currentFiscalYear = FiscalYear::where('year', now()->year)->first();

        if (! $currentFiscalYear) {
            $this->info('No matching fiscal year found.');
            return self::SUCCESS;
        }

        $updated = Pap::where('fiscal_year_id', $currentFiscalYear->id)
            ->where('status_id', $approvedStatus->id)
            ->update([
                'status_id' => $ongoingStatus->id,
                'updated_at' => now(),
            ]);

        $this->info("Updated {$updated} PAP(s) to Ongoing.");

        return self::SUCCESS;
    }
}