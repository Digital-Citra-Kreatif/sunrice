<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Http\Controllers\LanguageController;
use Sunrice\Admin\Http\Controllers\PreferencesController;
use Sunrice\Admin\Preferences\Preferences;

/* What every panel has, the default one and the named ones (PanelRoutes). */

// The signed-in user's own preferences (useTablePreferences); nobody else's.
// The panel's language for the signed-in user (PanelLocale).
Route::put('language', [LanguageController::class, 'update'])->name('language.update');
Route::get('preferences/{key}', [PreferencesController::class, 'show'])->name('preferences.show')->where('key', Preferences::KEY_PATTERN);
Route::put('preferences/{key}', [PreferencesController::class, 'update'])->middleware('throttle:60,1')->name('preferences.update')->where('key', Preferences::KEY_PATTERN);
