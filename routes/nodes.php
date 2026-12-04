<?php

use App\Http\Controllers\Nodes\NodeAgentUpgradeController;
use App\Http\Controllers\Nodes\NodeCapabilityController;
use App\Http\Controllers\Nodes\NodeController;
use App\Http\Controllers\Nodes\NodeServiceController;
use App\Http\Controllers\Nodes\OperationConfirmationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('nodes', [NodeController::class, 'index'])->name('nodes.index');
    Route::get('nodes/create', [NodeController::class, 'create'])->name('nodes.create');
    Route::post('nodes', [NodeController::class, 'store'])->name('nodes.store');
    Route::get('nodes/{node}/edit', [NodeController::class, 'edit'])->name('nodes.edit');
    Route::put('nodes/{node}', [NodeController::class, 'update'])->name('nodes.update');
    Route::delete('nodes/{node}', [NodeController::class, 'destroy'])->name('nodes.destroy');
    Route::post('nodes/{node}/suspend', [NodeController::class, 'suspend'])->name('nodes.suspend');
    Route::post('nodes/{node}/unsuspend', [NodeController::class, 'unsuspend'])->name('nodes.unsuspend');
    Route::post('nodes/{node}/enable-scheduled-backups', [NodeController::class, 'enableScheduledBackups'])->name('nodes.enable-scheduled-backups');
    Route::post('nodes/{node}/disable-scheduled-backups', [NodeController::class, 'disableScheduledBackups'])->name('nodes.disable-scheduled-backups');
    Route::get('nodes/{node}/agent-upgrade', [NodeAgentUpgradeController::class, 'show'])->name('nodes.agent-upgrade.show');
    Route::post('nodes/{node}/agent-upgrade', [NodeAgentUpgradeController::class, 'store'])->name('nodes.agent-upgrade.store');
    Route::put('nodes/{node}/upgrade-key', [NodeAgentUpgradeController::class, 'assignKey'])->name('nodes.upgrade-key.update');
    Route::post('agent-upgrade-keys', [NodeAgentUpgradeController::class, 'storeKey'])->name('agent-upgrade-keys.store');
    Route::delete('agent-upgrade-keys/{agentUpgradeKey}', [NodeAgentUpgradeController::class, 'destroyKey'])->name('agent-upgrade-keys.destroy');
    Route::post('nodes/{node}/enrollment-token', [NodeController::class, 'issueEnrollmentToken'])->name('nodes.enrollment-token');
    Route::post('nodes/{node}/tools-domain', [NodeController::class, 'createToolsDomain'])->name('nodes.tools-domain.store');
    Route::post('nodes/{node}/tools-domain/certificate', [NodeController::class, 'confirmToolsCertificate'])->name('nodes.tools-domain.certificate');
    Route::post('nodes/{node}/admin-grants', [NodeController::class, 'grantAdmin'])->name('nodes.admin-grants.store');
    Route::delete('nodes/{node}/admin-grants/{grant}', [NodeController::class, 'revokeAdminGrant'])->name('nodes.admin-grants.destroy');

    Route::get('operations/{operation:idempotency_key}/confirmation/options', [OperationConfirmationController::class, 'options'])
        ->middleware('throttle:20,1')
        ->name('operations.confirmation.options');
    Route::post('operations/{operation:idempotency_key}/confirmation', [OperationConfirmationController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('operations.confirmation.store');

    Route::post('nodes/{node}/capabilities', [NodeCapabilityController::class, 'store'])->name('nodes.capabilities.store');
    Route::post('nodes/{node}/capabilities/{nodeCapability}/suspend', [NodeCapabilityController::class, 'suspend'])->name('nodes.capabilities.suspend');
    Route::post('nodes/{node}/capabilities/{nodeCapability}/unsuspend', [NodeCapabilityController::class, 'unsuspend'])->name('nodes.capabilities.unsuspend');
    Route::post('nodes/{node}/capabilities/{nodeCapability}/status', [NodeCapabilityController::class, 'updateStatus'])->name('nodes.capabilities.update-status');

    Route::post('nodes/{node}/services/{unit}/{action}', [NodeServiceController::class, 'store'])
        ->where(['unit' => '[a-z0-9@._-]+', 'action' => 'start|stop|restart'])
        ->middleware('throttle:30,1')
        ->name('nodes.services.control');
    Route::put('nodes/{node}/ssh-access', [NodeServiceController::class, 'updateSsh'])
        ->middleware('throttle:10,1')
        ->name('nodes.ssh-access.update');
    Route::delete('nodes/{node}/installed-services/{service}', [NodeServiceController::class, 'destroy'])
        ->where('service', '[a-z0-9-]+')
        ->middleware('throttle:10,1')
        ->name('nodes.installed-services.destroy');

    Route::delete('nodes/{node}/identities/{accountNodeIdentity}', [NodeController::class, 'destroyOrphanedIdentity'])->name('nodes.identities.destroy');
});
