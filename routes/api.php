<?php

use App\Support\CliEnvironment;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\VaultTokenAuth;
use App\Http\Controllers\Api\VaultController;
use App\Http\Controllers\Api\V2\CliController;
use App\Http\Controllers\Api\SetupAppController;
use Laravel\Passport\Http\Middleware\CheckToken;
use App\Http\Controllers\Api\UpdateAppController;
use App\Http\Controllers\Api\V2\CliWriteController;
use App\Http\Middleware\RejectPersonalAccessTokens;
use Laravel\Passport\Http\Middleware\CheckTokenForAnyScope;

Route::get('version', fn () => response()->json(['version' => config('app.version', '2.0.0')]));

// Envault CLI after `envault login`: OAuth tokens from the CLI's own client,
// always with cli:read and, if the person allowed it, cli:write.
// Tells the CLI how to sign in. Public: it holds no secrets, only the CLI's
// public client id and the device-flow endpoints.
Route::get('v2/cli', [CliController::class, 'signIn'])->middleware('throttle:30,1');

Route::prefix('v2')
    ->middleware(['auth:api', RejectPersonalAccessTokens::class, CheckToken::using(CliEnvironment::SCOPE), 'throttle:120,1'])
    ->group(function () {
        Route::get('user', [CliController::class, 'user']);
        Route::get('apps', [CliController::class, 'apps']);
        Route::get('apps/{app}/environments/{environment}/variables', [CliController::class, 'variables']);
        Route::get('apps/{app}/environments/{environment}/keys', [CliController::class, 'keys']);
        Route::get('environment-types', [CliController::class, 'environmentTypes']);
        Route::get('proposals', [CliController::class, 'proposals']);
        Route::get('proposals/{proposal}', [CliController::class, 'proposal']);

        // Changes need cli:write (applied directly) or cli:propose (queued for
        // approval in the web app), chosen when the person approves the sign-in.
        Route::middleware(CheckTokenForAnyScope::using(CliEnvironment::WRITE_SCOPE, CliEnvironment::PROPOSE_SCOPE))->group(function () {
            Route::post('apps/{app}/environments', [CliWriteController::class, 'createEnvironment']);
            Route::put('apps/{app}/environments/{environment}/variables/{key}', [CliWriteController::class, 'set']);
            Route::post('apps/{app}/environments/{environment}/variables/{key}/test', [CliWriteController::class, 'test']);
            Route::post('apps/{app}/environments/{environment}/generate', [CliWriteController::class, 'generate']);
            Route::post('apps/{app}/environments/{environment}/import', [CliWriteController::class, 'import']);
            Route::post('apps/{app}/environments/{environment}/push', [CliWriteController::class, 'push']);
        });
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
