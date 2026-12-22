<?php

namespace Metalinked\McpUndo\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Server\McpServiceProvider;
use Metalinked\McpUndo\McpUndoServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [McpServiceProvider::class, McpUndoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // SQLite in memory unless DB_CONNECTION names another one (mysql, pgsql)
        $app['config']->set('database.default', env('DB_CONNECTION', 'testing'));
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->dropTables();
        $this->artisan('migrate')->run();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->string('secret')->nullable();
            $table->json('meta')->nullable();
            $table->boolean('featured')->default(false);
            $table->decimal('price', 8, 2)->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        // UUID keys, hard deletes
        Schema::create('tags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
        });

        // No foreign key: only the Post::comments() relation says they belong to a post
        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('post_id');
            $table->string('body');
        });

        // A foreign key, and no relation declared on Post
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
        });

        // Reviews go with their post, and votes with their review
        Schema::create('votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->integer('value');
        });

        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->nullable()->constrained()->nullOnDelete();
            $table->string('body');
        });

        // One name per post and language
        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('name');
            $table->unique(['post_id', 'locale']);
        });

        // A pivot table as many apps have it: nothing identifies a row
        Schema::create('post_user', function (Blueprint $table) {
            $table->unsignedBigInteger('post_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role')->nullable();
            $table->json('options')->nullable();
        });

        Schema::create('seats', function (Blueprint $table) {
            $table->unsignedInteger('row_number');
            $table->unsignedInteger('seat');
            $table->string('guest')->nullable();
            $table->primary(['row_number', 'seat']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('name')->unique();
            $table->string('value')->nullable();
        });

        // Two tables that point at each other
        Schema::create('dishes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('current_version_id')->nullable();
        });

        Schema::create('dish_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dish_id')->constrained('dishes');
            $table->decimal('price', 8, 2);
        });

        Schema::table('dishes', fn (Blueprint $table) => $table->foreign('current_version_id')->references('id')->on('dish_versions'));

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->cascadeOnDelete();
            $table->string('name');
        });

        Schema::create('files', function (Blueprint $table) {
            $table->binary('id', 16, true)->primary();
            $table->string('name');
            $table->binary('contents')->nullable();
        });

        // Like spatie/laravel-activitylog
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->morphs('subject');
        });

        Schema::create('post_tag', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('tag_id')->constrained();
            $table->unsignedInteger('position')->default(0);
            $table->json('options')->nullable();
            $table->timestamps();
        });
    }

    // A server database keeps the tables of the previous test
    private function dropTables(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            return;
        }

        if (! str_ends_with($connection->getDatabaseName(), '_test')) {
            throw new RuntimeException('The tests drop tables: use a database whose name ends in _test.');
        }

        Schema::dropAllTables();
    }
}
