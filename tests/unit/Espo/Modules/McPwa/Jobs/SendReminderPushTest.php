<?php

namespace tests\unit\Espo\Modules\McPwa\Jobs;

use Espo\Core\AclManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Modules\McPwa\Classes\Push\Dispatcher;
use Espo\Modules\McPwa\Classes\Push\UserPreferences;
use Espo\Modules\McPwa\Jobs\SendReminderPush;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The every-minute reminder job reads at most 500 reminders per run and loads each user once.
 */
class SendReminderPushTest extends TestCase
{
    private const LIMIT = 500;

    public function testFullBatchLeavesTheLastSecondToTheNextRun(): void
    {
        $reminders = [];

        for ($i = 0; $i < self::LIMIT - 1; $i++) {
            $reminders[] = $this->createReminder('2026-12-13 10:00:00', null);
        }

        // The batch is full and ends at another second: that reminder waits for the next run.
        $reminders[] = $this->createReminder('2026-12-13 10:00:30', 'user-9');

        $entityManager = $this->createEntityManager($reminders);
        $entityManager->expects($this->never())->method('getEntityById');

        $writer = $this->createMock(ConfigWriter::class);
        $writer->expects($this->once())->method('set')->with('pwaReminderPushCheckedAt', '2026-12-13 10:00:00');
        $writer->expects($this->once())->method('save');

        $this->createJob($entityManager, $writer)->run();
    }

    public function testFullBatchOfOneSecondIsTakenWhole(): void
    {
        $reminders = [];

        for ($i = 0; $i < self::LIMIT; $i++) {
            $reminders[] = $this->createReminder('2026-12-13 10:00:00', null);
        }

        $entityManager = $this->createEntityManager($reminders);
        $entityManager->expects($this->never())->method('getEntityById');

        $writer = $this->createMock(ConfigWriter::class);
        $writer->expects($this->once())->method('set')->with('pwaReminderPushCheckedAt', '2026-12-13 10:00:00');

        $log = $this->createMock(Log::class);
        $log->expects($this->once())->method('warning')->with($this->stringContains('some are skipped'));

        $this->createJob($entityManager, $writer, $log)->run();
    }

    public function testEachUserIsLoadedOnce(): void
    {
        $reminders = [
            $this->createReminder('2026-12-13 10:00:00', 'user-1'),
            $this->createReminder('2026-12-13 10:00:10', 'user-1'),
            $this->createReminder('2026-12-13 10:00:20', 'user-1'),
        ];

        // An inactive user gets no push, so the job stops after loading the user.
        $user = $this->createStub(User::class);
        $user->method('isActive')->willReturn(false);

        $entityManager = $this->createEntityManager($reminders);
        $entityManager->expects($this->once())
            ->method('getEntityById')
            ->with('User', 'user-1')
            ->willReturn($user);

        $this->createJob($entityManager, $this->createStub(ConfigWriter::class))->run();
    }

    private function createReminder(string $remindAt, ?string $userId): Entity
    {
        $reminder = $this->createStub(Entity::class);
        $reminder->method('get')->willReturnCallback(fn (string $name) => match ($name) {
            'remindAt' => $remindAt,
            'userId' => $userId,
            default => null,
        });

        return $reminder;
    }

    /**
     * @param list<Entity> $reminders
     * @return EntityManager&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createEntityManager(array $reminders): EntityManager
    {
        $select = $this->createStub(RDBSelectBuilder::class);
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('find')->willReturn(new EntityCollection($reminders));

        $repository = $this->createStub(RDBRepository::class);
        $repository->method('where')->willReturn($select);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturn($repository);

        return $entityManager;
    }

    private function createJob(EntityManager $entityManager, ConfigWriter $writer, ?Log $log = null): SendReminderPush
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $name) => in_array($name, ['pwaEnabled', 'pwaPushEnabled'], true) ? true : null
        );

        $factory = $this->createStub(InjectableFactory::class);
        $factory->method('create')->willReturn($writer);

        return new SendReminderPush(
            $config,
            $entityManager,
            $this->createStub(Dispatcher::class),
            $this->createStub(UserPreferences::class),
            $this->createStub(Language::class),
            $log ?? $this->createStub(Log::class),
            $factory,
            $this->createStub(AclManager::class),
        );
    }
}
