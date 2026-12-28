<?php

use App\Http\Controllers\AlexaSkillController;
use App\Http\Middleware\VerifyAlexaRequest;
use Illuminate\Support\Facades\Route;

Route::post('/alexa', [AlexaSkillController::class, 'handle'])
    ->middleware(VerifyAlexaRequest::class)
    ->name('api.alexa');
