<?php

use App\Http\Controllers\Backups\BackupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
    Route::get('backups/create', [BackupController::class, 'create'])->name('backups.create');
    Route::post('backups', [BackupController::class, 'store'])->name('backups.store');
    Route::delete('backups/{backup}', [BackupController::class, 'destroy'])->name('backups.destroy');
    Route::post('backups/{backup}/prepare-download', [BackupController::class, 'prepareDownload'])->name('backups.prepare-download');
    Route::post('backups/{backup}/restore', [BackupController::class, 'restore'])->name('backups.restore');
    // POST: the download is single-use (it removes the decrypted copy), so nothing a browser
    // fetches on its own, a prefetch or a link preview, may trigger it.
    Route::post('backups/{backup}/download', [BackupController::class, 'download'])->name('backups.download');
});
