<?php

use App\Http\Controllers\LocalStudioController as Studio;
use Illuminate\Support\Facades\Route;

Route::get('local-studio/source/{run}', [Studio::class, 'source'])->middleware('signed')->name('local.upscale.source');
Route::middleware('auth')->prefix('local-studio')->controller(Studio::class)->group(function () {
    Route::get('/', 'index')->name('local.index');
    Route::get('catalog', 'catalog');
    Route::get('models', 'models');
    Route::post('/', 'create')->middleware('throttle:30,1');
    Route::get('{project}', 'show');
    Route::patch('{project}', 'rename');
    Route::delete('{project}', 'destroy');
    Route::get('{project}/usage', 'usage');
    Route::get('{project}/asset/{id}/thumbnail', 'thumbnail');
    Route::get('{project}/archive', 'archive');
    Route::post('{project}/upload', 'upload')->middleware('throttle:60,1');
    Route::get('{project}/asset/{id}', 'file');
    Route::delete('{project}/asset/{id}', 'remove');
    Route::post('{project}/asset/{id}/upscale', 'upscale')->middleware('throttle:12,1');
    Route::post('{project}/generate', 'generate')->middleware('throttle:12,1');
    Route::post('{project}/prompts', 'prompts')->middleware('throttle:12,1');
    Route::post('{project}/run/{id}/{action}', 'action')->whereIn('action', ['resume', 'cancel', 'retry'])->middleware('throttle:30,1');
});
