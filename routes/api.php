<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PoyTransactionController;
use App\Http\Controllers\PoyTransactionCp3Controller;

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

// ===============================
// TEST & MASTER — DISABLE SEMENTARA
// ===============================
// Route::get('/poy-transactions/test-connection', [PoyTransactionController::class, 'testConnection']);
// Route::get('/poy-transactions', [PoyTransactionController::class, 'index']);
// Route::get('/poy-transactions/count', [PoyTransactionController::class, 'count']);
// Route::get('/poy-transactions/merge', [PoyTransactionController::class, 'getMerge']);
// Route::get('/poy-transactions/boxes', [PoyTransactionController::class, 'getTrackingBox']);

// ===============================
// TRANSACTION — DISABLE SEMENTARA
// ===============================
// Route::post('/poy-transactions-fast', [PoyTransactionController::class, 'storebaru'])
//     ->middleware('throttle:fast-scan');

// Route::post('/poy-transactions-fastbaru', [PoyTransactionController::class, 'storefastbaru'])
//     ->middleware('throttle:fast-scan');

// Route::post('/poy-transactions-reprocess-fast', [PoyTransactionController::class, 'reprocessFast'])
//     ->middleware('throttle:fast-scan');

// Route::post('/poy-transactions-reprocess-fast-adv', [PoyTransactionController::class, 'reprocessFastAdvanced'])
//     ->middleware('throttle:fast-scan');


// ===============================
// CP3 — AKTIF
// Semua route CP3 (GET, session, dan scan) memakai SATU limiter
// longgar 'fast-scan'. Limiter bawaan 'throttle:api' (60/menit per IP)
// dilepas dari grup ini supaya scan tidak terputus oleh error 429.
// ===============================
Route::withoutMiddleware('throttle:api')
    ->middleware('throttle:fast-scan')
    ->group(function () {

        // Test & data master
        Route::get('/poy-transactions-cp3/test-connection', [PoyTransactionCp3Controller::class, 'testConnection']);
        Route::get('/poy-transactions-cp3', [PoyTransactionCp3Controller::class, 'index']);
        Route::get('/poy-transactions-cp3/count', [PoyTransactionCp3Controller::class, 'count']);
        Route::get('/poy-transactions-cp3/merge', [PoyTransactionCp3Controller::class, 'getMerge']);
        Route::get('/poy-transactions-cp3/boxes', [PoyTransactionCp3Controller::class, 'getTrackingBox']);

        // Session packing (dipakai bersama semua device)
        Route::get('/poy-transactions-cp3/session', [PoyTransactionCp3Controller::class, 'getSession']);
        Route::post('/poy-transactions-cp3/session', [PoyTransactionCp3Controller::class, 'startSession']);
        Route::post('/poy-transactions-cp3/session/end', [PoyTransactionCp3Controller::class, 'endSession']);

        // Scan
        Route::post('/poy-transactions-cp3-fastbaru', [PoyTransactionCp3Controller::class, 'storefastbaru']);
        Route::post('/poy-transactions-cp3-reprocess-fast-adv', [PoyTransactionCp3Controller::class, 'reprocessFastAdvanced']);
    });