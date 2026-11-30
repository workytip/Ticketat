<?php

namespace App\Services;

use App\Exceptions\Badge\CheckInClosedException;
use App\Models\Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Passport\Client;
use RuntimeException;

/**
 * Issues gate passes: what lets a gate member or a scanner device check people in to one
 * event at the Go check-in service (ADR 0007), without that service asking the API.
 *
 * A pass is a JWT signed with Ed25519 ("alg": "EdDSA", RFC 8037):
 *
 *   {"iss": "ticketat-api", "aud": "ticketat-checkin", "sub": "member:12" | "device:{client id}",
 *    "name": "Omar Hassan", "org": 3, "event": 42, "iat": ..., "exp": ...}
 *
 * The format is pinned by contracts/gate-passes-v1.json, tested here and in Go.
 */
final class GatePassIssuer
{
    public const ISSUER = 'ticketat-api';

    public const AUDIENCE = 'ticketat-checkin';

    /**
     * @param  User|Client  $scanner  A member allowed to check people in, or a scanner device
     * @return array{token: string, expiresAt: CarbonImmutable}
     *
     * @throws CheckInClosedException when check-in for this event is over (or it is not published)
     */
    public function issue(Event $event, User|Client $scanner): array
    {
        $now = CarbonImmutable::now();
        $expiresAt = min($now->addMinutes(config('gate_passes.ttl_minutes')), $event->ends_at->toImmutable());

        if (! $event->isPublished() || $expiresAt <= $now) {
            throw new CheckInClosedException;
        }

        $token = $this->sign([
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => $scanner instanceof User ? "member:{$scanner->id}" : "device:{$scanner->getKey()}",
            'name' => $scanner->name,
            'org' => $event->organization_id,
            'event' => $event->id,
            'iat' => $now->getTimestamp(),
            'exp' => $expiresAt->getTimestamp(),
        ]);

        return ['token' => $token, 'expiresAt' => $expiresAt];
    }

    /**
     * Encodes and signs the claims (deterministic: Ed25519 signatures do not use randomness).
     *
     * @param  array<string, mixed>  $claims
     */
    public function sign(array $claims): string
    {
        $message = self::base64url(self::json(['alg' => 'EdDSA', 'typ' => 'JWT'])).'.'.self::base64url(self::json($claims));

        return $message.'.'.self::base64url(sodium_crypto_sign_detached($message, $this->secretKey()));
    }

    public function publicKey(): string
    {
        return (string) config('gate_passes.public_key');
    }

    /**
     * @return array{secret: string, public: string} base64 keys for .env
     */
    public static function generateKeys(): array
    {
        return BadgeSigner::generateKeys();
    }

    private function secretKey(): string
    {
        $key = base64_decode((string) config('gate_passes.secret_key'), true);

        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('gate_passes.secret_key is missing or invalid. Run: php artisan gate-passes:keys');
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
