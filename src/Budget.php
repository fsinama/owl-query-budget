<?php

declare(strict_types=1);

namespace Owl\QueryBudget;

use InvalidArgumentException;

/**
 * Limits of one request. A null limit is not enforced.
 */
final readonly class Budget
{
    public function __construct(
        public ?int $queries = null,
        public ?float $timeMs = null,
        public ?int $duplicates = null,
    ) {
        foreach (['queries' => $queries, 'time_ms' => $timeMs, 'duplicates' => $duplicates] as $name => $value) {
            if ($value !== null && $value < 0) {
                throw new InvalidArgumentException("The {$name} budget must be zero or more, got {$value}.");
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(
            self::toInt($config['queries'] ?? null, 'queries'),
            self::toFloat($config['time_ms'] ?? null, 'time_ms'),
            self::toInt($config['duplicates'] ?? null, 'duplicates'),
        );
    }

    /**
     * Applies middleware parameters over this budget. An empty string or "-"
     * keeps the current limit, "off" removes it.
     */
    public function withOverrides(?string $queries, ?string $timeMs, ?string $duplicates): self
    {
        return new self(
            self::keeps($queries) ? $this->queries : self::toInt(self::off($queries), 'queries'),
            self::keeps($timeMs) ? $this->timeMs : self::toFloat(self::off($timeMs), 'time_ms'),
            self::keeps($duplicates) ? $this->duplicates : self::toInt(self::off($duplicates), 'duplicates'),
        );
    }

    private static function keeps(?string $value): bool
    {
        return $value === null || $value === '' || $value === '-';
    }

    private static function off(?string $value): ?string
    {
        return $value === 'off' ? null : $value;
    }

    private static function toInt(mixed $value, string $name): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            return (int) $value;
        }

        throw new InvalidArgumentException("The {$name} budget must be a whole number or null.");
    }

    private static function toFloat(mixed $value, string $name): ?float
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }

        throw new InvalidArgumentException("The {$name} budget must be a number or null.");
    }
}
