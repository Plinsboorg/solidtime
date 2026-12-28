<?php

declare(strict_types=1);

namespace App\Service\Plan;

use Exception;

/**
 * The message of this exception is shown to the owner of the calendar, so it must never contain the feed URL.
 */
class IcsFetchException extends Exception {}
