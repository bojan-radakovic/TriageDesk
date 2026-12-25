<?php

use App\Http\Controllers\InboundMessageController;
use App\Http\Controllers\TicketController;
use App\Http\Middleware\VerifyWebhookSignature;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

Route::post('inbound/{team}', InboundMessageController::class)->middleware(VerifyWebhookSignature::class);

Route::middleware(['auth:sanctum', CheckAbilities::class.':api'])->group(function (): void {
    Route::get('tickets/{ticket}', [TicketController::class, 'show'])->whereNumber('ticket')->can('view', 'ticket');
});
