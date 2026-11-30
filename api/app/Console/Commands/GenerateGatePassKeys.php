<?php

namespace App\Console\Commands;

use App\Services\GatePassIssuer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints a new Ed25519 key pair for gate passes, ready to paste into .env.
 * Changing the keys only logs the scanners out: they get a new pass from the API.
 */
#[Signature('gate-passes:keys')]
#[Description('Generate the Ed25519 key pair that signs gate passes for the check-in service')]
final class GenerateGatePassKeys extends Command
{
    public function handle(): int
    {
        $keys = GatePassIssuer::generateKeys();

        $this->line("GATE_PASS_SECRET_KEY={$keys['secret']}");
        $this->line("GATE_PASS_PUBLIC_KEY={$keys['public']}");
        $this->newLine();
        $this->warn('Add these to .env. The check-in service reads the public key at start-up.');

        return self::SUCCESS;
    }
}
