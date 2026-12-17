<?php

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

use App\Http\Controllers\Webhooks\BrevoMailWebhookController;
use App\Http\Controllers\Webhooks\SesMailWebhookController;
use App\Http\Middleware\AuthenticateUploadAgent;
use App\Mcp\UploadServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Mail provider delivery reports. Stateless, authenticated per provider, and
// disabled (404) until their secret or topic is configured. A shared Brevo
// account sends every app's events from a few addresses, so the limit is high.
Route::middleware('throttle:1200,1,mail-webhooks')->prefix('webhooks/mail')->group(function (): void {
    Route::post('/brevo', BrevoMailWebhookController::class)->name('webhooks.mail.brevo');
    Route::post('/ses', SesMailWebhookController::class)->name('webhooks.mail.ses');
});

// Apply the outer limit to the SDK's GET and DELETE responses as well.
Route::middleware('throttle:upload-agent-ip')->group(function (): void {
    Mcp::web('/mcp/uploads', UploadServer::class)
        ->middleware([AuthenticateUploadAgent::class, 'throttle:upload-agent']);
});
