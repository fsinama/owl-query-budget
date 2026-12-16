<?php

declare(strict_types=1);

namespace Owl\QueryBudget\Exceptions;

use Owl\QueryBudget\Report;
use RuntimeException;

final class QueryBudgetExceeded extends RuntimeException
{
    public function __construct(public readonly Report $report, string $method, string $path)
    {
        parent::__construct("Query budget exceeded on {$method} {$path}: {$report->summary()}.");
    }
}
