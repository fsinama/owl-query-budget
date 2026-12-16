<?php

declare(strict_types=1);

namespace Owl\QueryBudget\Tests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Owl\QueryBudget\QueryBudgetServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [QueryBudgetServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        /** @var Repository $config */
        $config = $app->make(Repository::class);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $config->set('query-budget.budget', ['queries' => 5, 'time_ms' => null, 'duplicates' => null]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id');
            $table->string('body');
        });
        foreach (range(1, 8) as $id) {
            DB::table('posts')->insert(['id' => $id, 'title' => "Post {$id}"]);
            DB::table('comments')->insert(['post_id' => $id, 'body' => "Comment on {$id}"]);
        }
    }

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->middleware('query.budget')->group(function (Router $router): void {
            // One query, whatever the number of posts.
            $router->get('/posts', fn () => ['posts' => DB::table('posts')->count()]);
            // The classic N+1: one query for the list, one per row.
            $router->get('/posts-with-comments', function (): array {
                return DB::table('posts')->get()->map(fn (object $post): int => DB::table('comments')
                    ->where('post_id', $post->id)->count())->all();
            })->name('posts.comments');
            $router->get('/telescope/requests', fn () => ['queries' => DB::table('posts')->get()->map(
                fn (object $post): int => DB::table('comments')->where('post_id', $post->id)->count())->count()]);
        });
        $router->get('/tight', fn () => [DB::table('posts')->count(), DB::table('comments')->count()])
            ->middleware('query.budget:1');
        $router->get('/repeats', fn () => [
            DB::table('posts')->where('id', 1)->first(),
            DB::table('posts')->where('id', 2)->first(),
            DB::table('posts')->where('id', 3)->first(),
        ])->middleware('query.budget:off,off,2');
        $router->get('/unlimited', fn () => DB::table('posts')->get()->map(
            fn (object $post): int => DB::table('comments')->where('post_id', $post->id)->count())->all())
            ->middleware('query.budget:off');
        $router->get('/unmeasured', fn () => ['posts' => DB::table('posts')->count()]);
    }
}
