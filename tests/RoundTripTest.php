<?php

namespace Metalinked\McpUndo\Tests;

use Closure;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\Tools\ListChanges;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Stream;
use Metalinked\McpUndo\Tests\Fixtures\Comment;
use Metalinked\McpUndo\Tests\Fixtures\Place;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\RoundedPost;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\Tag;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;
use Metalinked\McpUndo\Tests\Fixtures\User;
use Metalinked\McpUndo\Tracker;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Every usual way of writing with Laravel: after the undo, the whole database has to be as it
 * was before the tool ran.
 */
class RoundTripTest extends TestCase
{
    private function seedDatabase(): void
    {
        [$ann, $bob] = [User::create(['name' => 'Ann']), User::create(['name' => 'Bob'])];
        [$a, $b] = [Tag::create(['name' => 'a']), Tag::create(['name' => 'b'])];

        foreach (['One', 'Two', 'Three'] as $i => $title) {
            $post = Post::create(['title' => $title, 'meta' => ['n' => $i, 'tags' => ['x']], 'price' => 10 + $i, 'views' => $i]);
            Comment::create(['post_id' => $post->id, 'body' => "First on $title"]);
            Comment::create(['post_id' => $post->id, 'body' => "Second on $title"]);
            $review = DB::table('reviews')->insertGetId(['post_id' => $post->id]);
            DB::table('votes')->insert([['review_id' => $review, 'value' => 1], ['review_id' => $review, 'value' => -1]]);
            DB::table('notes')->insert(['post_id' => $post->id, 'body' => "Note on $title"]);
            DB::table('translations')->insert([['post_id' => $post->id, 'locale' => 'ca', 'name' => "$title ca"], ['post_id' => $post->id, 'locale' => 'es', 'name' => "$title es"]]);
            $post->tags()->attach([$a->id => ['position' => 1, 'options' => '{"k": 1.5}'], $b->id => ['position' => 2, 'options' => null]]);
            // The same user twice, and nothing to tell the rows apart
            DB::table('post_user')->insert([['post_id' => $post->id, 'user_id' => $ann->id, 'role' => 'editor', 'options' => '{"a":1}'], ['post_id' => $post->id, 'user_id' => $bob->id, 'role' => null, 'options' => null], ['post_id' => $post->id, 'user_id' => $bob->id, 'role' => null, 'options' => null]]);
        }

        DB::table('seats')->insert([['row_number' => 1, 'seat' => 1, 'guest' => 'Ann'], ['row_number' => 1, 'seat' => 2, 'guest' => null]]);
        DB::table('settings')->insert(['name' => 'color', 'value' => 'red']);
        DB::table('dishes')->insert(['current_version_id' => null]);
        DB::table('dish_versions')->insert(['dish_id' => 1, 'price' => 8]);
        DB::table('dishes')->update(['current_version_id' => 1]);
        DB::table('categories')->insert(['name' => 'Food']);
        DB::table('categories')->insert(['parent_id' => 1, 'name' => 'Soups']);
        DB::table('categories')->insert(['parent_id' => 2, 'name' => 'Cold soups']);
        DB::table('files')->insert(['id' => self::binary('00ff10203040506070809fafbfcfdfef'), 'name' => 'a.pdf', 'contents' => self::binary('00ff')]);
    }

    /**
     * PostgreSQL only takes binary data as a stream. SQLite would keep a stream as a blob,
     * which is not equal to the same bytes as text.
     *
     * @return resource|string
     */
    private static function binary(string $hex)
    {
        return DB::getDriverName() === 'sqlite' ? hex2bin($hex) : Stream::of(hex2bin($hex));
    }

    /**
     * Every row of every table, without timestamps.
     */
    private function picture(): array
    {
        $picture = [];

        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), false) as $table) {
            $table = substr($table, strlen(DB::getTablePrefix()));

            if (in_array($table, ['mcp_undo_changes', 'migrations'], true)) {
                continue;
            }

            $picture[$table] = DB::table($table)->get()->map(function (object $row) {
                $row = array_diff_key((array) $row, ['created_at' => 1, 'updated_at' => 1]);

                return implode(' | ', array_map(fn ($value, $column) => $column.'='.match (true) {
                    $value === null => 'NULL',
                    is_resource($value) => bin2hex(stream_get_contents($value)),
                    ! mb_check_encoding((string) $value, 'UTF-8') => bin2hex($value),
                    default => $value,
                }, $row, array_keys($row)));
            })->sort()->values()->all();
        }

        return $picture;
    }

    private function runTool(Closure $write): mixed
    {
        Script::$run = $write;

        return UndoableServer::tool(Script::class);
    }

    #[DataProvider('writes')]
    public function test_it_goes_back_to_how_it_was(Closure $write): void
    {
        $this->seedDatabase();
        $before = $this->picture();

        $this->runTool($write)->assertOk()->assertSee('Recorded as change')->assertDontSee('not recorded');
        $this->assertNotEquals($before, $this->picture(), 'The write did nothing.');

        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
    }

    public static function writes(): array
    {
        $post = fn () => Post::orderBy('id')->first();

        return array_map(fn (Closure $write) => [$write], [
            'model update' => fn () => $post()->update(['title' => 'New', 'meta' => ['z' => null], 'price' => 1.5]),
            'model update quietly' => fn () => $post()->forceFill(['title' => 'New'])->saveQuietly(),
            'without events' => fn () => Post::withoutEvents(fn () => $post()->update(['title' => 'New'])),
            'model soft delete' => fn () => $post()->delete(),
            'model force delete, with everything that hangs from it' => fn () => $post()->forceDelete(),
            'model create' => fn () => Comment::create(['post_id' => $post()->id, 'body' => 'New']),
            'model create with a uuid' => fn () => Tag::create(['name' => 'new']),
            'model create quietly' => fn () => Comment::withoutEvents(fn () => Comment::create(['post_id' => 1, 'body' => 'New'])),
            'createMany' => fn () => $post()->comments()->createMany([['body' => 'x'], ['body' => 'y']]),
            'updateOrCreate, both ways' => function () {
                Comment::updateOrCreate(['post_id' => 1, 'body' => 'First on One'], ['body' => 'Changed']);
                Comment::updateOrCreate(['post_id' => 1, 'body' => 'Not there'], []);
            },
            'firstOrCreate' => fn () => Tag::firstOrCreate(['name' => 'z']),
            'increment on a model' => fn () => $post()->increment('views', 5, ['title' => 'Counted']),
            'destroy' => fn () => Comment::destroy([1, 2, 3]),
            'replicate' => fn () => Comment::first()->replicate()->save(),

            'mass update' => fn () => Post::where('views', '>', 0)->update(['title' => 'Same', 'status' => 'done']),
            'mass update of a json path' => fn () => Post::query()->update(['meta->n' => 99]),
            'mass update with an expression' => fn () => Post::query()->update(['title' => DB::raw('upper(title)')]),
            'mass update with a subquery' => fn () => Post::query()->update(['title' => Comment::select('body')->whereColumn('post_id', 'posts.id')->limit(1)->toBase()]),
            'mass update through a relation' => fn () => $post()->comments()->whereHas('post')->update(['body' => 'x']),
            'mass update of everything' => fn () => DB::table('comments')->update(['body' => 'x']),
            'mass update with order and limit' => fn () => Comment::orderByDesc('id')->limit(2)->update(['body' => 'x']),
            'mass update with a limit only' => fn () => Comment::limit(2)->update(['body' => 'x']),
            'mass update with a join' => fn () => DB::table('comments')->join('posts', 'posts.id', '=', 'comments.post_id')->where('posts.title', 'Two')->update(['body' => 'x']),
            'mass update of a table with an alias' => fn () => DB::table('comments as c')->where('c.post_id', 1)->update(['c.body' => 'x']),
            'mass increment' => fn () => Post::where('views', '<', 2)->increment('views', 3),
            'mass soft delete' => fn () => Post::where('views', '<', 2)->delete(),
            'mass restore' => fn () => Post::where('id', 1)->delete() && Post::where('id', 2)->forceDelete(),
            'mass delete' => fn () => Comment::where('post_id', 1)->delete(),
            'mass delete through a relation' => fn () => $post()->comments()->delete(),
            'mass delete with cascades' => fn () => DB::table('posts')->where('views', '<', 2)->delete(),
            'mass delete with a join' => fn () => DB::table('comments')->join('posts', 'posts.id', '=', 'comments.post_id')->where('posts.title', 'Two')->delete(),
            'mass insert' => fn () => Comment::insert([['post_id' => 1, 'body' => 'x'], ['post_id' => 2, 'body' => 'y'], ['post_id' => 1, 'body' => 'x']]),
            'mass insert of whole numbers in a decimal' => fn () => DB::table('dish_versions')->insert([['dish_id' => 1, 'price' => 10], ['dish_id' => 1, 'price' => 11]]),
            'delete then insert again' => function () {
                DB::table('translations')->where('post_id', 1)->delete();
                DB::table('translations')->insert([['post_id' => 1, 'locale' => 'ca', 'name' => 'nou'], ['post_id' => 1, 'locale' => 'es', 'name' => 'nuevo']]);
            },
            'truncate' => fn () => DB::table('comments')->truncate(),
            'truncate, and write again' => function () {
                DB::table('votes')->truncate();
                DB::table('votes')->insert(['review_id' => 1, 'value' => 7]);
            },
            'a column in capitals' => fn () => DB::getDriverName() === 'pgsql'
                ? DB::update('update posts set TITLE = ?', ['New'])
                : DB::table('posts')->update(['Title' => 'New']),
            'a raw update with a column in capitals' => fn () => DB::update('update posts set TITLE = ? where ID = 1', ['New']),
            'two rows that swap a unique value' => function () {
                foreach ([[1, 'tmp'], [2, 'ca'], [1, 'es']] as [$id, $locale]) {
                    DB::table('translations')->where('id', $id)->update(['locale' => $locale]);
                }
            },
            'binary data' => fn () => DB::table('files')->update(['contents' => self::binary('ff00ff')]),
            'found by binary data' => fn () => DB::table('files')->where('id', self::binary('00ff10203040506070809fafbfcfdfef'))->delete(),
            'insert with binary data' => fn () => DB::table('files')->insert(['id' => self::binary('00aa10203040506070809fafbfcfdfef'), 'name' => 'new', 'contents' => self::binary('ff')]),
            'a raw statement found by binary data' => fn () => DB::update('update files set name = ? where id = ?', ['new', self::binary('00ff10203040506070809fafbfcfdfef')]),
            'inside a transaction' => fn () => DB::transaction(function () {
                Post::find(1)->update(['title' => 'New']);
                Post::find(2)->forceDelete();
                Comment::create(['post_id' => 1, 'body' => 'New']);
                DB::table('comments')->insert([['post_id' => 1, 'body' => 'x'], ['post_id' => 1, 'body' => 'y']]);
            }),

            'table insertGetId' => fn () => DB::table('comments')->insertGetId(['post_id' => 1, 'body' => 'x']),
            'table insertGetId with an expression' => fn () => DB::table('comments')->insertGetId(['post_id' => 1, 'body' => DB::raw("'x'")]),
            'insertOrIgnore' => fn () => DB::table('translations')->insertOrIgnore([['post_id' => 1, 'locale' => 'ca', 'name' => 'ignored'], ['post_id' => 1, 'locale' => 'fr', 'name' => 'new']]),
            'upsert' => fn () => DB::table('translations')->upsert([['post_id' => 1, 'locale' => 'ca', 'name' => 'changed'], ['post_id' => 1, 'locale' => 'fr', 'name' => 'new']], ['post_id', 'locale'], ['name']),
            'upsert by primary key' => fn () => Comment::upsert([['id' => 1, 'post_id' => 1, 'body' => 'changed'], ['id' => 900, 'post_id' => 1, 'body' => 'new']], ['id']),
            'updateOrInsert, both ways' => function () {
                DB::table('settings')->updateOrInsert(['name' => 'color'], ['value' => 'blue']);
                DB::table('settings')->updateOrInsert(['name' => 'size'], ['value' => 'big']);
            },

            'raw update' => fn () => DB::update("update posts set title = ?, status = 'a, where b' where id in (?, ?) and title <> 'x?'", ['New', 1, 2]),
            'raw update with named bindings' => fn () => DB::update('update posts set title = :title where id = :id', ['title' => 'New', 'id' => 1]),
            'raw delete' => fn () => DB::delete('delete from comments where post_id = ?', [1]),
            'raw insert' => fn () => DB::insert('insert into comments (post_id, body) values (?, ?), (2, upper(?))', [1, 'x', 'y']),
            'raw statement' => fn () => DB::statement("update comments set body = 'x'"),

            'sync' => fn () => $post()->tags()->sync([Tag::where('name', 'b')->value('id') => ['position' => 9], Tag::create(['name' => 'c'])->id]),
            'detach' => fn () => $post()->tags()->detach(),
            'updateExistingPivot' => fn () => $post()->tags()->updateExistingPivot(Tag::first()->id, ['position' => 7]),
            'a custom pivot model' => fn () => $post()->customTags()->sync([Tag::first()->id => ['options' => ['q' => 1]]]),
            'attach on a table without a key' => fn () => $post()->belongsToMany(User::class)->attach(1, ['role' => 'owner']),
            'attach the same again on a table without a key' => fn () => $post()->belongsToMany(User::class)->attach(2),
            'detach on a table without a key' => fn () => $post()->belongsToMany(User::class)->detach(2),
            'detach and attach the same again' => function () use ($post) {
                $tag = $post()->tags()->first();
                $post()->tags()->detach($tag->id);
                $post()->tags()->attach($tag->id, ['position' => 9]);
            },
            'a new record that points at itself' => function () {
                $id = DB::table('categories')->insertGetId(['name' => 'New']);
                DB::table('categories')->where('id', $id)->update(['parent_id' => $id]);
            },
            'detach a repeated row and attach it once' => function () use ($post) {
                $post()->belongsToMany(User::class)->detach(2);
                $post()->belongsToMany(User::class)->attach(2);
            },
            'update on a table without a key' => fn () => DB::table('post_user')->where('user_id', 1)->update(['role' => DB::raw('upper(role)'), 'options' => '{"b":2}']),

            'a composite key' => function () {
                DB::table('seats')->where('seat', 2)->update(['guest' => 'Bob']);
                DB::table('seats')->where('seat', 1)->delete();
                DB::table('seats')->insert(['row_number' => 2, 'seat' => 1, 'guest' => 'Eve']);
            },
            'a binary key' => function () {
                DB::table('files')->update(['name' => 'b.pdf']);
                DB::table('files')->delete();
            },
            'a tree' => fn () => DB::table('categories')->where('id', 1)->delete(),
            'new records that point at each other' => function () {
                $dish = DB::table('dishes')->insertGetId(['current_version_id' => null]);
                $version = DB::table('dish_versions')->insertGetId(['dish_id' => $dish, 'price' => 5]);
                DB::table('dishes')->where('id', $dish)->update(['current_version_id' => $version]);
            },
            'a new version of a record' => function () {
                $version = DB::table('dish_versions')->insertGetId(['dish_id' => 1, 'price' => 9]);
                DB::table('dishes')->where('id', 1)->update(['current_version_id' => $version]);
                DB::table('dish_versions')->where('id', 1)->delete();
            },
            'model and mass writes on the same row' => function () use ($post) {
                $post()->update(['title' => 'A']);
                Post::where('id', 1)->update(['title' => 'B', 'status' => 'b']);
                DB::table('posts')->where('id', 1)->increment('views');
                $post()->update(['price' => 3]);
            },
            'a transaction with a part rolled back' => function () use ($post) {
                DB::transaction(function () use ($post) {
                    $post()->update(['title' => 'Kept']);

                    try {
                        DB::transaction(function () {
                            Comment::insert([['post_id' => 1, 'body' => 'gone'], ['post_id' => 1, 'body' => 'gone']]);
                            Comment::where('id', '<', 4)->delete();
                            throw new RuntimeException;
                        });
                    } catch (RuntimeException) {
                    }

                    Comment::create(['post_id' => 1, 'body' => 'Kept too']);
                });
            },
        ]);
    }

    public function test_a_table_prefix(): void
    {
        DB::purge();
        config(['database.connections.'.config('database.default').'.prefix' => 'app_']);
        $this->defineDatabaseMigrations();
        $this->seedDatabase();
        $before = $this->picture();

        $this->runTool(function () {
            DB::table('posts')->where('id', 1)->delete();
            Post::where('id', 2)->update(['title' => 'New']);
            Post::find(3)->tags()->detach();
            DB::update('update app_comments set body = ? where post_id = 2', ['x']);
        })->assertSee('Recorded as change')->assertDontSee('not recorded');
        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
        DB::purge();
    }

    private function membersWithKeysMadeByTheDatabase(): void
    {
        $key = match (DB::getDriverName()) {
            'pgsql' => 'uuid primary key default gen_random_uuid()',
            'mysql' => 'char(36) primary key default (uuid())',
            default => 'text not null primary key default (lower(hex(randomblob(16))))',
        };
        DB::statement("create table members (id $key, email varchar(50) not null, deleted_at timestamp null)");
    }

    public function test_a_mass_insert_whose_values_the_database_writes_in_another_way(): void
    {
        $this->runTool(fn () => Post::insert([
            ['title' => 'x', 'price' => 10, 'featured' => true, 'deleted_at' => '2026-01-01'],
            ['title' => 'y', 'price' => '7.5', 'featured' => false, 'deleted_at' => null],
        ]))->assertSee('Recorded as change')->assertDontSee('not recorded');

        $this->assertCount(2, Change::sole()->entries);
    }

    public function test_keys_made_by_the_database(): void
    {
        $this->membersWithKeysMadeByTheDatabase();
        DB::table('members')->insert([['email' => 'ann@example.com'], ['email' => 'bob@example.com']]);
        $before = $this->picture();

        $this->runTool(function () {
            DB::table('members')->insert(['email' => 'ann@example.com']);
            DB::table('members')->insert([['email' => 'ann@example.com'], ['email' => 'ann@example.com'], ['email' => 'eve@example.com']]);
        })->assertSee('Recorded as change')->assertDontSee('not recorded');
        $this->assertSame(6, DB::table('members')->count());
        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
    }

    public function test_a_unique_index_on_part_of_the_table_does_not_say_which_row_is_new(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $this->markTestSkipped('MySQL has no partial indexes.');
        }

        $this->membersWithKeysMadeByTheDatabase();
        DB::statement('create unique index members_email on members (email) where deleted_at is null');
        DB::table('members')->insert(['email' => 'ann@example.com', 'deleted_at' => '2026-01-01 00:00:00']);
        $before = $this->picture();

        $this->runTool(fn () => DB::table('members')->insert(['email' => 'ann@example.com']))->assertDontSee('not recorded');
        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
    }

    public function test_an_index_on_an_expression_does_not_identify_rows(): void
    {
        DB::statement('create table codes (locale varchar(5) not null, code varchar(20) not null)');
        DB::statement(DB::getDriverName() === 'mysql'
            ? 'create unique index codes_code on codes (locale, (lower(code)))'
            : 'create unique index codes_code on codes (locale, lower(code))');
        DB::table('codes')->insert([['locale' => 'ca', 'code' => 'A'], ['locale' => 'ca', 'code' => 'B']]);
        $before = $this->picture();

        $this->runTool(function () {
            DB::table('codes')->where('code', 'A')->update(['code' => 'C']);
            DB::table('codes')->where('code', 'B')->delete();
        })->assertDontSee('not recorded');
        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
    }

    public function test_what_a_cast_hides_goes_back_too(): void
    {
        $this->seedDatabase();
        DB::table('posts')->update(['views' => 5, 'price' => 1.2]);
        $before = $this->picture();

        foreach ([
            fn () => RoundedPost::query()->update(['views' => 3, 'price' => 1.9]),
            fn () => RoundedPost::find(1)->setRawAttributes(['id' => 1, 'views' => 0, 'price' => 9.5])->saveQuietly(),
            fn () => RoundedPost::find(1)->setRawAttributes(['id' => 1, 'views' => 0, 'price' => 9.5])->save(),
        ] as $write) {
            $this->runTool($write)->assertSee('Recorded as change');
            $this->assertNotEquals($before, $this->picture());
            McpUndo::revert(Change::latest('id')->first());

            $this->assertEquals($before, $this->picture());
        }
    }

    public function test_a_new_order_with_unique_positions(): void
    {
        Schema::create('steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('position')->unique();
            $table->uuid('code')->unique();
            $table->date('day')->unique();
            $table->string('slug', 2)->unique();
            $table->integer('turn')->nullable()->unique();
        });
        $step = fn (int $i) => ['position' => $i, 'code' => sprintf('00000000-0000-4000-8000-%012d', $i), 'day' => "2026-01-0$i", 'slug' => "s$i", 'turn' => $i];
        DB::table('steps')->insert(array_map($step, [1, 2, 3]));
        $before = $this->picture();

        $this->runTool(function () use ($step) {
            foreach ([1 => 7, 2 => 8, 3 => 9] as $id => $i) {
                DB::table('steps')->where('id', $id)->update($step($i));
            }
            foreach ([1 => 2, 2 => 3, 3 => 1] as $id => $i) {
                DB::table('steps')->where('id', $id)->update($step($i));
            }
        });
        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
    }

    public function test_numbers_keep_every_digit(): void
    {
        Schema::create('places', function (Blueprint $table) {
            $table->id();
            $table->double('lat');
        });
        DB::statement('insert into places (lat) values (41.1234567890123456), (2.1234567890123456)');
        $exact = fn () => array_map(fn ($lat) => var_export((float) $lat, true), DB::table('places')->orderBy('id')->pluck('lat')->all());
        $before = $exact();
        $this->assertGreaterThan(16, strlen($before[0]));

        foreach ([
            fn () => DB::table('places')->update(['lat' => 3]),
            fn () => DB::table('places')->delete(),
            fn () => Place::find(1)->update(['lat' => 3]),
            fn () => Place::find(1)->delete(),
        ] as $write) {
            $this->runTool($write)->assertSee('Recorded as change');
            McpUndo::revert(Change::latest('id')->first());

            $this->assertSame($before, $exact());
        }
    }

    public function test_an_enforced_morph_map_without_the_model(): void
    {
        $this->seedDatabase();
        $before = $this->picture();
        Relation::enforceMorphMap(['user' => User::class]);

        try {
            $this->runTool(function () {
                Post::find(1)->update(['title' => 'New']);
                Post::find(2)->tags()->detach();
                Post::create(['title' => 'New']);
            })->assertSee('Recorded as change')->assertDontSee('not recorded');
            $byHand = McpUndo::record('t', fn () => Post::find(3)->update(['title' => 'New']), subject: Post::find(3));

            $this->assertSame(Post::class, $byHand->subject_type);
            $this->assertCount(1, $byHand->affectedModels());
            McpUndo::revert($byHand);
            McpUndo::revert(Change::orderBy('id')->first());
        } finally {
            Relation::requireMorphMap(false);
            Relation::morphMap([], false);
        }

        // The new post is in the trash
        Post::onlyTrashed()->forceDelete();
        $this->assertEquals($before, $this->picture());
    }

    public function test_a_change_through_a_relation_belongs_to_its_model(): void
    {
        $this->seedDatabase();
        $this->runTool(fn () => Post::find(1)->tags()->detach());

        $change = Change::sole();
        $this->assertSame(['update', '1', 'update Post #1: tags and 1 more'], [$change->action, $change->subject_id, $change->summary]);

        // Post::revertBlockedReason() has a say, though the post itself was not written
        DB::table('posts')->update(['status' => 'sent']);
        $this->expectExceptionMessage('already sent');
        McpUndo::revert($change);
    }

    public function test_the_log_can_be_read_with_binary_keys(): void
    {
        $this->seedDatabase();
        $this->runTool(fn () => DB::table('files')->update(['name' => 'b.pdf']));

        UndoableServer::tool(ListChanges::class)->assertOk()->assertSee('0x00ff1020');
    }

    public function test_blob_keys_on_sqlite_are_reported_and_left_alone(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite tells them from text.');
        }

        $blob = fn () => Stream::of(hex2bin('00aa'));
        $this->runTool(fn () => DB::table('files')->insert(['id' => $blob(), 'name' => 'x']))->assertSee('not recorded');
        $this->runTool(fn () => DB::table('files')->where('id', $blob())->update(['name' => 'y']))->assertSee('not recorded');
        $this->assertSame('y', DB::table('files')->value('name'));

        // The stream is of the application: reading it first must not empty it
        $this->runTool(fn () => DB::table('files')->where('id', $blob())->delete())->assertSee('not recorded');
        $this->assertSame(0, DB::table('files')->count());
    }

    public function test_new_records_do_not_repeat_an_id_after_undoing_a_truncate(): void
    {
        $this->seedDatabase();
        $this->runTool(fn () => DB::table('comments')->truncate());
        McpUndo::revert(Change::sole());

        $this->assertGreaterThan(6, Comment::create(['post_id' => 1, 'body' => 'New'])->id);
    }

    public function test_truncate_takes_the_tables_that_point_at_it_on_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL does it.');
        }

        $this->seedDatabase();
        $before = $this->picture();

        $this->runTool(fn () => DB::table('posts')->truncate())->assertDontSee('not recorded');
        $this->assertSame(0, DB::table('votes')->count());
        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
        $this->assertGreaterThan(3, Post::create(['title' => 'New'])->id);
    }

    public function test_a_failed_reading_does_not_take_the_transaction_with_it(): void
    {
        $this->seedDatabase();
        $failed = false;

        DB::connection()->beforeExecuting(function () use (&$failed) {
            if (! $failed && in_array(Tracker::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                $failed = true;
                DB::connection()->getPdo()->exec('select nothing_like_this from posts');
            }
        });

        // PostgreSQL refuses anything else in a transaction after an error
        $this->runTool(fn () => DB::transaction(function () {
            Post::whereKey(1)->update(['title' => 'New']);
            Post::whereKey(2)->update(['title' => 'New']);
        }))->assertOk()->assertSee('not recorded');

        $this->assertTrue($failed);
        $this->assertSame(['New', 'New', 'Three'], Post::orderBy('id')->pluck('title')->all());
    }

    public function test_a_statement_that_fails_is_not_reported(): void
    {
        $this->seedDatabase();

        $this->runTool(function () {
            try {
                DB::table('translations')->insert(['post_id' => 1, 'locale' => 'ca', 'name' => 'Repeated']);
            } catch (QueryException) {
            }

            Comment::find(1)->update(['body' => 'x']);
        })->assertDontSee('not recorded');

        $this->assertCount(1, Change::sole()->entries);
    }

    public function test_someone_else_using_a_new_record_stops_the_undo(): void
    {
        $this->seedDatabase();
        $this->runTool(function () {
            $dish = DB::table('dishes')->insertGetId(['current_version_id' => null]);
            $version = DB::table('dish_versions')->insertGetId(['dish_id' => $dish, 'price' => 5]);
            DB::table('dishes')->where('id', $dish)->update(['current_version_id' => $version]);
        });
        DB::table('dish_versions')->insert(['id' => 50, 'dish_id' => DB::table('dishes')->max('id'), 'price' => 6]);
        $before = $this->picture();

        try {
            McpUndo::revert(Change::sole());
            $this->fail('The revert was not refused.');
        } catch (CannotRevert $e) {
            $this->assertStringContainsString('already used', $e->getMessage());
        }

        $this->assertEquals($before, $this->picture());
    }

    public function test_the_application_still_gets_its_ids(): void
    {
        $this->seedDatabase();

        $this->runTool(function () {
            $one = DB::table('comments')->insertGetId(['post_id' => 1, 'body' => 'x']);
            $two = Comment::create(['post_id' => 1, 'body' => 'y'])->id;
            $this->assertSame(['x', 'y'], [Comment::find($one)->body, Comment::find($two)->body]);
            Comment::insert([['post_id' => 1, 'body' => 'z']]);
            $this->assertSame('z', Comment::find((int) DB::getPdo()->lastInsertId())?->body);
        })->assertOk();
    }

    public function test_what_listeners_write_during_the_undo_is_taken_back(): void
    {
        $this->seedDatabase();
        // Like an app that adds a default note to every new post, and drops comments itself
        Post::created(fn (Post $post) => DB::table('notes')->insert(['post_id' => $post->id, 'body' => 'Default note']) || true);
        Post::created(fn (Post $post) => $post->tags()->attach(Tag::first()->id) || true);
        Post::deleting(function (Post $post) {
            $post->comments()->delete();
        });
        Post::updated(function () {
            DB::table('settings')->update(['value' => 'touched']);
        });
        $before = $this->picture();

        $this->runTool(function () {
            Post::find(1)->forceDelete();
            Post::find(2)->update(['title' => 'New']);
        })->assertDontSee('not recorded');
        McpUndo::revert(Change::sole());

        $this->assertEquals($before, $this->picture());
    }

    public function test_the_listeners_of_the_application_run_during_the_undo(): void
    {
        $this->seedDatabase();
        $this->runTool(fn () => Post::find(1)->update(['title' => 'New']));
        $titles = [];
        Post::saved(function (Post $post) use (&$titles) {
            $titles[] = $post->title;
        });

        McpUndo::revert(Change::sole());

        $this->assertSame(['One'], $titles);
    }

    public function test_a_later_edit_of_any_row_leaves_everything_as_it_is(): void
    {
        $this->seedDatabase();
        $this->runTool(fn () => DB::table('comments')->update(['body' => 'x']));
        DB::table('comments')->where('id', 3)->update(['body' => 'By a person']);
        $edited = $this->picture();

        try {
            McpUndo::revert(Change::sole());
            $this->fail('The revert was not refused.');
        } catch (CannotRevert $e) {
            $this->assertStringContainsString('comments #3: body', $e->getMessage());
        }

        $this->assertEquals($edited, $this->picture());
    }

    public function test_secrets_in_a_mass_update_are_not_shown(): void
    {
        $this->seedDatabase();

        $this->runTool(fn () => DB::table('posts')->update(['secret' => 'hunter2']));

        UndoableServer::tool(ListChanges::class)->assertSee('[hidden]')->assertDontSee('hunter2');
    }
}
