<?php

declare(strict_types=1);

namespace Owl\QueryBudget;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\LogManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Owl\QueryBudget\Http\Middleware\EnforceQueryBudget;
use Psr\Log\LoggerInterface;

final class QueryBudgetServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/query-budget.php', 'query-budget');
        $this->app->singleton(QueryRecorder::class);
        $this->app->when(EnforceQueryBudget::class)
            ->needs(LoggerInterface::class)
            ->give(function (): LoggerInterface {
                $channel = $this->app->make(Repository::class)->get('query-budget.log_channel');

                return $this->app->make(LogManager::class)->channel(is_string($channel) ? $channel : null);
            });
    }

    public function boot(Router $router, Dispatcher $events): void
    {
        $this->publishes([__DIR__.'/../config/query-budget.php' => config_path('query-budget.php')], 'query-budget-config');
        $router->aliasMiddleware('query.budget', EnforceQueryBudget::class);

        $events->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            $this->app->make(QueryRecorder::class)->record($query->sql, $query->time, $query->connectionName);
        });
    }

    /**
     * The explicit setting wins; without one, only local and testing measure.
     */
    public static function enabled(Repository $config, string $environment): bool
    {
        $setting = $config->get('query-budget.enabled');
        if ($setting === null) {
            return in_array($environment, ['local', 'testing'], true);
        }

        return filter_var($setting, FILTER_VALIDATE_BOOL);
    }
}
