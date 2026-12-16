<?php

declare(strict_types=1);

namespace Owl\QueryBudget;

/**
 * Collects the queries of the request being measured. Registered as a
 * singleton and fed by one QueryExecuted listener, so long-running workers
 * do not stack listeners.
 */
final class QueryRecorder
{
    private bool $recording = false;

    /** @var list<array{sql: string, time_ms: float, connection: string}> */
    private array $queries = [];

    /** @var list<string> */
    private array $ignored = [];

    /**
     * @param  list<string>  $ignoredPatterns  regular expressions of statements to skip
     */
    public function start(array $ignoredPatterns = []): void
    {
        $this->recording = true;
        $this->queries = [];
        $this->ignored = $ignoredPatterns;
    }

    public function isRecording(): bool
    {
        return $this->recording;
    }

    public function record(string $sql, ?float $timeMs, string $connection): void
    {
        if (! $this->recording) {
            return;
        }
        foreach ($this->ignored as $pattern) {
            if (preg_match($pattern, $sql) === 1) {
                return;
            }
        }
        $this->queries[] = ['sql' => $sql, 'time_ms' => $timeMs ?? 0.0, 'connection' => $connection];
    }

    public function stop(Budget $budget): Report
    {
        $report = Report::build($this->queries, $budget);
        $this->recording = false;
        $this->queries = [];
        $this->ignored = [];

        return $report;
    }

    /**
     * Reduces a statement to its shape, so the same query run with other
     * values, or with a longer IN list, counts as a repetition.
     */
    public static function fingerprint(string $sql): string
    {
        $shape = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
        $shape = preg_replace("/'(?:[^']|'')*'/", '?', $shape) ?? $shape;
        $shape = preg_replace('/(?<![\w"`.$])\d+(?:\.\d+)?(?![\w"`])/', '?', $shape) ?? $shape;
        $shape = preg_replace('/\(\s*\?(?:\s*,\s*\?)*\s*\)/', '(?)', $shape) ?? $shape;

        return $shape;
    }
}
