<?php

declare(strict_types=1);

namespace Loupe\Loupe\Tests\Unit\Internal;

use Doctrine\DBAL\DriverManager;
use Loupe\Loupe\Exception\IndexException;
use Loupe\Loupe\Internal\ConnectionPool;
use Loupe\Loupe\Internal\TicketHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class TicketHandlerTest extends TestCase
{
    #[DataProvider('writerPositions')]
    public function testWriterWaitStopsWhenTheIndexRemainsLocked(bool $waitBehindAnotherTicket): void
    {
        $path = sys_get_temp_dir().'/loupe-tickets-'.bin2hex(random_bytes(8));

        $filesystem = new Filesystem();
        $filesystem->mkdir($path);

        try {
            $firstPool = $this->createPool($path);
            $first = new TicketHandler($firstPool, new NullLogger());

            $nextPool = $this->createPool($path);
            $nextPool->loupeConnection->executeStatement('PRAGMA busy_timeout = 0');

            $next = new TicketHandler($nextPool, new NullLogger(), maxIdleSeconds: 1);

            if ($waitBehindAnotherTicket) {
                $first->acquire();
            } else {
                // Model a competing SQLite writer without a Loupe ticket
                $firstPool->loupeConnection->executeStatement('BEGIN EXCLUSIVE');
            }

            try {
                $next->acquire();

                $this->fail('Expected the writer to stop waiting for the lock');
            } catch (IndexException $exception) {
                $this->assertStringContainsString('Timed out waiting for Loupe writer ticket', $exception->getMessage());

                $next->abort();
            } finally {
                if ($waitBehindAnotherTicket) {
                    $first->release();
                } else {
                    $firstPool->loupeConnection->executeStatement('ROLLBACK');
                }
            }

            $next->acquire();
            $next->release();

            $this->assertSame(0, (int) $firstPool->ticketConnection->fetchOne('SELECT COUNT(*) FROM tickets'));
        } finally {
            $filesystem->remove($path);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function writerPositions(): iterable
    {
        yield 'at the head' => [false];
        yield 'behind another writer' => [true];
    }

    private function createPool(string $path): ConnectionPool
    {
        return new ConnectionPool(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path.'/loupe.db']),
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path.'/tickets.db']),
        );
    }
}
