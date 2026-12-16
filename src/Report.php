<?php

declare(strict_types=1);

namespace Owl\QueryBudget;

/**
 * What one request did in SQL, and where it went over budget.
 */
final readonly class Report
{
    /**
     * @param  list<array{sql: string, count: int, time_ms: float}>  $duplicates  repeated query shapes, most repeated first
     * @param  array{sql: string, time_ms: float, connection: string}|null  $slowest
     * @param  list<string>  $violations
     */
    private function __construct(
        public Budget $budget,
        public int $queries,
        public float $timeMs,
        public int $maxRepetitions,
        public array $duplicates,
        public ?array $slowest,
        public array $violations,
    ) {}

    /**
     * @param  list<array{sql: string, time_ms: float, connection: string}>  $queries
     */
    public static function build(array $queries, Budget $budget): self
    {
        $time = 0.0;
        $slowest = null;
        $shapes = [];
        foreach ($queries as $query) {
            $time += $query['time_ms'];
            if ($slowest === null || $query['time_ms'] > $slowest['time_ms']) {
                $slowest = $query;
            }
            $shape = QueryRecorder::fingerprint($query['sql']);
            $shapes[$shape] ??= ['sql' => $shape, 'count' => 0, 'time_ms' => 0.0];
            $shapes[$shape]['count']++;
            $shapes[$shape]['time_ms'] += $query['time_ms'];
        }

        $duplicates = array_values(array_filter($shapes, static fn (array $shape): bool => $shape['count'] > 1));
        usort($duplicates, static fn (array $a, array $b): int => [$b['count'], $a['sql']] <=> [$a['count'], $b['sql']]);
        $duplicates = array_map(
            static fn (array $shape): array => [...$shape, 'time_ms' => round($shape['time_ms'], 2)],
            $duplicates,
        );
        $maxRepetitions = $shapes === [] ? 0 : max(array_column($shapes, 'count'));
        $count = count($queries);
        $time = round($time, 2);

        $violations = [];
        if ($budget->queries !== null && $count > $budget->queries) {
            $violations[] = "{$count} queries (budget {$budget->queries})";
        }
        if ($budget->timeMs !== null && $time > $budget->timeMs) {
            $violations[] = sprintf('%s ms in SQL (budget %s ms)', self::number($time), self::number($budget->timeMs));
        }
        if ($budget->duplicates !== null && $maxRepetitions > $budget->duplicates) {
            $violations[] = "one query repeated {$maxRepetitions} times (budget {$budget->duplicates})";
        }

        return new self($budget, $count, $time, $maxRepetitions, $duplicates, $slowest, $violations);
    }

    public function exceeded(): bool
    {
        return $this->violations !== [];
    }

    public function summary(): string
    {
        return implode(', ', $this->violations);
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return [
            'X-Query-Budget-Status' => $this->exceeded() ? 'exceeded' : 'ok',
            'X-Query-Budget-Queries' => $this->queries.'/'.($this->budget->queries ?? '-'),
            'X-Query-Budget-Time-Ms' => self::number($this->timeMs).'/'.($this->budget->timeMs === null ? '-' : self::number($this->budget->timeMs)),
            'X-Query-Budget-Duplicates' => $this->maxRepetitions.'/'.($this->budget->duplicates ?? '-'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'queries' => $this->queries,
            'time_ms' => $this->timeMs,
            'max_repetitions' => $this->maxRepetitions,
            'budget' => [
                'queries' => $this->budget->queries,
                'time_ms' => $this->budget->timeMs,
                'duplicates' => $this->budget->duplicates,
            ],
            'violations' => $this->violations,
            'duplicates' => array_slice($this->duplicates, 0, 5),
            'slowest' => $this->slowest,
        ];
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
