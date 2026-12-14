<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Support\Copy;
use WeakMap;

class CloudflareSettingsLock
{
    /** @var WeakMap<Connection, Lock>|null */
    private static ?WeakMap $held = null;

    /**
     * Hold the settings lock around an outer operation, releasing it even if commit callbacks fail.
     *
     * @template T
     *
     * @param  Closure(): T  $operation  Work protected by the settings lock.
     * @param  string  $errorKey  Validation field for lock failures.
     * @param  string  $busyCopy  Copy key describing a busy lock.
     * @return T Result of the protected operation.
     */
    public function synchronized(Closure $operation, string $errorKey = 'backup_location', string $busyCopy = 'forms.sites.backup-location.settings-busy'): mixed
    {
        $connection = DB::connection();
        self::$held ??= new WeakMap;
        if (isset(self::$held[$connection])) {
            return $operation();
        }
        if ($connection->transactionLevel() > 0
            && app('db.transactions')->callbackApplicableTransactions()->contains(fn ($transaction) => $transaction->connection === $connection->getName())) {
            throw ValidationException::withMessages([$errorKey => Copy::text('forms.sites.backup-location.transaction-active')]);
        }
        $lock = Cache::lock('cloudflare-integration-settings', 900);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([$errorKey => Copy::text($busyCopy)]);
        }
        self::$held[$connection] = $lock;
        try {
            return $operation();
        } finally {
            unset(self::$held[$connection]);
            $lock->release();
        }
    }

    /**
     * Run a database transaction within an outer settings lock scope.
     *
     * @template T
     *
     * @param  Closure(): T  $operation  Database work protected by the settings lock.
     * @return T Result of the protected transaction.
     */
    public function transaction(Closure $operation): mixed
    {
        return $this->synchronized(fn () => DB::transaction($operation));
    }
}
