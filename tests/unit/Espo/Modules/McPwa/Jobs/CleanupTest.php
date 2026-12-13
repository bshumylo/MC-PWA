<?php

namespace tests\unit\Espo\Modules\McPwa\Jobs;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Modules\McPwa\Classes\Push\SubscriptionRemover;
use Espo\Modules\McPwa\Jobs\Cleanup;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

class CleanupTest extends TestCase
{
    public function testDailyJobPurgesRowsMarkedAsDeleted(): void
    {
        // Both retention rules are off, so only the purge runs.
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturn(0);

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())
            ->method('purgeMarkedDeleted')
            ->willReturn(4);

        $log = $this->createMock(Log::class);
        $log->expects($this->once())->method('info')->with($this->stringContains('purged 4'));

        $job = new Cleanup($config, $this->createStub(EntityManager::class), $log, $remover);
        $job->run();
    }
}
