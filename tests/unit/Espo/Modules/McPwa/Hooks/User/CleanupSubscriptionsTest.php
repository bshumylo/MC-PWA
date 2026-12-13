<?php

namespace tests\unit\Espo\Modules\McPwa\Hooks\User;

use Espo\Modules\McPwa\Classes\Push\SubscriptionRemover;
use Espo\Modules\McPwa\Hooks\User\CleanupSubscriptions;
use Espo\ORM\Entity;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use PHPUnit\Framework\TestCase;

class CleanupSubscriptionsTest extends TestCase
{
    public function testRemovedUserLosesAllSubscriptions(): void
    {
        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())->method('removeForUser')->with('user-1');

        (new CleanupSubscriptions($remover))->afterRemove($this->createUser(), RemoveOptions::fromAssoc([]));
    }

    public function testDeactivatedUserLosesAllSubscriptions(): void
    {
        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->once())->method('removeForUser')->with('user-1');

        $user = $this->createUser(isNew: false, isActive: false, isActiveChanged: true);

        (new CleanupSubscriptions($remover))->afterSave($user, SaveOptions::fromAssoc([]));
    }

    public function testActiveUserKeepsSubscriptions(): void
    {
        $remover = $this->createMock(SubscriptionRemover::class);
        $remover->expects($this->never())->method('removeForUser');

        $user = $this->createUser(isNew: false, isActive: true, isActiveChanged: true);

        (new CleanupSubscriptions($remover))->afterSave($user, SaveOptions::fromAssoc([]));
    }

    private function createUser(bool $isNew = false, bool $isActive = false, bool $isActiveChanged = false): Entity
    {
        $user = $this->createStub(Entity::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isNew')->willReturn($isNew);
        $user->method('get')->willReturnCallback(fn (string $name) => $name === 'isActive' ? $isActive : null);
        $user->method('isAttributeChanged')->willReturnCallback(
            fn (string $name) => $name === 'isActive' && $isActiveChanged
        );

        return $user;
    }
}
