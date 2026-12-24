<?php

use App\Models\AccountInvitation;
use App\Models\AdminerAccessToken;
use App\Models\ApiToken;
use App\Models\CronJobExecution;
use App\Models\IdempotencyReceipt;
use App\Models\MetricsCollection;
use App\Models\NodeAgentUpgrade;
use App\Models\NodeServiceAction;
use App\Models\OperationHandout;
use App\Models\WebhookDelivery;
use App\Models\WebmailAccessToken;
use App\Services\PanelStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

// What the admin dashboard reads to say that the scheduler and the queue workers run.
Schedule::call(fn () => app(PanelStatus::class)->tick())->name('panel-status')->everyMinute()->onOneServer();

// A lock left by a killed run expires after the minutes given, not after the default 24 hours.
Schedule::command('provisioning:dispatch-pending')->everyMinute()->onOneServer()->withoutOverlapping(5);
Schedule::command('nodes:ping')->everyMinute()->onOneServer()->withoutOverlapping(5);
Schedule::command('acme:renew-certificates')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('metrics:collect')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('metrics:rollup')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('metrics:prune')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('backups:prune-expired-downloads')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(5);
Schedule::command('backups:create-scheduled')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('account-backups:run-scheduled')->hourly()->onOneServer()->withoutOverlapping(60);
Schedule::command('account-backups:prune-downloads')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(5);
Schedule::command('mail:verify-domains')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
Schedule::command('mail:rotate-dkim-selectors')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('mail:promote-pending-dkim-selectors')->hourly()->onOneServer()->withoutOverlapping(60);
Schedule::command('mail:retire-old-dkim-selectors')->hourly()->onOneServer()->withoutOverlapping(60);
Schedule::command('model:prune', ['--model' => [IdempotencyReceipt::class, OperationHandout::class, WebhookDelivery::class, CronJobExecution::class, AdminerAccessToken::class, WebmailAccessToken::class, AccountInvitation::class, ApiToken::class, MetricsCollection::class, NodeServiceAction::class, NodeAgentUpgrade::class]])->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('provisioning:prune')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('provisioning:prune-file-data')->everyFiveMinutes()->onOneServer()->withoutOverlapping(5);
Schedule::command('audit:prune')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('audit:verify-chain')->daily()->onOneServer()->withoutOverlapping(720)
    ->onFailure(fn () => Log::critical('audit:verify-chain failed: the audit log was changed outside the panel. Run it by hand for the event.'));
Schedule::command('queue:prune-failed', ['--hours' => 24 * (int) config('retention.failed_jobs_days')])->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('auth:clear-resets')->daily()->onOneServer()->withoutOverlapping(720);
Schedule::command('cache:prune-expired')->hourly()->onOneServer()->withoutOverlapping(60);
Schedule::command('webhooks:deliver-due')->everyMinute()->onOneServer()->withoutOverlapping(5);
