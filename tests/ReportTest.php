<?php

declare(strict_types=1);

namespace Owl\QueryBudget\Tests;

use InvalidArgumentException;
use Owl\QueryBudget\Budget;
use Owl\QueryBudget\QueryRecorder;
use Owl\QueryBudget\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shapes(): iterable
    {
        yield 'bindings are kept' => ['select * from "users" where "id" = ?', 'select * from "users" where "id" = ?'];
        yield 'whitespace' => ["select *\n  from users\twhere id = ?", 'select * from users where id = ?'];
        yield 'in lists of any length' => ['select * from users where id in (?, ?, ?)', 'select * from users where id in (?)'];
        yield 'inline numbers' => ['select * from users where id = 42 limit 10', 'select * from users where id = ? limit ?'];
        yield 'inline strings' => ["select * from users where name = 'O''Brien'", 'select * from users where name = ?'];
        yield 'identifiers with digits' => ['select col1 from "table2" where t1.id = 3', 'select col1 from "table2" where t1.id = ?'];
    }

    #[Test]
    #[DataProvider('shapes')]
    public function it_reduces_a_statement_to_its_shape(string $sql, string $expected): void
    {
        $this->assertSame($expected, QueryRecorder::fingerprint($sql));
    }

    #[Test]
    public function it_totals_queries_time_and_repetitions(): void
    {
        $report = Report::build([
            ['sql' => 'select * from posts', 'time_ms' => 1.25, 'connection' => 'pgsql'],
            ['sql' => 'select * from comments where post_id = ?', 'time_ms' => 0.5, 'connection' => 'pgsql'],
            ['sql' => 'select * from comments where post_id = ?', 'time_ms' => 4.105, 'connection' => 'pgsql'],
        ], new Budget(queries: 2, timeMs: 5.0, duplicates: 1));

        $this->assertSame(3, $report->queries);
        $this->assertSame(5.86, $report->timeMs);
        $this->assertSame(2, $report->maxRepetitions);
        $this->assertSame(4.105, $report->slowest['time_ms'] ?? null);
        $this->assertSame([
            '3 queries (budget 2)',
            '5.86 ms in SQL (budget 5 ms)',
            'one query repeated 2 times (budget 1)',
        ], $report->violations);
        $this->assertSame([
            'X-Query-Budget-Status' => 'exceeded',
            'X-Query-Budget-Queries' => '3/2',
            'X-Query-Budget-Time-Ms' => '5.86/5',
            'X-Query-Budget-Duplicates' => '2/1',
        ], $report->headers());
    }

    #[Test]
    public function an_empty_request_and_a_budget_without_limits_are_fine(): void
    {
        $report = Report::build([], new Budget);

        $this->assertFalse($report->exceeded());
        $this->assertSame(0, $report->maxRepetitions);
        $this->assertNull($report->slowest);
        $this->assertSame('0/-', $report->headers()['X-Query-Budget-Queries']);
    }

    #[Test]
    public function a_budget_reads_config_and_route_overrides(): void
    {
        $budget = Budget::fromConfig(['queries' => 30, 'time_ms' => '250', 'duplicates' => null]);
        $this->assertSame([30, 250.0, null], [$budget->queries, $budget->timeMs, $budget->duplicates]);

        $route = $budget->withOverrides('10', '-', '3');
        $this->assertSame([10, 250.0, 3], [$route->queries, $route->timeMs, $route->duplicates]);

        $open = $budget->withOverrides('off', 'off', null);
        $this->assertSame([null, null, null], [$open->queries, $open->timeMs, $open->duplicates]);
    }

    #[Test]
    public function a_budget_rejects_values_that_are_not_numbers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The queries budget must be a whole number or null.');
        Budget::fromConfig(['queries' => 'many']);
    }
}
