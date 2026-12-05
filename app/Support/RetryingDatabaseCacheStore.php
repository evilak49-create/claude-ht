<?php

namespace App\Support;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Throwable;

class RetryingDatabaseCacheStore extends DatabaseStore
{
    protected function incrementOrDecrement($key, $value, Closure $callback)
    {
        if (! $this->connection instanceof SQLiteConnection || $this->connection->transactionLevel() !== 0) {
            return parent::incrementOrDecrement($key, $value, $callback);
        }

        // A deferred SQLite transaction must start over when another writer
        // commits after its read. Retrying just the UPDATE keeps the stale snapshot.
        return retry(
            4,
            fn () => parent::incrementOrDecrement($key, $value, $callback),
            fn (int $attempt) => random_int(5, 15) * $attempt,
            fn (Throwable $error) => $error instanceof QueryException
                && in_array(((int) ($error->errorInfo[1] ?? 0)) & 0xFF, [5, 6], true),
        );
    }
}
