<?php

namespace GCWorld\Database;

/**
 * DatabasePool Class
 */
class DatabasePool
{
    /** @var list<Database> */
    protected array $free = [];

    /** @var \SplObjectStorage<Database, null> */
    protected \SplObjectStorage $inUse;
    protected int $max;

    /**
     * @param string $dsn
     * @param string|null $username
     * @param string|null $password
     * @param array<int, mixed>|null $options
     * @param int $maxSize
     */
    public function __construct(
        protected readonly string $dsn,
        protected readonly ?string $username = null,
        protected readonly ?string $password = null,
        protected readonly ?array $options = null,
        int $maxSize = 8
    ) {
        $this->inUse = new \SplObjectStorage();
        $this->max   = max(1, $maxSize);
    }

    /**
     * @return Database
     */
    public function get(): Database
    {
        if ($out = array_pop($this->free)) {
            $this->inUse[$out] = null;
            return $out;
        }
        if (count($this->inUse) >= $this->max) {
            throw new \RuntimeException('Database pool exhausted for this request');
        }

        $cDB = new Database($this->dsn, $this->username, $this->password, $this->options);
        $cDB->setDefaults();
        $this->inUse[$cDB] = null;

        return $cDB;
    }

    /**
     * @param Database $cDB
     * @return void
     */
    public function put(Database $cDB): void
    {
        if (!isset($this->inUse[$cDB])) {
            return;
        }

        unset($this->inUse[$cDB]);
        try {
            // @phpstan-ignore booleanOr.rightAlwaysTrue (Rollback changes PDO's transaction state.)
            if ($cDB->inTransaction() && (!$cDB->rollBack() || $cDB->inTransaction())) {
                return;
            }
        } catch (\Throwable) {
            // Discard the connection without masking a failure in the borrower.
            return;
        }

        $this->free[] = $cDB;
    }

    /**
     * @param callable $fn
     * @return mixed
     */
    public function with(callable $fn): mixed
    {
        $cDB = $this->get();
        try {
            return $fn($cDB);
        } finally {
            $this->put($cDB);
        }
    }
}
