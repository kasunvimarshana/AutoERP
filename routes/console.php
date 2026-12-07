<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tenant:domains:revalidate')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('tenant:expire')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('tenant:storage:cleanup')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('tenant:events:publish')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('auth:retention:purge')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('hr:detect-missing-punches')
    ->dailyAt('13:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('hr:expire-comp-off')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('hr:refresh-leave-entitlements')
    ->dailyAt('13:15')
    ->withoutOverlapping()
    ->onOneServer();
