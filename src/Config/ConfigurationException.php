<?php

declare(strict_types=1);

namespace App\Config;

use RuntimeException;

/**
 * Thrown when required runtime or database configuration is missing or invalid.
 */
final class ConfigurationException extends RuntimeException
{
}
