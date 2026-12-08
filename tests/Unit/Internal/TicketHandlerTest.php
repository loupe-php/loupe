<?php

declare(strict_types=1);

namespace Loupe\Loupe\Tests\Unit\Internal;

use Doctrine\DBAL\DriverManager;
use Loupe\Loupe\Exception\IndexException;
use Loupe\Loupe\Internal\ConnectionPool;
use Loupe\Loupe\Internal\TicketHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class TicketHandlerTest extends TestCase
{
    public function testWorkerFailsInsteadOfWaitingForATicketRemovedByTheFailsafe(): void
    {
        $path = sys_get_temp_dir().'/loupe-tickets-'.bin2hex(random_bytes(8));

        $filesystem = new Filesystem();
        $filesystem->mkdir($path);

        try {
            $firstPool = $this->createPool($path);
            $first = new TicketHandler($firstPool, new NullLogger());
            $next = new TicketHandler($this->createPool($path), new NullLogger());
            $first->claimTicket();
            $nextTicket = $next->claimTicket();

            // Simulate a first worker still preparing its write when the next worker runs recovery
            $failsafe = new \ReflectionMethod(TicketHandler::class, 'runFailsafe');
            $failsafe->invoke($next);
            $failsafe->invoke($next);

            $this->assertSame($nextTicket, (int) $firstPool->ticketConnection->fetchOne('SELECT MIN(id) FROM tickets'));

            try {
                $first->acquire();

                $this->fail('Expected the first worker to stop waiting for its ticket');
            } catch (IndexException $exception) {
                $this->assertStringContainsString('is no longer in the queue', $exception->getMessage());

                $first->abort();
            }

            $next->acquire();
            $next->release();

            $this->assertSame(0, (int) $firstPool->ticketConnection->fetchOne('SELECT COUNT(*) FROM tickets'));
        } finally {
            $filesystem->remove($path);
        }
    }

    private function createPool(string $path): ConnectionPool
    {
        return new ConnectionPool(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path.'/loupe.db']),
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path.'/tickets.db']),
        );
    }
}
