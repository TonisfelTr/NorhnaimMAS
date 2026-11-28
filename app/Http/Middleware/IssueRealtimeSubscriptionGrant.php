<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\RealtimeSubscriptionAccess;
use App\Support\RealtimeSubscriptionGrant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class IssueRealtimeSubscriptionGrant
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!in_array($request->route()?->uri(), [
            'broadcasting/auth', 'patient/notifications/broadcasting/auth', 'laboratory/broadcasting/auth',
        ], true)) return $next($request);

        $channel = $request->input('channel_name');
        if (!is_string($channel) || !RealtimeSubscriptionAccess::protects($channel)) return $next($request);
        $socket = $request->input('socket_id');
        $user = $request->user('web');
        abort_unless($user instanceof User && is_string($socket) && RealtimeSubscriptionGrant::validSocket($socket), 403);
        abort_unless(RealtimeSubscriptionAccess::owner($channel) === (string) $user->getKey(), 403);

        // The normal Laravel broadcaster must successfully authorize the channel first.
        $response = $next($request);
        if ($response->getStatusCode() !== 200) return $response;
        $body = json_decode((string) $response->getContent(), true);
        abort_unless(is_array($body) && is_string($body['auth'] ?? null) && $body['auth'] !== '', 403);
        abort_unless(RealtimeSubscriptionGrant::issue(
            (string) config('broadcasting.connections.reverb.app_id'), $socket, $channel, (string) $user->getKey()
        ), 403);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
