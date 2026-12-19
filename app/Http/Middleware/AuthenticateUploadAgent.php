<?php

namespace App\Http\Middleware;

use App\Mcp\UploadConnection;
use BWH\Auth\OAuth\Server\OAuthProtectedResource;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
        try {
            [$owner, $grant] = $this->connection->authenticate($request->bearerToken());
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 401 || ! config('bherila-auth.upload_agent.enabled')) {
                throw $error;
            }

            return OAuthProtectedResource::unauthorizedResponse($request->bearerToken() ? 'invalid_token' : null, scopes: config('bherila-auth.oauth_server.scopes'))
                ->header('Access-Control-Expose-Headers', 'WWW-Authenticate');
        }
        // OAuth access tokens are audience-bound to the original resource.
        abort_if($request->is('api/mcp/code') && str_starts_with($grant, 'oauth:'), 401);
        $request->attributes->set('upload_agent_grant', $grant);
        $request->setUserResolver(static fn () => $owner);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
