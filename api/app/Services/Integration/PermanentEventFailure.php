<?php

namespace App\Services\Integration;

use RuntimeException;

/**
 * An event that can never be processed (unreadable, unknown version, missing fields):
 * retrying would only delay the events behind it, so it goes to the dead letters.
 */
final class PermanentEventFailure extends RuntimeException {}
