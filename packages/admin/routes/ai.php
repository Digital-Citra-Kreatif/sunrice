<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Http\Controllers\AiAccessController;
use Sunrice\Admin\Http\Controllers\AiUploadController;

/*
 * The AI access page, when the panel has it (Panel::aiAccess()). Needs
 * "sunrice.ai.connect": each user manages their own tokens.
 */

Route::get('ai', [AiAccessController::class, 'index'])->name('ai.index');
Route::post('ai/tokens', [AiAccessController::class, 'store'])->name('ai.tokens.store');
Route::delete('ai/tokens/{token}', [AiAccessController::class, 'destroy'])->name('ai.tokens.destroy')->whereNumber('token');

// An agent's upload link (request_upload): only its user, until it expires; rate-limited like /mcp.
Route::get('ai/upload/{batch}', [AiUploadController::class, 'show'])->middleware('throttle:sunrice-ai-preauth')->name('ai.upload.show')->where('batch', '[A-Za-z0-9]{40}');
Route::post('ai/upload/{batch}', [AiUploadController::class, 'store'])->middleware('throttle:sunrice-ai-preauth')->name('ai.upload.store')->where('batch', '[A-Za-z0-9]{40}');
