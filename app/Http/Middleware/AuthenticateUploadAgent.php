<?php

namespace App\Http\Middleware;

use App\Mcp\UploadConnection;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateUploadAgent
{
    public function __construct(private UploadConnection $connection) {}

    public function handle(Request $request, Closure $next): Response
    {
        // One JSON-RPC object per request. Reject batches before MCP dispatch,
        // including one-item arrays, so one throttle charge buys one operation.
        $body = $request->getContent();
        abort_unless($request->isJson(), 415);
        abort_if(strlen($body) > 65536, 413);
        if (! str_starts_with(ltrim($body), '{')) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => [
                'code' => -32600, 'message' => 'Send one JSON-RPC object per request.',
            ]], 400);
        }
        $owner = $this->connection->authenticate($request->bearerToken());
        $request->setUserResolver(static fn () => $owner);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
