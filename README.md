<p align="center"><img src="docs/banner.svg" alt="owl-query-budget" width="100%"></p>

# owl-query-budget

[![CI](https://github.com/fsinama/owl-query-budget/actions/workflows/ci.yml/badge.svg)](https://github.com/fsinama/owl-query-budget/actions/workflows/ci.yml)

Laravel development middleware that flags HTTP requests exceeding a budget of SQL queries, SQL time or repeated queries.

## Problem

An N+1 loop is invisible in development: the page renders, the test passes, and the endpoint that ran 9 queries on a seeded database runs 900 in production. Debug bars show the number only if someone opens them. owl-query-budget gives every request a budget and reports the ones that go over, in the log during development or as a failing feature test in CI.

## Quick start

Requires PHP 8.3 or later and Laravel 12 or 13.

```bash
composer config repositories.owl-query-budget vcs https://github.com/fsinama/owl-query-budget
composer require --dev fsinama/owl-query-budget:dev-main
```

Add the middleware to the routes you want to measure, for instance the whole `web` and `api` groups in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    if (class_exists(\Owl\QueryBudget\Http\Middleware\EnforceQueryBudget::class)) {
        $middleware->web(append: [\Owl\QueryBudget\Http\Middleware\EnforceQueryBudget::class]);
        $middleware->api(append: [\Owl\QueryBudget\Http\Middleware\EnforceQueryBudget::class]);
    }
})
```

It measures in the `local` and `testing` environments only, unless `QUERY_BUDGET_ENABLED` says otherwise.

## Example

A controller that loads comments one post at a time:

```php
Route::get('/posts-with-comments', function () {
    return DB::table('posts')->get()->map(
        fn ($post) => DB::table('comments')->where('post_id', $post->id)->count()
    );
})->name('posts.comments');
```

With 8 posts and the default action `log`, the response goes through with these headers:

```text
X-Query-Budget-Status: exceeded
X-Query-Budget-Queries: 9/5
X-Query-Budget-Time-Ms: 0.41/250
X-Query-Budget-Duplicates: 8/5
```

and the log receives one warning, with the repeated query in its context:

```text
local.WARNING: Query budget exceeded on GET /posts-with-comments: 9 queries (budget 5), one query repeated 8 times (budget 5)
{"route":"posts.comments","queries":9,"time_ms":0.41,"max_repetitions":8,
 "duplicates":[{"sql":"select count(*) as \"aggregate\" from \"comments\" where \"post_id\" = ?","count":8,"time_ms":0.33}], ...}
```

With `QUERY_BUDGET_ACTION=exception`, the same request throws, so a feature test that covers the route fails:

```text
Owl\QueryBudget\Exceptions\QueryBudgetExceeded: Query budget exceeded on GET /posts-with-comments:
9 queries (budget 5), one query repeated 8 times (budget 5).
```

The figures above use a budget of 5 queries; the default budget is 30. The times depend on the machine.

## Architecture and configuration

### Budgets

Publish the configuration with `php artisan vendor:publish --tag=query-budget-config`.

| Key | Default | Meaning |
| --- | --- | --- |
| `enabled` | `env('QUERY_BUDGET_ENABLED')` | `null` measures in `local` and `testing` only; `true` or `false` forces it |
| `budget.queries` | `30` | Maximum number of queries per request |
| `budget.time_ms` | `250` | Maximum time spent in SQL, in milliseconds |
| `budget.duplicates` | `5` | Maximum number of times one query shape may repeat |
| `action` | `log` | `log` writes a warning, `exception` throws `QueryBudgetExceeded` |
| `log_channel` | `null` | Channel of the warning; `null` is the default channel |
| `headers` | `true` | Adds the `X-Query-Budget-*` headers |
| `ignore_paths` | `telescope*`, `horizon*`, `_debugbar*` | Request paths that are never measured |
| `ignore_queries` | `[]` | Regular expressions of statements that are not counted |

A `null` limit is not enforced. A route sets its own limits with the `query.budget` alias, in the order queries, milliseconds, repetitions. `-` keeps the default and `off` removes the limit:

```php
Route::get('/dashboard', DashboardController::class)->middleware('query.budget:12,80');
Route::get('/export', ExportController::class)->middleware('query.budget:off,off,-');
```

### Repeated queries

Two statements are the same query when they have the same shape: whitespace is collapsed, inline numbers and strings become `?`, and an `IN` list counts the same whatever its length. Laravel already sends bindings as `?`, so the eight `where "post_id" = ?` queries of the example share one shape.

### How it works

- `QueryBudgetServiceProvider` registers one `QueryExecuted` listener and one `QueryRecorder` singleton. Nothing is recorded outside a measured request, and a long-running worker does not stack listeners.
- `EnforceQueryBudget` starts the recorder, runs the request and builds a `Report` (count, time, repeated shapes, slowest query). All connections are counted together.
- `Report` and `Budget` are plain classes without framework dependencies.

### Limits

- Queries run after the middleware returns are not counted: the body of a streamed response, `terminate` callbacks and queued jobs.
- It is a development and CI tool. Leave it off in production: listening to every query has a cost, and the headers describe your database activity.
- The time is the one reported by the database driver for each statement; it excludes PHP and network time spent outside the query.

### Development

```bash
composer install
composer lint   # Pint and PHPStan level 8
composer test   # PHPUnit with Orchestra Testbench and an in-memory SQLite database
```

CI runs the suite on PHP 8.3 and 8.4 with Laravel 12 and 13.

## License

MIT. See [LICENSE](LICENSE).
