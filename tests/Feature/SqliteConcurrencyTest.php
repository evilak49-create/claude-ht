<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\TestCase;

class SqliteConcurrencyTest extends TestCase
{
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
