<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;
use Laravel\Passport\Exceptions\AuthenticationException;
use Laravel\Passport\Exceptions\MissingScopeException;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * For /device routes: a Passport client credentials token with the badges:scan scope,
 * from a client that belongs to an organization and is not revoked.
 * The device is stored on the request as "scannerDevice".
 *
 * Always validates the bearer token with the OAuth server. Passport's own middleware
 * skips that check when a user is already authenticated on the request, which would let
 * a user session or a Sanctum token stand in for a device token.
 */
final class AuthenticateScannerDevice
{
    public const SCOPE = 'badges:scan';

    public function __construct(private readonly ResourceServer $server) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $token = AccessToken::fromPsrRequest($this->server->validateAuthenticatedRequest((new PsrHttpFactory)->createRequest($request)));
        } catch (OAuthServerException) {
            throw new AuthenticationException;
        }

        // Client credentials only: a token issued to a user is not a device
        if ($token->oauth_user_id !== null && $token->oauth_user_id !== $token->oauth_client_id) {
            throw new AuthenticationException;
        }

        if ($token->cant(self::SCOPE)) {
            throw new MissingScopeException(self::SCOPE);
        }

        /** @var Client|null $client */
        $client = Passport::client()->newQuery()->find($token->oauth_client_id);

        if (! $client || $client->revoked || $client->owner_type !== (new Organization)->getMorphClass()) {
            throw new AuthenticationException;
        }

        $request->attributes->set('scannerDevice', $client);

        return $next($request);
    }
}
