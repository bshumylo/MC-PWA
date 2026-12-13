<?php

namespace tests\unit\Espo\Modules\McPwa\Classes\Push;

use Espo\Core\Utils\Log;
use Espo\Modules\McPwa\Classes\Push\Dispatcher;
use Espo\Modules\McPwa\Classes\Push\ExpiredSubscriptionException;
use Espo\Modules\McPwa\Classes\Push\SubscriptionRemover;
use Espo\Modules\McPwa\Classes\Push\WebPushSender;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

class DispatcherTest extends TestCase
{
    public function testExpiredSubscriptionIsDeletedForReal(): void
    {
        $sender = $this->createStub(WebPushSender::class);
        $sender->method('send')->willThrowException(new ExpiredSubscriptionException('Gone'));

        $entityManager = $this->createMock(EntityManager::class);
        // Marking the row as deleted would keep the unique endpoint hash.
        $entityManager->expects($this->never())->method('removeEntity');

        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())->method('remove')->with('sub-1');

        $subscription = $this->createStub(Entity::class);
        $subscription->method('getId')->willReturn('sub-1');

        $dispatcher = new Dispatcher($sender, $entityManager, $this->createStub(Log::class), $remover);

        $this->assertSame(Dispatcher::EXPIRED, $dispatcher->deliver($subscription, '{}'));
    }
}
