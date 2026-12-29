<?php

declare(strict_types=1);

namespace GCWorld\Database\Tests;

use GCWorld\Database\Database;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    public function testUnknownDriverFailsAtConstruction(): void
    {
        $this->expectException(PDOException::class);
        new Database('nonexistentdriver:');
    }

    /** @return iterable<string, array{string, int}> */
    public static function failures(): iterable
    {
        yield 'permanent' => ['Access denied', 1];
        yield 'exhausted' => ['Lost connection', 3];
    }

    #[DataProvider('failures')]
    public function testOriginalFailureIsPreserved(string $message, int $attempts): void
    {
        $failure = new PDOException($message);
        $probe = new class ('test:') extends Database {
            public int $attempts = 0;

            private ?PDOException $failure = null;

            public function attemptConnection(PDOException $failure): void
            {
                $this->failure = $failure;
                $this->connect_retries_max = 2;
                $this->doConnect('test:', null, null, null);
            }

            /** @param array<int, mixed>|null $options */
            protected function openConnection(
                string $dsn,
                ?string $username,
                ?string $password,
                ?array $options
            ): void {
                if ($this->failure === null) {
                    return;
                }
                ++$this->attempts;
                throw $this->failure;
            }
        };

        try {
            $probe->attemptConnection($failure);
            self::fail('A failed connection returned normally.');
        } catch (PDOException $error) {
            self::assertSame($failure, $error);
            self::assertSame($attempts, $probe->attempts);
        }
    }
}
