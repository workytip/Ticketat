<?php

namespace App\Console\Commands;

use App\Services\BadgeSigner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints a new Ed25519 key pair for badge QR codes, ready to paste into .env.
 * Changing the keys invalidates every badge already issued.
 */
#[Signature('badges:keys')]
#[Description('Generate the Ed25519 key pair that signs badge QR codes')]
final class GenerateBadgeKeys extends Command
{
    public function handle(): int
    {
        $keys = BadgeSigner::generateKeys();

        $this->line("BADGE_SECRET_KEY={$keys['secret']}");
        $this->line("BADGE_PUBLIC_KEY={$keys['public']}");
        $this->newLine();
        $this->warn('Add these to .env. Changing them makes every issued badge invalid.');

        return self::SUCCESS;
    }
}
