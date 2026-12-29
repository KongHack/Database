<?php

namespace GCWorld\Database;

use Exception;
use GCWorld\Interfaces\Database\DatabaseInterface;
use GCWorld\Interfaces\Database\DatabaseStatementInterface;
use GCWorld\Database\Query\SelectBuilder;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Class Database
 * @package GCWorld\Database
 */
class Database extends PDO implements DatabaseInterface
{
    const DEBUG_OFF      = 0;
    const DEBUG_BASIC    = 1;
    const DEBUG_ADVANCED = 2;

    /**
     * Borrowing strings from here:
     * https://stackoverflow.com/questions/22932723/error-while-sending-stmt-prepare-packet-pid-2
     */
    const RECONNECT_STRINGS = [
        'server has gone away',
        'no connection to the server',
        'Lost connection',
        'is dead or not enabled',
        'Error while sending',
        'decryption failed or bad record mac',
        'SSL connection has been closed unexpectedly',
        'Connection reset by peer'
    ];

    /** @var array<string, mixed> */
    protected array $connection_details = [];
    protected int $deadlock_retries     = 0;
    protected int $deadlock_retries_max = 10;
    protected int $deadlock_usleep      = 1000;
    protected int $general_retries      = 0;
    protected int $general_retries_max  = 10;
    protected int $connect_retries      = 0;
    protected int $connect_retries_max  = 10;
    protected int $debugLevel           = 0;
    /** @var array<string, array{query: string, times: list<array{params: mixed, time: float}>}> */
    protected array $debugTiming = [];
    protected bool $trackPath            = false;
    protected DatabasePool $pool;
    private bool $managingTransaction = false;
    private ?Throwable $transactionFailure = null;

    /**
     * @param string            $dsn
     * @param string|null       $username
     * @param string|null       $password
     * @param array<int, mixed>|null $options
     * @param DatabasePool|null $pool
     */
    public function __construct(
        #[\SensitiveParameter] string $dsn,
        #[\SensitiveParameter] ?string $username = null,
        #[\SensitiveParameter] ?string $password = null,
        #[\SensitiveParameter] ?array $options = null,
        ?DatabasePool $pool = null
    ) {
        $this->connection_details['dsn']      = $dsn;
        $this->connection_details['username'] = $username;
        $this->connection_details['password'] = $password;
        $this->connection_details['options']  = $options;

        if ($pool === null) {
            $pool = new DatabasePool($dsn, $username, $password, $options);
        }
        $this->pool = $pool;

        $config                     = Config::getInstance()->getConfig();
        $this->deadlock_retries_max = $config['deadlock_retries'] ?? $this->deadlock_retries_max;
        $this->deadlock_usleep      = $config['deadlock_usleep'] ?? $this->deadlock_usleep;

        $this->doConnect($dsn, $username, $password, $options);
    }

    /**
     * @param string $dsn
     * @param string|null $username
     * @param string|null $password
     * @param array<int, mixed>|null $options
     * @return void
     * @throws Exception
     */
    protected function doConnect(
        #[\SensitiveParameter] string $dsn,
        #[\SensitiveParameter] ?string $username,
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?array $options
    ): void {
        $this->connect_retries = 0;
        while (true) {
            try {
                $this->openConnection($dsn, $username, $password, $options);
                $this->connect_retries = 0;

                return;
            } catch (Exception $failure) {
                if ($this->connect_retries >= $this->connect_retries_max) {
                    throw $failure;
                }

                foreach (self::RECONNECT_STRINGS as $string) {
                    if (stripos($failure->getMessage(), $string) !== false) {
                        ++$this->connect_retries;
                        usleep(250);
                        continue 2;
                    }
                }

                throw $failure;
            }
        }
    }

    /** @param array<int, mixed>|null $options */
    protected function openConnection(
        #[\SensitiveParameter] string $dsn,
        #[\SensitiveParameter] ?string $username,
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?array $options
    ): void {
        parent::__construct($dsn, $username, $password, $options);
    }

    /**
     * @return bool
     */
    public function ping(): bool
    {
        try {
            $this->query('SELECT 1');
        } catch (PDOException) {
            return false;
        }

        return true;
    }

    /**
     * @param string $table
     * @return bool
     */
    public function tableExists(string $table): bool
    {
        $tmp  = explode('.', $table);
        if (count($tmp) == 2) {
            $db = $tmp[0];
            $table = $tmp[1];
        } else {
            $db = $this->getWorkingDatabaseName();
        }

        $sql = 'SELECT * 
                FROM information_schema.tables
                WHERE table_schema = :db
                  AND table_name = :table
                LIMIT 1;';
        $qry = $this->prepare($sql);
        $qry->execute([
            ':db'   => $db,
            ':table' => $table,
        ]);
        $row = $qry->fetch();
        $qry->closeCursor();

        return is_array($row);
    }

    /**
     * @return string
     */
    public function getWorkingDatabaseName(): string
    {
        $stmt = $this->query('select database()');
        $name = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $name;
    }

    /**
     * @param string $table
     * @param string|null $schema
     * @return bool|string
     */
    public function getTableComment(string $table, ?string $schema = null): bool|string
    {
        if (str_contains($table, '.')) {
            $tmp = explode('.', $table);
            $table = $tmp[1];
            $schema = $tmp[0];
        }
        if ($schema == null) {
            $schema = $this->getWorkingDatabaseName();
        }

        $sql = 'SELECT TABLE_COMMENT AS comment
               FROM information_schema.TABLES
               WHERE TABLE_NAME = :table
               AND TABLE_SCHEMA = :schema';
        $qry = $this->prepare($sql);
        $qry->execute([
            ':table'  => $table,
            ':schema' => $schema,
        ]);
        $row = $qry->fetch();
        $qry->closeCursor();
        if (is_array($row)) {
            return $row['comment'];
        }

        return false;
    }

    /**
     * Note: This is injectible!  Use with caution!
     * @param string $table
     * @param string $comment
     * @return $this
     */
    public function setTableComment(string $table, string $comment): static
    {
        // Apparently this cannot be prepared.  Straight exec.
        $sql = 'ALTER TABLE ' . $table . ' COMMENT = ' . $this->quote($comment);
        $this->exec($sql);

        return $this;
    }

    /**
     * @return $this
     */
    public function setDefaults(): static
    {
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, ['\\GCWorld\\Database\\DatabaseStatement', [$this, $this->pool]]);

        return $this;
    }

    /** @return int|false */
    #[\ReturnTypeWillChange]
    public function exec(string $statement)
    {
        $this->assertManagedTransactionActive();
        try {
            $result = parent::exec($statement);
        } catch (Throwable $failure) {
            $this->recordTransactionFailure($failure);
            throw $failure;
        }
        if ($result === false && $this->managingTransaction) {
            $this->recordTransactionFailure($this->errorInfo());
        }
        return $result;
    }

    /** @return PDOStatement|false */
    #[\ReturnTypeWillChange]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs)
    {
        $this->assertManagedTransactionActive();
        try {
            $result = parent::query($query, $fetchMode, ...$fetchModeArgs);
        } catch (Throwable $failure) {
            $this->recordTransactionFailure($failure);
            throw $failure;
        }
        if ($result === false && $this->managingTransaction) {
            $this->recordTransactionFailure($this->errorInfo());
        }
        return $result;
    }

    /**
     * @param string $query
     * @param array<int, mixed>|null $options
     * @return DatabaseStatement|false
     * @throws Exception
     */
    public function prepare(string $query, ?array $options = null): DatabaseStatement|false
    {
        $this->assertManagedTransactionActive();

        if ($this->trackPath) {
            $trace = debug_backtrace();
            if (count($trace) > 1) {
                $last = $trace[0];
                // @phpstan-ignore-next-line
                if (str_ends_with($last['file'], 'Database.php')) {
                    $last = $trace[1];
                }
                $msg = 'F: ' . $last['file'] . ' | L: ' . $last['line'];
                $msg = '/*!999999 ' . $msg . ' */ ';
                $query = $msg . $query;
            }
        }

        if ($options  == null) {
            $options  = [];
        }

        $inTransaction = $this->inTransaction();
        try {
            /** @var DatabaseStatement|false $return */
            $return = parent::prepare($query, $options);
            if ($return === false && $this->managingTransaction) {
                $this->recordTransactionFailure($this->errorInfo());
            }
            $this->general_retries  = 0;
            $this->deadlock_retries = 0;
            return $return;
        } catch (Throwable $e) {
            $this->recordTransactionFailure($e);
            if ($inTransaction || !$e instanceof Exception) {
                throw $e;
            }
            $msg = $e->getMessage();
            if (
                $this->general_retries >= $this->general_retries_max
                || $this->deadlock_retries >= $this->deadlock_retries_max
            ) {
                throw $e;
            }
            if (stripos($msg, 'deadlock') !== false) {
                ++$this->deadlock_retries;
                usleep($this->deadlock_usleep);
                return $this->prepare($query, $options);
            }
            foreach (self::RECONNECT_STRINGS as $string) {
                if (stripos($msg, $string) !== false) {
                    ++$this->general_retries;
                    usleep(250);
                    $this->reconnect();
                    usleep(250);

                    return $this->prepare($query, $options);
                }
            }
            throw $e;
        }
    }

    /**
     * Attempts to reconnect to the DB
     * @return void
     */
    public function reconnect(): void
    {
        if ($this->managingTransaction || $this->inTransaction()) {
            throw new RuntimeException('Cannot reconnect during a transaction');
        }

        $this->__construct(
            $this->connection_details['dsn'],
            $this->connection_details['username'],
            $this->connection_details['password'],
            $this->connection_details['options'],
            $this->pool
        );
    }

    /**
     * Run a callback and commit its writes on this connection.
     *
     * With retries enabled, the callback may be invoked more than once.
     * Let database errors propagate and leave transaction boundaries to this method.
     *
     * @template T
     * @param callable(self): T $callback
     * @param int $deadlockRetries Number of additional attempts after an InnoDB deadlock.
     * @return T
     */
    public function transactional(callable $callback, int $deadlockRetries = 0): mixed
    {
        if ($deadlockRetries < 0) {
            throw new InvalidArgumentException('Deadlock retry count must be zero or greater');
        }
        if ($this->managingTransaction || $this->inTransaction()) {
            throw new RuntimeException('Cannot nest a managed transaction');
        }

        $this->managingTransaction = true;
        try {
            for ($attempt = 0;; ++$attempt) {
                $this->transactionFailure = null;
                if (!$this->beginTransaction()) {
                    throw new RuntimeException('Could not begin transaction');
                }

                $committing = false;
                try {
                    $result = $callback($this);
                    $this->assertManagedTransactionActive();
                    $committing = true;
                    if (!$this->commit()) {
                        throw new RuntimeException('Could not commit transaction');
                    }
                    return $result;
                } catch (Throwable $failure) {
                    try {
                        if ($this->inTransaction() && !$this->rollBack()) {
                            throw new RuntimeException('Rollback returned false');
                        }
                    } catch (Throwable $rollbackFailure) {
                        throw new RuntimeException(
                            'Transaction cleanup failed: ' . $rollbackFailure->getMessage(),
                            0,
                            $failure,
                        );
                    }

                    // A commit error can leave the outcome unknown. Never replay it.
                    if (
                        $committing
                        || $attempt >= $deadlockRetries
                        || !$failure instanceof PDOException
                        || ($failure->errorInfo[0] ?? null) !== '40001'
                        || (int) ($failure->errorInfo[1] ?? 0) !== 1213
                    ) {
                        throw $failure;
                    }

                    usleep($this->deadlock_usleep);
                }
            }
        } finally {
            $this->transactionFailure = null;
            $this->managingTransaction = false;
        }
    }

    /** @internal */
    public function assertManagedTransactionActive(): void
    {
        if (!$this->managingTransaction) {
            return;
        }
        if ($this->transactionFailure !== null) {
            throw $this->transactionFailure;
        }
        if (!$this->inTransaction()) {
            throw new RuntimeException('Managed transaction ended before the callback completed');
        }
    }

    /**
     * PDO can still report an active transaction after the server rolls it back.
     *
     * @internal
     * @param Throwable|array<int, mixed> $failure
     */
    public function recordTransactionFailure(Throwable|array $failure): void
    {
        if (!$this->managingTransaction || $this->transactionFailure !== null) {
            return;
        }
        if ($failure instanceof Throwable) {
            $this->transactionFailure = $failure;
            return;
        }
        $exception = new PDOException((string) ($failure[2] ?? 'Database statement failed'));
        $exception->errorInfo = $failure;
        $this->transactionFailure = $exception;
    }

    /**
     * @param int $retries
     * @return void
     */
    public function setDeadlockRetriesMax(int $retries = 0): void
    {
        $this->deadlock_retries_max = $retries;
    }

    /**
     * @param int $usleep_time
     * @return void
     */
    public function setDeadlockUSleep(int $usleep_time = 1000): void
    {
        $this->deadlock_usleep = $usleep_time;
    }

    /**
     * @return int
     */
    public function getDeadlockRetries(): int
    {
        return $this->deadlock_retries;
    }

    /**
     * @return int
     */
    public function getDeadlockRetriesMax(): int
    {
        return $this->deadlock_retries_max;
    }

    /**
     * @return int
     */
    public function getDeadlockUSleep(): int
    {
        return $this->deadlock_usleep;
    }

    /**
     * @param null|string $name
     * @return string|false
     */
    public function lastInsertId(?string $name = null): string|false
    {
        return parent::lastInsertId($name);
    }

    /**
     * @param int $level
     * @return $this
     */
    public function setDebugLevel(int $level = self::DEBUG_OFF): static
    {
        $this->debugLevel = $level;

        return $this;
    }

    /**
     * @return int
     */
    public function getDebugLevel(): int
    {
        return $this->debugLevel;
    }

    /**
     * @return array<string, array{query: string, times: list<array{params: mixed, time: float}>}>
     */
    public function getDebugTiming(): array
    {
        return $this->debugTiming;
    }

    /**
     * @param string $query
     * @param mixed  $params
     * @param float  $time
     * @return bool
     */
    public function addDebugTimingEntry(string $query, mixed $params, float $time): bool
    {
        $hash                     = md5($query);
        $this->debugTiming[$hash] = [
            'query' => $query,
            'times' => [],
        ];

        $this->debugTiming[$hash]['times'][] = [
            'params' => $params,
            'time'   => $time,
        ];

        return true;
    }

    /**
     * @return bool
     */
    public function disconnect(): bool
    {
        $query = 'SHOW PROCESSLIST -- ' . uniqid('pdo_mysql_close ', true);
        try {
            $list = $this->query($query)->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return true;
        }
        foreach ($list as $thread) {
            if ($thread['Info'] === $query) {
                try {
                    $this->query('KILL ' . $thread['Id']);
                } catch (\PDOException) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param bool $track
     */
    public function setTrackPath(bool $track): void
    {
        $this->trackPath = $track;
    }

    /**
     * @return bool
     */
    public function getTrackPath(): bool
    {
        return $this->trackPath;
    }

    public function selectBuilder(): SelectBuilder
    {
        return new SelectBuilder($this);
    }
}
