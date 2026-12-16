<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Commercial\Founding50EligibilityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ReportFounding50Eligibility extends Command
{
    protected $signature = 'commercial:founding50-report {--business= : Report on one Business ID}';
    protected $description = 'Report verified Founding 50 setup evidence without awarding membership';

    public function handle(Founding50EligibilityService $eligibility): int
    {
        if (!Schema::hasTable('discount_programmes')) {
            $this->error('Apply the commercial discount entitlement migration first.');
            return self::FAILURE;
        }
        $owners = User::query()->where('vender_id', 0)->where('application_status', 'ACCEPTED');
        if ($this->option('business') !== null) {
            $id = filter_var($this->option('business'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                $this->error('Provide a positive Business ID.');
                return self::INVALID;
            }
            $owners->whereKey($id);
        }
        foreach ($owners->select('id')->lazyById() as $owner) {
            $this->line(json_encode(['business_id' => $owner->id] + $eligibility->evaluate($owner->id), JSON_THROW_ON_ERROR));
        }

        return self::SUCCESS;
    }
}
