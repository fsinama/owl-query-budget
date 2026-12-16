<?php

declare(strict_types=1);

namespace Owl\QueryBudget\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Owl\QueryBudget\Budget;
use Owl\QueryBudget\Exceptions\QueryBudgetExceeded;
use Owl\QueryBudget\QueryBudgetServiceProvider;
use Owl\QueryBudget\QueryRecorder;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

final readonly class EnforceQueryBudget
{
    public function __construct(
        private Application $app,
        private QueryRecorder $recorder,
        private Repository $config,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(
        Request $request,
        Closure $next,
        ?string $queries = null,
        ?string $timeMs = null,
        ?string $duplicates = null,
    ): Response {
        if (! $this->measures($request)) {
            return $next($request);
        }

        $budget = Budget::fromConfig((array) $this->config->get('query-budget.budget', []))
            ->withOverrides($queries, $timeMs, $duplicates);
        /** @var list<string> $ignored */
        $ignored = array_values((array) $this->config->get('query-budget.ignore_queries', []));

        $this->recorder->start($ignored);
        try {
            $response = $next($request);
        } finally {
            $report = $this->recorder->stop($budget);
        }

        if ($this->config->get('query-budget.headers', true) === true) {
            $response->headers->add($report->headers());
        }
        if (! $report->exceeded()) {
            return $response;
        }
        if ($this->config->get('query-budget.action') === 'exception') {
            throw new QueryBudgetExceeded($report, $request->method(), '/'.ltrim($request->path(), '/'));
        }

        $route = $request->route();
        $this->logger->warning(
            sprintf('Query budget exceeded on %s /%s: %s', $request->method(), ltrim($request->path(), '/'), $report->summary()),
            ['route' => $route instanceof Route ? $route->getName() : null, ...$report->toArray()],
        );

        return $response;
    }

    private function measures(Request $request): bool
    {
        $environment = $this->app->environment();
        if (! QueryBudgetServiceProvider::enabled($this->config, is_string($environment) ? $environment : '')) {
            return false;
        }
        // A nested use of the middleware (group and route) keeps the outer measurement.
        if ($this->recorder->isRecording()) {
            return false;
        }
        /** @var list<string> $paths */
        $paths = array_values((array) $this->config->get('query-budget.ignore_paths', []));

        return ! $request->is(...$paths);
    }
}
