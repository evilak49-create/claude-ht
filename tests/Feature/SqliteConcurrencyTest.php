<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\TestCase;

class SqliteConcurrencyTest extends TestCase
{
    public function test_database_cache_retries_the_read_to_write_conflict_used_by_php_83(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'rental-sqlite-');
        $config = array_replace(config('database.connections.sqlite'), [
            'url' => null,
            'database' => $path,
            'transaction_mode' => 'DEFERRED',
        ]);
        config([
            'database.connections.cache_reader' => $config,
            'database.connections.cache_writer' => $config,
            'cache.stores.cache_contention' => array_replace(config('cache.stores.database'), ['connection' => 'cache_reader']),
        ]);

        try {
            Schema::connection('cache_reader')->create('cache', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->bigInteger('expiration');
            });
            $cache = Cache::store('cache_contention');
            $cache->put('request-counter', 1, 60);
            $cache->put('other-counter', 1, 60);
            $interleaved = false;
            DB::listen(function (QueryExecuted $query) use (&$interleaved): void {
                if (! $interleaved && $query->connectionName === 'cache_reader'
                    && $query->connection->transactionLevel() === 1 && str_starts_with($query->sql, 'select')) {
                    $interleaved = true;
                    DB::connection('cache_writer')->table('cache')->where('key', 'like', '%other-counter')
                        ->update(['value' => serialize(2)]);
                }
            });

            $this->assertSame(2, $cache->increment('request-counter'));
            $this->assertTrue($interleaved);
            $this->assertSame(2, $cache->get('request-counter'));
        } finally {
            DB::purge('cache_reader');
            DB::purge('cache_writer');
            unlink($path);
        }
    }

    public function test_database_cache_updates_while_another_connection_reads(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'rental-sqlite-');
        $name = 'sqlite_concurrency';
        config(["database.connections.$name" => array_replace(config('database.connections.sqlite'), [
            'url' => null,
            'database' => $path,
            'busy_timeout' => 100,
        ])]);
        $reader = null;

        try {
            Schema::connection($name)->create('cache', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->bigInteger('expiration');
            });
            $cache = Cache::build(['driver' => 'database', 'connection' => $name, 'table' => 'cache']);
            $cache->put('request-counter', 1, 60);

            $reader = new PDO("sqlite:$path");
            $reader->beginTransaction();
            $reader->query('select * from cache')->fetchAll();

            $this->assertSame(2, $cache->increment('request-counter'));
            $this->assertSame(2, $cache->get('request-counter'));
        } finally {
            if ($reader?->inTransaction()) {
                $reader->rollBack();
            }
            $reader = null;
            DB::purge($name);
            unlink($path);
        }
    }
}
