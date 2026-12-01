<?php

declare(strict_types=1);

namespace GCWorld\Database\Tests;

use GCWorld\Database\Database;
use GCWorld\Database\DatabasePool;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TransactionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required for transaction lifecycle tests');
        }
    }

    public function testCommitsBusinessAndAuditWritesAndReturnsResult(): void
    {
        $db = $this->database();

        $result = $db->transactional(static function (Database $db): string {
            $db->exec('INSERT INTO jobs VALUES (1)');
            $db->exec('INSERT INTO audit_log VALUES (1)');
            return 'committed';
        });

        self::assertSame('committed', $result);
        self::assertFalse($db->inTransaction());
        self::assertSame([1, 1], $this->rowCounts($db));
    }

    public function testRollsBackWhenAuditWriteFails(): void
    {
        $db = $this->database();
        $attempts = 0;

        try {
            $db->transactional(static function (Database $db) use (&$attempts): void {
                ++$attempts;
                $db->exec('INSERT INTO jobs VALUES (1)');
                $db->exec('INSERT INTO audit_log VALUES (NULL)');
            }, deadlockRetries: 2);
            self::fail('Expected the audit write to fail');
        } catch (PDOException $failure) {
            self::assertSame('23000', $failure->errorInfo[0] ?? null);
        }

        self::assertSame(1, $attempts);
        self::assertFalse($db->inTransaction());
        self::assertSame([0, 0], $this->rowCounts($db));
    }

    /** @return iterable<string, array{\Closure(Database): mixed}> */
    public static function failingStatements(): iterable
    {
        yield 'exec' => [static fn (Database $db) => $db->exec('INSERT INTO audit_log VALUES (NULL)')];
        yield 'query' => [static fn (Database $db) => $db->query('INSERT INTO audit_log VALUES (NULL)')];
        yield 'prepare' => [static fn (Database $db) => $db->prepare('SELECT missing_column FROM jobs')];
        yield 'execute' => [static fn (Database $db) => $db->prepare('INSERT INTO audit_log VALUES (?)')->execute([null])];
    }

    #[DataProvider('failingStatements')]
    public function testCaughtStatementFailurePreventsFurtherSqlAndCommit(callable $failingStatement): void
    {
        $db = $this->database();
        $statement = $db->prepare('INSERT INTO audit_log VALUES (1)');
        $original = null;

        try {
            $db->transactional(static function (Database $db) use ($failingStatement, $statement, &$original): void {
                $db->exec('INSERT INTO jobs VALUES (1)');
                try {
                    $failingStatement($db);
                    self::fail('Expected the statement to fail');
                } catch (PDOException $failure) {
                    $original = $failure;
                }

                $nextStatements = [
                    static fn () => $db->exec('INSERT INTO audit_log VALUES (2)'),
                    static fn () => $db->query('INSERT INTO audit_log VALUES (3)'),
                    static fn () => $db->prepare('SELECT 1'),
                    static fn () => $statement->execute(),
                ];
                foreach ($nextStatements as $nextStatement) {
                    try {
                        $nextStatement();
                        self::fail('Expected further SQL to be rejected');
                    } catch (PDOException $blocked) {
                        self::assertSame($original, $blocked);
                    }
                }
            });
            self::fail('Expected commit to be rejected');
        } catch (PDOException $failure) {
            self::assertSame($original, $failure);
        }

        self::assertSame([0, 0], $this->rowCounts($db));
    }

    public function testSilentStatementFailurePreventsCommit(): void
    {
        $db = $this->database();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        try {
            $db->transactional(static function (Database $db): void {
                $db->exec('INSERT INTO jobs VALUES (1)');
                $statement = $db->prepare('INSERT INTO audit_log VALUES (?)');
                self::assertFalse($statement->execute([null]));
            });
            self::fail('Expected commit to be rejected');
        } catch (PDOException $failure) {
            self::assertSame('23000', $failure->errorInfo[0] ?? null);
        }

        self::assertSame([0, 0], $this->rowCounts($db));
    }

    public function testRejectsSqlAfterUnderlyingTransactionEndsWithoutStatementError(): void
    {
        $db = $this->database();

        try {
            $db->transactional(static function (Database $db): void {
                $db->exec('INSERT INTO jobs VALUES (1)');
                $db->exec('ROLLBACK');
                $db->exec('INSERT INTO audit_log VALUES (1)');
            });
            self::fail('Expected the ended transaction to be rejected');
        } catch (RuntimeException $failure) {
            self::assertSame('Managed transaction ended before the callback completed', $failure->getMessage());
        }

        self::assertSame([0, 0], $this->rowCounts($db));
    }

    public function testReplaysEntireCallbackAfterDeadlock(): void
    {
        $db = $this->database();
        $db->setDeadlockUSleep(0);
        $attempts = 0;

        $db->transactional(static function (Database $db) use (&$attempts): void {
            ++$attempts;
            $db->exec('INSERT INTO jobs VALUES (1)');

            if ($attempts === 1) {
                // Simulate InnoDB having rolled back before reporting the deadlock.
                $db->rollBack();
                $failure = new PDOException('Deadlock');
                $failure->errorInfo = ['40001', 1213, 'Deadlock'];
                throw $failure;
            }

            $db->exec('INSERT INTO audit_log VALUES (1)');
        }, deadlockRetries: 1);

        self::assertSame(2, $attempts);
        self::assertFalse($db->inTransaction());
        self::assertSame([1, 1], $this->rowCounts($db));
    }

    public function testCommitFailureIsNeverRetried(): void
    {
        $db = new class ('sqlite::memory:') extends Database {
            public function commit(): bool
            {
                $failure = new PDOException('Commit failed');
                $failure->errorInfo = ['40001', 1213, 'Deadlock'];
                throw $failure;
            }
        };
        $attempts = 0;

        try {
            $db->transactional(static function () use (&$attempts): void {
                ++$attempts;
            }, deadlockRetries: 2);
            self::fail('Expected the commit to fail');
        } catch (PDOException $failure) {
            self::assertSame('Commit failed', $failure->getMessage());
        }

        self::assertSame(1, $attempts);
        self::assertFalse($db->inTransaction());
    }

    public function testReconnectCannotReplaceAnActiveConnection(): void
    {
        $db = $this->database();
        $db->beginTransaction();

        try {
            $db->reconnect();
            self::fail('Expected reconnect to be rejected');
        } catch (RuntimeException $failure) {
            self::assertSame('Cannot reconnect during a transaction', $failure->getMessage());
            self::assertTrue($db->inTransaction());
        } finally {
            $db->rollBack();
        }
    }

    public function testDirtyConnectionIsRolledBackBeforeTheNextBorrower(): void
    {
        $pool = new DatabasePool('sqlite::memory:', maxSize: 1);
        $db = $pool->get();
        $db->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY)');
        $pool->put($db);
        $failure = new RuntimeException('Borrower failed');

        try {
            $pool->with(static function (Database $db) use ($failure): void {
                $db->beginTransaction();
                $db->exec('INSERT INTO audit_log VALUES (1)');
                throw $failure;
            });
            self::fail('Expected the borrower exception');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        $pool->with(static function (Database $borrowed) use ($db): void {
            self::assertSame($db, $borrowed);
            self::assertFalse($borrowed->inTransaction());
            self::assertSame(0, $borrowed->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
        });
    }

    private function database(): Database
    {
        $db = (new Database('sqlite::memory:'))->setDefaults();
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY)');
        $db->exec('CREATE TABLE audit_log (job_id INTEGER NOT NULL UNIQUE)');
        return $db;
    }

    /** @return array{int, int} */
    private function rowCounts(Database $db): array
    {
        return [
            (int) $db->query('SELECT COUNT(*) FROM jobs')->fetchColumn(),
            (int) $db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
        ];
    }
}
