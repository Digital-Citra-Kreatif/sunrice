<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;

/** Lets a later transaction finish before deferred storage callbacks run. */
final class DeferredMediaTransactionCallbacks extends DatabaseTransactionsManager
{
    public static function install(): self
    {
        $connection = DB::connection();
        $manager = new self([$connection->getName()]);
        $manager->begin($connection->getName(), $connection->transactionLevel());
        $connection->setTransactionManager($manager);

        return $manager;
    }

    public bool $defer = true;

    /** @var list<callable> */
    private array $callbacks = [];

    public function addCallback($callback)
    {
        return parent::addCallback(fn () => $this->runOrDefer($callback));
    }

    public function addCallbackForRollback($callback)
    {
        return parent::addCallbackForRollback(fn () => $this->runOrDefer($callback));
    }

    private function runOrDefer(callable $callback): void
    {
        if ($this->defer) {
            $this->callbacks[] = $callback;
        } else {
            $callback();
        }
    }

    public function flush(): void
    {
        foreach ($this->callbacks as $callback) {
            $callback();
        }
    }
}
