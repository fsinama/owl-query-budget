<?php

declare(strict_types=1);

namespace Owl\QueryBudget\Tests;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Owl\QueryBudget\Exceptions\QueryBudgetExceeded;
use Owl\QueryBudget\QueryRecorder;
use PHPUnit\Framework\Attributes\Test;

final class MiddlewareTest extends TestCase
{
    #[Test]
    public function a_request_within_budget_passes_and_reports_its_numbers(): void
    {
        Event::fake([MessageLogged::class]);

        $response = $this->get('/posts');

        $response->assertOk()->assertExactJson(['posts' => 8]);
        $response->assertHeader('X-Query-Budget-Status', 'ok');
        $response->assertHeader('X-Query-Budget-Queries', '1/5');
        $response->assertHeader('X-Query-Budget-Duplicates', '1/-');
        Event::assertNotDispatched(MessageLogged::class);
    }

    #[Test]
    public function an_n_plus_one_request_is_logged_with_the_repeated_query(): void
    {
        Event::fake([MessageLogged::class]);

        $response = $this->get('/posts-with-comments');

        $response->assertOk();
        $response->assertHeader('X-Query-Budget-Status', 'exceeded');
        $response->assertHeader('X-Query-Budget-Queries', '9/5');
        $response->assertHeader('X-Query-Budget-Duplicates', '8/-');
        Event::assertDispatched(MessageLogged::class, function (MessageLogged $log): bool {
            $this->assertSame('warning', $log->level);
            $this->assertSame('Query budget exceeded on GET /posts-with-comments: 9 queries (budget 5)', $log->message);
            $this->assertSame('posts.comments', $log->context['route']);
            $this->assertSame(9, $log->context['queries']);
            $this->assertSame(8, $log->context['duplicates'][0]['count']);
            // Laravel 13 quotes the alias, Laravel 12 does not.
            $this->assertMatchesRegularExpression(
                '/^select count\(\*\) as "?aggregate"? from "comments" where "post_id" = \?$/',
                $log->context['duplicates'][0]['sql'],
            );

            return true;
        });
    }

    #[Test]
    public function exception_mode_fails_the_request(): void
    {
        config(['query-budget.action' => 'exception']);

        $this->withoutExceptionHandling();
        try {
            $this->get('/posts-with-comments');
            $this->fail('The request should have thrown.');
        } catch (QueryBudgetExceeded $exception) {
            $this->assertSame(
                'Query budget exceeded on GET /posts-with-comments: 9 queries (budget 5).',
                $exception->getMessage(),
            );
            $this->assertSame(9, $exception->report->queries);
        }
        $this->assertFalse(app(QueryRecorder::class)->isRecording());
    }

    #[Test]
    public function exception_mode_renders_a_server_error_when_handled(): void
    {
        config(['query-budget.action' => 'exception']);

        $this->get('/posts-with-comments')->assertStatus(500);
        $this->get('/posts')->assertOk();
    }

    #[Test]
    public function route_parameters_override_the_default_budget(): void
    {
        config(['query-budget.action' => 'exception']);

        $this->get('/unlimited')->assertOk()->assertHeader('X-Query-Budget-Queries', '9/-');

        $this->withoutExceptionHandling();
        $this->expectException(QueryBudgetExceeded::class);
        $this->expectExceptionMessage('2 queries (budget 1)');
        $this->get('/tight');
    }

    #[Test]
    public function the_duplicates_budget_catches_a_loop_under_the_query_budget(): void
    {
        config(['query-budget.action' => 'exception']);

        $this->withoutExceptionHandling();
        $this->expectException(QueryBudgetExceeded::class);
        $this->expectExceptionMessage('one query repeated 3 times (budget 2)');
        $this->get('/repeats');
    }

    #[Test]
    public function the_time_budget_is_enforced(): void
    {
        config(['query-budget.action' => 'exception', 'query-budget.budget' => ['queries' => null, 'time_ms' => 0, 'duplicates' => null]]);

        $this->withoutExceptionHandling();
        $this->expectException(QueryBudgetExceeded::class);
        $this->expectExceptionMessageMatches('/ms in SQL \(budget 0 ms\)/');
        $this->get('/posts-with-comments');
    }

    #[Test]
    public function ignored_paths_and_ignored_queries_are_not_counted(): void
    {
        config(['query-budget.action' => 'exception']);

        $this->get('/telescope/requests')->assertOk()->assertHeaderMissing('X-Query-Budget-Status');

        config(['query-budget.ignore_queries' => ['/from "comments"/']]);
        $this->get('/posts-with-comments')->assertOk()->assertHeader('X-Query-Budget-Queries', '1/5');
    }

    #[Test]
    public function it_is_off_outside_local_and_testing_unless_forced(): void
    {
        config(['query-budget.action' => 'exception']);
        app()->detectEnvironment(fn (): string => 'production');

        $this->get('/posts-with-comments')->assertOk()->assertHeaderMissing('X-Query-Budget-Status');

        config(['query-budget.enabled' => true]);
        $this->get('/posts-with-comments')->assertStatus(500);

        app()->detectEnvironment(fn (): string => 'testing');
        config(['query-budget.enabled' => false]);
        $this->get('/posts-with-comments')->assertOk()->assertHeaderMissing('X-Query-Budget-Status');
    }

    #[Test]
    public function headers_can_be_turned_off_and_unmeasured_routes_are_untouched(): void
    {
        config(['query-budget.headers' => false]);

        $this->get('/posts')->assertOk()->assertHeaderMissing('X-Query-Budget-Status');
        $this->get('/unmeasured')->assertOk()->assertHeaderMissing('X-Query-Budget-Status');
    }
}
