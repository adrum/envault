<?php

use App\Support\CliEnvironment;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\VaultTokenAuth;
use App\Http\Controllers\Api\VaultController;
use App\Http\Controllers\Api\V2\CliController;
use App\Http\Controllers\Api\SetupAppController;
use Laravel\Passport\Http\Middleware\CheckToken;
use App\Http\Controllers\Api\UpdateAppController;
use App\Http\Middleware\RejectPersonalAccessTokens;

Route::get('version', fn () => response()->json(['version' => config('app.version', '2.0.0')]));

// Envault CLI after `envault login`: OAuth tokens with the cli:read scope only.
// Tells the CLI how to sign in. Public: it holds no secrets, only the CLI's
// public client id and the device-flow endpoints.
Route::get('v2/cli', [CliController::class, 'signIn'])->middleware('throttle:30,1');

Route::prefix('v2')
    ->middleware(['auth:api', RejectPersonalAccessTokens::class, CheckToken::using(CliEnvironment::SCOPE), 'throttle:120,1'])
    ->group(function () {
        Route::get('user', [CliController::class, 'user']);
        Route::get('apps', [CliController::class, 'apps']);
        Route::get('apps/{app}/environments/{environment}/variables', [CliController::class, 'variables']);
    });

Route::prefix('v1')->group(function () {
    // Legacy Envault CLI endpoints
    Route::post('apps/{app}/setup/{token}', SetupAppController::class);
    Route::post('apps/{app}/update', UpdateAppController::class)->middleware('auth:sanctum');

    // Vault-compatible KV v2 API
    Route::get('sys/health', [VaultController::class, 'health']);

    Route::middleware(VaultTokenAuth::class)->group(function () {
        Route::get('auth/token/lookup-self', [VaultController::class, 'tokenLookup']);
        Route::get('secret/data/{path}', [VaultController::class, 'readSecret'])->where('path', '.*');
        Route::get('secret/metadata/{path?}', [VaultController::class, 'listSecrets'])->where('path', '.*');
    });
});
