<?php

use App\Http\Controllers\Api\V1\ClientAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Standard OAuth 2.0 / OIDC Routes for Google, Facebook, and Apple (iCloud)
Route::get('/auth/{provider}/redirect', [ClientAuthController::class, 'oauthRedirect'])
    ->whereIn('provider', ['google', 'facebook', 'apple'])
    ->name('oauth.redirect');

Route::match(['get', 'post'], '/auth/{provider}/callback', [ClientAuthController::class, 'oauthCallback'])
    ->whereIn('provider', ['google', 'facebook', 'apple'])
    ->name('oauth.callback');
