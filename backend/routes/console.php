<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schedule as Scheduler;
use Sprouthub\Verity\Facades\Verity;

// Verity: publish, close, draw (on drand), redraws, audit chain checks and anchors.
Verity::schedule(app(Schedule::class));

Scheduler::command('orders:sweep')->everyFiveMinutes()->withoutOverlapping();
Scheduler::command('players:housekeeping')->everyFifteenMinutes()->withoutOverlapping();
Scheduler::command('platform:memberships')->everyFifteenMinutes()->withoutOverlapping();
Scheduler::command('platform:reports')->hourly()->withoutOverlapping();
Scheduler::command('platform:conversion --recover')->everyFifteenMinutes()->withoutOverlapping();
Scheduler::command('platform:conversion --segments')->dailyAt('04:15')->withoutOverlapping();
// SOW 2.14: Meta and Google ad spend as often as they make it available (hourly, today included).
Scheduler::command('platform:conversion --ad-spend')->hourlyAt(20)->withoutOverlapping();
Scheduler::command('platform:end-prize-rules')->everyMinute()->withoutOverlapping();
Scheduler::command('platform:meta-events')->everyMinute()->withoutOverlapping();
Scheduler::command('platform:webhooks')->everyMinute()->withoutOverlapping();
// Amendment 27: the monthly full export to the Client's storage (1st of the month, early morning UK time).
Scheduler::command('platform:export-data')->monthlyOn(1, '03:17')->timezone('Europe/London')->withoutOverlapping();
// SOW 2.19: the pricing assistant's scheduled checks (each live competition at most once per the hours set in Settings).
Scheduler::command('platform:pricing-assistant')->hourly()->withoutOverlapping();
