<?php

use App\Http\Controllers\SamlController;
use App\Http\Controllers\SamlRedeemController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function () {
    return view('home');
});

Route::get('/saml/login', [SamlController::class, 'login']);
Route::get('/saml/callback', [SamlController::class, 'callback']);
Route::get('/saml/logout', [SamlController::class, 'logout']);
Route::get('/saml/me', [SamlController::class, 'me']);
Route::post('/saml/redeem', SamlRedeemController::class)
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ]);
