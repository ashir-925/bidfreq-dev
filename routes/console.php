<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('billing:reconcile {--limit=10}', function () {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25]]);
    if ($limit === false) {
        $this->error('Choose a limit from 1 to 25.');
        return 1;
    }
    if (! config('project_payments.stripe.secret')) {
        $this->comment('Payment reconciliation is inactive until a provider is configured.');
        return 0;
    }
    $result = app(\App\Services\ProjectCardPayments::class)->reconcile($limit);
    $this->info("Checked {$result['processed']} card attempt(s); {$result['unavailable']} attempt(s) unavailable.");

    return $result['unavailable'] > 0 ? 1 : 0;
})->purpose('Verify a bounded batch of existing card payment attempts');

Schedule::command('billing:reconcile')->everyFiveMinutes()->withoutOverlapping(5);
