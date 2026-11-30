<?php

namespace App\Services\Integration;

use App\Services\Integration\Handlers\RecordCheckIn;

/**
 * Integration events the API receives from other services, by type and version
 * (`php artisan integration:consume`). Types the API does not handle are skipped (and
 * acknowledged), so other services can add types freely. A version it does not know goes
 * to the dead letters instead of being guessed.
 */
final class Inbox
{
    /** Someone entered, recorded by the Go check-in service. */
    public const ATTENDEE_CHECKED_IN = 'attendee.checked_in';

    /** @var array<string, array<int, class-string>> */
    private const HANDLERS = [
        self::ATTENDEE_CHECKED_IN => [1 => RecordCheckIn::class],
    ];

    /**
     * @param  array<string, mixed>  $envelope
     *
     * @throws PermanentEventFailure
     */
    public function handle(array $envelope): void
    {
        $versions = self::HANDLERS[$envelope['type']] ?? null;

        if ($versions === null) {
            return;
        }

        $handler = $versions[$envelope['version']] ?? throw new PermanentEventFailure("{$envelope['type']} version {$envelope['version']} is not supported");

        app($handler)($envelope['payload']);
    }
}
