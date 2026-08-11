<?php

use App\Http\Controllers\Api\WatchProgressController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Client API
|--------------------------------------------------------------------------
|
| Consumed identically by web, iOS, Android, Roku, tvOS, Fire TV and Android
| TV. No platform-specific endpoints: a client that needs a different shape of
| the same data gets a query parameter, not its own route, or the six apps
| immediately start drifting apart.
|
*/

Route::prefix('v1')->middleware('auth:sanctum')->group(function () {

    // 6 requests per minute per user. A correct client sends one every 20
    // seconds, so this is 2x headroom for retries and nowhere near enough for a
    // per-second reporting bug to reach the database.
    Route::post('progress', [WatchProgressController::class, 'store'])
        ->middleware('throttle:6,1');

    Route::get('progress/continue-watching', [WatchProgressController::class, 'continueWatching'])
        ->middleware('throttle:30,1');
});
