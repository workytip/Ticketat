<?php

namespace App\Services;

use App\Exceptions\Badge\InvalidBadgeException;
use App\Models\Registration;
use RuntimeException;

/**
 * Signs and verifies the content of badge QR codes with Ed25519.
 *
 *   TK1.{reference}.{eventId}.{signature}
 *   TK1.TK-7Q2M9XKA.42.Xq3...   (signature: 64 bytes, base64url, 86 characters)
 *
 * Asymmetric on purpose: the API signs with the secret key; scanners only need the public
 * key to check a badge, even offline, and a leaked public key cannot forge badges.
 * The reference alone is not enough to enter: without the signature it cannot be faked
 * from a guessed or copied reference.
 */
final class BadgeSigner
{
    private const VERSION = 'TK1';

    public function sign(Registration $registration): string
    {
        $message = $this->message($registration->reference, $registration->event_id);

        return $message.'.'.self::base64url(sodium_crypto_sign_detached($message, $this->key('secret_key', SODIUM_CRYPTO_SIGN_SECRETKEYBYTES)));
    }

    /**
     * @return array{reference: string, event_id: int}
     *
     * @throws InvalidBadgeException for anything that is not a valid, untampered badge
     */
    public function verify(string $payload): array
    {
        $parts = explode('.', trim($payload));

        if (count($parts) !== 4 || $parts[0] !== self::VERSION || ! ctype_digit($parts[2])) {
            throw new InvalidBadgeException;
        }

        [, $reference, $eventId, $signature] = $parts;
        $signature = self::base64urlDecode($signature);

        if ($signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $this->message($reference, (int) $eventId), $this->key('public_key', SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES))) {
            throw new InvalidBadgeException;
        }

        return ['reference' => $reference, 'event_id' => (int) $eventId];
    }

    public function publicKey(): string
    {
        return (string) config('badges.public_key');
    }

    /**
     * @return array{secret: string, public: string} base64 keys for .env
     */
    public static function generateKeys(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ];
    }

    private function message(string $reference, int $eventId): string
    {
        return self::VERSION.'.'.$reference.'.'.$eventId;
    }

    private function key(string $name, int $length): string
    {
        $key = base64_decode((string) config("badges.{$name}"), true);

        if ($key === false || strlen($key) !== $length) {
            throw new RuntimeException("badges.{$name} is missing or invalid. Run: php artisan badges:keys");
        }

        return $key;
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64urlDecode(string $text): ?string
    {
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
