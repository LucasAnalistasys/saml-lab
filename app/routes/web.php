<?php

use App\Http\Controllers\SamlController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('home');
});

Route::get('/saml/login', [SamlController::class, 'login']);
Route::get('/saml/callback', [SamlController::class, 'callback']);
Route::get('/saml/logout', [SamlController::class, 'logout']);
Route::get('/saml/me', [SamlController::class, 'me']);
