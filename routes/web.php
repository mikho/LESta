<?php

use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Tools\ToolsController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::inertia('privacy', 'legal/privacy', ['retention' => [
    'audit_events_days' => (int) config('retention.audit_events_days'),
    'operations_days' => (int) config('retention.operations_days'),
    'operation_data_hours' => (int) config('retention.operation_data_hours'),
    'cron_executions_days' => (int) config('retention.cron_executions_days'),
]])->name('legal.privacy');
Route::inertia('terms', 'legal/terms')->name('legal.terms');
Route::inertia('cookies', 'legal/cookies')->name('legal.cookies');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('tools', [ToolsController::class, 'index'])->name('tools.index');
});

require __DIR__.'/settings.php';
require __DIR__.'/domains.php';
require __DIR__.'/dns.php';
require __DIR__.'/mail.php';
require __DIR__.'/tenant-databases.php';
require __DIR__.'/cron-jobs.php';
require __DIR__.'/ip-rules.php';
require __DIR__.'/account-backups.php';
require __DIR__.'/nodes.php';
require __DIR__.'/packages.php';
require __DIR__.'/backups.php';
require __DIR__.'/customer-resources.php';
require __DIR__.'/usage.php';
require __DIR__.'/accounts.php';
require __DIR__.'/roles.php';
require __DIR__.'/support.php';
require __DIR__.'/docs.php';
require __DIR__.'/audit-log.php';
