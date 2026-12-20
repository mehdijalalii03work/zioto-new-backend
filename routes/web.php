<?php

use App\Http\Controllers\Admin\ParspackGmailController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('filament.admin.auth.login'));

Route::middleware('auth:web')->prefix('admin/integrations/parspack/gmail')->name('admin.parspack.gmail.')->group(function (): void {
    Route::get('/connect', [ParspackGmailController::class, 'connect'])->name('connect');
    Route::get('/callback', [ParspackGmailController::class, 'callback'])->name('callback');
});
