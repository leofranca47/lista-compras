<?php

use App\Http\Controllers\AlexaSkillController;
use App\Http\Middleware\VerifyAlexaRequest;
use Illuminate\Support\Facades\Route;

Route::post('/alexa', [AlexaSkillController::class, 'handle'])
    ->withoutMiddleware('throttle:api')
    ->middleware([VerifyAlexaRequest::class, 'throttle:alexa'])
    ->name('api.alexa');
