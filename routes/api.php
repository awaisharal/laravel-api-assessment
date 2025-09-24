<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ReportController;

// Route::get('/user', function (Request $request) {
//     return $request->user();
// })->middleware('auth:sanctum');

Route::post('/reports/generate', [ReportController::class, 'generate']);
Route::get('/reports/columns', [ReportController::class, 'getColumns']);
Route::get('/reports/{id}', [ReportController::class, 'show']);
Route::get('/reports/{id}/download', [ReportController::class, 'download']);