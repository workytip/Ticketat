<?php

namespace App\Services\Payments;

use Carbon\CarbonImmutable;

/**
 * A provider webhook translated to what Ticketat cares about. Each gateway maps its own
 * event names (checkout.session.completed, TRANSACTION...) to one of the outcomes.
 */
final readonly class WebhookEvent
{
    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** Any other provider event: recorded, not acted on. */
    public const IGNORED = 'ignored';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $outcome,
        public string $type,
        public ?string $checkoutReference,
        public ?string $gatewayPaymentId,
        public CarbonImmutable $occurredAt,
        public array $payload,
        public ?string $failureReason = null,
    ) {}
}
