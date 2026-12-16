<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected $commands = [
        Commands\GenerateInvoice::class
    ];
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('hour:update')
                ->weekly();
        $schedule->command('commercial:collect-scheduled-invoices')->everyMinute()->withoutOverlapping(15);
        $schedule->command('commercial:founding50-process')->everyMinute()->withoutOverlapping(15);

        // Phase 7. Each command no-ops while its own feature gate is closed, so this list can be deployed well
        // before the gates are opened. collect-scheduled-invoices stays the only recurring-invoice driver:
        // prepare-upcoming-invoices only drafts the Motonos document behind a Stripe invoice that already exists,
        // and the two reconcile jobs write findings for a person to resolve rather than correcting anything.
        // notify-overdue-invoices and retry-financial-operations join them once the notification sender and the
        // payment retry path exist.
        $schedule->command('commercial:prepare-upcoming-invoices')->hourly()->withoutOverlapping(15);
        $schedule->command('commercial:sync-stripe-invoices')->everyFifteenMinutes()->withoutOverlapping(15);
        $schedule->command('commercial:reconcile-payments')->hourly()->withoutOverlapping(30);
        $schedule->command('commercial:reconcile-credits')->daily()->withoutOverlapping(30);
        $schedule->command('commercial:report-financial-discrepancies')->daily()->withoutOverlapping(15);
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
