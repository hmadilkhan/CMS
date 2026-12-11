<?php

use App\Http\Controllers\SolarQuoteController;
use Illuminate\Support\Facades\Route;

/*
| The public Solar Quote tool - see docs/solar-quote.md. No login.
|
| On its own host when SOLAR_QUOTE_DOMAIN is set (the tool is then "/" of that
| host), otherwise under /solar-quote on the main host.
*/

$domain = config('solar_quote.domain');
$group = $domain
    ? Route::domain($domain)
    : Route::prefix(trim((string) config('solar_quote.path', 'solar-quote'), '/'));

$group->name('solar-quote.')->middleware('throttle:solar_quote')->group(function () {
    Route::get('/', [SolarQuoteController::class, 'index'])->name('index');
    Route::get('/geocode', [SolarQuoteController::class, 'geocode'])->name('geocode');
    Route::get('/roof', [SolarQuoteController::class, 'roof'])->middleware('throttle:solar_quote_insights')->name('roof');
    Route::post('/bill', [SolarQuoteController::class, 'bill'])->middleware('throttle:solar_quote_bill')->name('bill');
    Route::post('/estimate', [SolarQuoteController::class, 'estimate'])->name('estimate');
    Route::post('/save', [SolarQuoteController::class, 'save'])->middleware('throttle:solar_quote_save')->name('save');
});
