<?php

namespace App\Services;

use App\Models\Registration;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * What goes on a printed badge: the person, their ticket and seat, and a signed QR code.
 * The frontend lays it out and prints it.
 */
final class BadgeService
{
    public function __construct(private readonly BadgeSigner $signer) {}

    /**
     * @return array<string, mixed>
     */
    public function badge(Registration $registration): array
    {
        // loadMissing: load only the relations not already loaded (the controller may have)
        $registration->loadMissing('event.venue', 'ticketType', 'seatAssignment.seat.section', 'host');
        $event = $registration->event;
        $payload = $this->signer->sign($registration);
        $seat = $registration->seatAssignment?->seat;

        return [
            'reference' => $registration->reference,
            'name' => $registration->name,
            'company' => $registration->company,
            'jobTitle' => $registration->job_title,
            'ticketType' => $registration->ticketType->name,
            'seat' => $seat ? ['section' => $seat->section->name, 'label' => $seat->label] : null,
            'guestOf' => $registration->host?->name,
            'event' => [
                'title' => $event->title,
                'startsAt' => $event->starts_at->toIso8601String(),
                'timezone' => $event->timezone,
                'venue' => $event->venue->name,
            ],
            'qr' => [
                'payload' => $payload,
                'svg' => $this->qrSvg($payload),
            ],
        ];
    }

    /**
     * The QR code as SVG (vector): sharp at any print size, and small. 240 px, margin 2.
     */
    private function qrSvg(string $payload): string
    {
        return (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd)))->writeString($payload);
    }
}
