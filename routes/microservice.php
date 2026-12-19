<?php

use Illuminate\Support\Facades\Route;
use Jurager\Microservice\Http\Controllers\LogController;
use Jurager\Microservice\Http\Controllers\ManifestController;

Route::get('/microservice/manifest', [ManifestController::class, 'show']);
Route::get('/microservice/logs', LogController::class);
