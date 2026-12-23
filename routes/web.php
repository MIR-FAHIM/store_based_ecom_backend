<?php

use App\Http\Controllers\McpOAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Where Claude looks up how to sign in. With and without the path of this app:
// the root .htaccess passes /.well-known/oauth-* requests here too.
Route::withoutMiddleware('web')->group(function () {
    Route::get('/.well-known/oauth-protected-resource/{path?}', [McpOAuthController::class, 'resourceMetadata'])->where('path', '.*');
    Route::get('/.well-known/oauth-authorization-server/{path?}', [McpOAuthController::class, 'serverMetadata'])->where('path', '.*');
    Route::get('/.well-known/openid-configuration/{path?}', [McpOAuthController::class, 'serverMetadata'])->where('path', '.*');
});
