<?php

namespace App\Http\Middleware;

use App\Models\Team;
use App\WebhookSignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyWebhookSignature
{
    /**
     * Finds the team of the URL and checks that it was the one to sign the request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $teamId = $request->route('team');
        $team = is_string($teamId) && ctype_digit($teamId) ? Team::find($teamId) : null;

        // An unknown team gets the same answer as a wrong signature.
        abort_unless($team !== null && WebhookSignature::isValid(
            $team->webhook_secret,
            $request->header('webhook-id', ''),
            $request->header('webhook-timestamp', ''),
            $request->getContent(),
            $request->header('webhook-signature', ''),
        ), 401, 'Invalid signature.');

        $request->attributes->set('team', $team);

        return $next($request);
    }
}
