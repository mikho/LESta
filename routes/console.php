<?php

use App\Models\AdminerAccessToken;
use App\Models\CronJobExecution;
use App\Models\IdempotencyReceipt;
use App\Models\OperationHandout;
use App\Models\WebhookDelivery;
use App\Models\WebmailAccessToken;
use Illuminate\Support\Facades\Schedule;

// A lock left by a killed run expires after the minutes given, not after the default 24 hours.
Schedule::command('provisioning:dispatch-pending')->everyMinute()->withoutOverlapping(5);
Schedule::command('nodes:ping')->everyMinute()->withoutOverlapping(5);
Schedule::command('acme:renew-certificates')->daily()->withoutOverlapping(720);
Schedule::command('metrics:collect')->daily()->withoutOverlapping(720);
Schedule::command('metrics:rollup')->daily()->withoutOverlapping(720);
Schedule::command('metrics:prune')->daily()->withoutOverlapping(720);
Schedule::command('backups:prune-expired-downloads')->everyFifteenMinutes()->withoutOverlapping(5);
Schedule::command('backups:create-scheduled')->daily()->withoutOverlapping(720);
Schedule::command('account-backups:run-scheduled')->hourly()->withoutOverlapping(60);
Schedule::command('account-backups:prune-downloads')->everyFifteenMinutes()->withoutOverlapping(5);
Schedule::command('mail:verify-domains')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('mail:rotate-dkim-selectors')->daily()->withoutOverlapping(720);
Schedule::command('mail:promote-pending-dkim-selectors')->hourly()->withoutOverlapping(60);
Schedule::command('mail:retire-old-dkim-selectors')->hourly()->withoutOverlapping(60);
Schedule::command('model:prune', ['--model' => [IdempotencyReceipt::class, OperationHandout::class, WebhookDelivery::class, CronJobExecution::class, AdminerAccessToken::class, WebmailAccessToken::class]])->daily()->withoutOverlapping(720);
Schedule::command('provisioning:prune')->daily()->withoutOverlapping(720);
Schedule::command('audit:prune')->daily()->withoutOverlapping(720);
Schedule::command('queue:prune-failed', ['--hours' => 24 * (int) config('retention.failed_jobs_days')])->daily()->withoutOverlapping(720);
Schedule::command('auth:clear-resets')->daily()->withoutOverlapping(720);
Schedule::command('webhooks:deliver-due')->everyMinute()->withoutOverlapping(5);
