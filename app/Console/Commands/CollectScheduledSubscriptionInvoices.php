<?php

namespace App\Console\Commands;

use App\Services\Commercial\ScheduledSubscriptionCollection;
use App\Services\Commercial\StripeBilling;
use Illuminate\Console\Command;

class CollectScheduledSubscriptionInvoices extends Command
{
    protected $signature = 'commercial:collect-scheduled-invoices';

    protected $description = 'Collect due Motonos renewal invoices using Stripe test mode';

    public function handle(StripeBilling $billing, ScheduledSubscriptionCollection $collection): int
    {
        if (ScheduledSubscriptionCollection::enabled()) {
            $collection->collectDue($billing->client());
        }

        return self::SUCCESS;
    }
}
