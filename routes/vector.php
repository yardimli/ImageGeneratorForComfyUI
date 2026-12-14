<?php

use App\Http\Controllers\VectorController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('vector')->controller(VectorController::class)->group(function () {
    Route::get('/', 'index')->name('vector.index');
    Route::post('/', 'create')->middleware('throttle:30,1');
    Route::get('/{project}', 'show');
    Route::post('/{project}/run', 'generate')->middleware('throttle:12,1');
    Route::post('/{project}/runs/{run}/review', 'review');
    Route::post('/{project}/runs/{run}/repair', 'repair')->middleware('throttle:12,1');
    Route::post('/{project}/edit', 'edit')->middleware('throttle:30,1');
    Route::get('/{project}/version/{version}', 'version');
    Route::get('/{project}/file/{version}/{type}', 'file');
    Route::get('/{project}/image/{run}/{number}', 'image');
    Route::get('/{project}/archive', 'archive');
    Route::post('/{project}/clean', 'clean');
    Route::post('/{project}/sync', 'sync');
});
