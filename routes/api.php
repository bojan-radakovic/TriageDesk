<?php

use App\Http\Controllers\InboundMessageController;
use App\Http\Controllers\ReplyController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\UsageController;
use App\Http\Middleware\VerifyWebhookSignature;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

Route::post('inbound/{team}', InboundMessageController::class)->middleware(VerifyWebhookSignature::class);

Route::middleware(['auth:sanctum', CheckAbilities::class.':api'])->group(function (): void {
    Route::get('tickets', [TicketController::class, 'index']);
    Route::get('tickets/{ticket}', [TicketController::class, 'show'])->whereNumber('ticket')->can('view', 'ticket');
    Route::patch('tickets/{ticket}', [TicketController::class, 'update'])->whereNumber('ticket')->can('update', 'ticket');
    Route::post('tickets/{ticket}/reply', ReplyController::class)->whereNumber('ticket')->can('update', 'ticket');
    Route::get('usage', UsageController::class);
});
