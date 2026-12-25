<?php

use App\Mcp\TicketServer;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

Mcp::web('mcp', TicketServer::class)
    ->middleware(['auth:sanctum', CheckForAnyAbility::class.':mcp:read,mcp:write', 'throttle:mcp']);
