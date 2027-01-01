<?php

use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\ConflictController;
use App\Http\Controllers\Api\FeedController;
use App\Http\Controllers\Api\PropertyController;
use Illuminate\Support\Facades\Route;

/*
 * Every route here needs the token and is rate limited; both are set on the `api` group in
 * `bootstrap/app.php`.
 */
Route::controller(PropertyController::class)->group(function (): void {
    Route::get('properties', 'index')->name('properties.index');
    Route::post('properties', 'store')->name('properties.store');
    Route::get('properties/{property}', 'show')->whereNumber('property')->name('properties.show');
    Route::patch('properties/{property}', 'update')->whereNumber('property')->name('properties.update');
    Route::delete('properties/{property}', 'destroy')->whereNumber('property')->name('properties.destroy');
});

Route::controller(FeedController::class)->group(function (): void {
    Route::get('properties/{property}/feeds', 'index')->whereNumber('property')->name('properties.feeds.index');
    Route::post('properties/{property}/feeds', 'store')->whereNumber('property')->name('properties.feeds.store');
    Route::get('feeds/{feed}', 'show')->whereNumber('feed')->name('feeds.show');
    Route::patch('feeds/{feed}', 'update')->whereNumber('feed')->name('feeds.update');
    Route::delete('feeds/{feed}', 'destroy')->whereNumber('feed')->name('feeds.destroy');
});

Route::get('properties/{property}/bookings', [BookingController::class, 'index'])
    ->whereNumber('property')->name('properties.bookings.index');
Route::get('properties/{property}/conflicts', [ConflictController::class, 'index'])
    ->whereNumber('property')->name('properties.conflicts.index');
