<?php

namespace tests\unit\Espo\Modules\McPwa\Classes\Install;

use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Log;
use Espo\Modules\McPwa\Classes\Install\LegacyExtensionCleanup;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\TestCase;

class LegacyExtensionCleanupTest extends TestCase
{
    private string $filesDir = '';

    protected function setUp(): void
    {
        $this->filesDir = sys_get_temp_dir() . '/pwa-legacy-' . bin2hex(random_bytes(4));
        mkdir($this->filesDir);
    }

    protected function tearDown(): void
    {
        @rmdir($this->filesDir);
    }

    public function testOwnFileListIsAccepted(): void
    {
        $this->assertTrue(LegacyExtensionCleanup::isOwnFileList([
            'custom/Espo/Modules/McPwa/Resources/module.json',
            'client/custom/modules/mc-pwa/pwa-init.js',
        ]));
    }

    public function testFileListWithForeignFilesIsRejected(): void
    {
        $this->assertFalse(LegacyExtensionCleanup::isOwnFileList([
            'custom/Espo/Modules/McPwa/Resources/module.json',
            'custom/Espo/Modules/Other/Resources/module.json',
        ]));
        $this->assertFalse(LegacyExtensionCleanup::isOwnFile('custom/Espo/Modules/McPwa/../Other/x.php'));
        $this->assertFalse(LegacyExtensionCleanup::isOwnFile('application/Espo/Core/Application.php'));
        $this->assertFalse(LegacyExtensionCleanup::isOwnFile('custom/Espo/Modules/McPwaOther/x.php'));
    }

    public function testOrphanFilesAreOldFilesThatTheNewPackageLacks(): void
    {
        $this->assertSame(
            ['client/custom/modules/mc-pwa/lib/helpers.js'],
            LegacyExtensionCleanup::getOrphanFileList(
                ['client/custom/modules/mc-pwa/pwa-init.js', 'client/custom/modules/mc-pwa/lib/helpers.js'],
                ['client/custom/modules/mc-pwa/pwa-init.js', 'client/custom/modules/mc-pwa/pwa-sw.js'],
            )
        );
    }

    public function testFileListOfAnUnexpectedTypeIsEmpty(): void
    {
        $this->assertSame([], LegacyExtensionCleanup::normalizeFileList(null));
        $this->assertSame(['a'], LegacyExtensionCleanup::normalizeFileList(['a', 5, null]));
    }

    public function testInstalledOldRecordLosesOrphanFilesAndIsRemoved(): void
    {
        $record = $this->createRecord('oldId1', true, [
            'client/custom/modules/mc-pwa/pwa-init.js',
            'client/custom/modules/mc-pwa/lib/helpers.js',
        ]);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('getFileList')->willReturn(['client/custom/modules/mc-pwa/pwa-init.js']);
        $fileManager->expects($this->once())
            ->method('remove')
            ->with(['client/custom/modules/mc-pwa/lib/helpers.js'], null, true)
            ->willReturn(true);

        $entityManager = $this->createEntityManager([$record]);
        $entityManager->expects($this->once())->method('removeEntity')->with($record);

        $cleanup = new LegacyExtensionCleanup($entityManager, $fileManager, $this->createStub(Log::class));

        $this->assertSame(1, $cleanup->run($this->filesDir));
    }

    public function testRecordWithForeignFilesIsRemovedButForeignFilesStay(): void
    {
        $record = $this->createRecord('oldId2', true, [
            'custom/Espo/Modules/Other/x.php',
            'client/custom/modules/mc-pwa/old.js',
        ]);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('getFileList')->willReturn([]);
        $fileManager->expects($this->once())
            ->method('remove')
            ->with(['client/custom/modules/mc-pwa/old.js'], null, true)
            ->willReturn(true);

        $entityManager = $this->createEntityManager([$record]);
        $entityManager->expects($this->once())->method('removeEntity')->with($record);

        $log = $this->createMock(Log::class);
        $log->expects($this->once())
            ->method('error')
            ->with($this->stringContains('custom/Espo/Modules/Other/x.php'));

        $cleanup = new LegacyExtensionCleanup($entityManager, $fileManager, $log);

        $this->assertSame(1, $cleanup->run($this->filesDir));
    }

    public function testBackslashPathsAreNormalized(): void
    {
        $this->assertSame(
            ['client/custom/modules/mc-pwa/pwa-init.js'],
            LegacyExtensionCleanup::normalizeFileList(['client\\custom\\modules\\mc-pwa\\pwa-init.js'])
        );
    }

    public function testOrphanFileThatCannotBeDeletedStopsTheInstall(): void
    {
        $record = $this->createRecord('oldId5', true, ['client/custom/modules/mc-pwa/a.js']);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('getFileList')->willReturn([]);
        $fileManager->expects($this->once())
            ->method('remove')
            ->willThrowException(new \RuntimeException('Permission denied'));

        $entityManager = $this->createEntityManager([$record]);
        $entityManager->expects($this->never())->method('removeEntity');

        $cleanup = new LegacyExtensionCleanup($entityManager, $fileManager, $this->createStub(Log::class));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not delete the old files');

        $cleanup->run($this->filesDir);
    }

    public function testWithoutPackageFilesNoFileIsDeletedButTheRecordIsRemoved(): void
    {
        $record = $this->createRecord('oldId3', true, ['client/custom/modules/mc-pwa/pwa-init.js']);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('remove');

        $entityManager = $this->createEntityManager([$record]);
        $entityManager->expects($this->once())->method('removeEntity')->with($record);

        $cleanup = new LegacyExtensionCleanup($entityManager, $fileManager, $this->createStub(Log::class));

        $this->assertSame(1, $cleanup->run(null));
    }

    public function testUninstalledOldRecordIsRemovedWithoutDeletingFiles(): void
    {
        $record = $this->createRecord('oldId4', false, ['client/custom/modules/mc-pwa/old.js']);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('getFileList')->willReturn([]);
        $fileManager->expects($this->never())->method('remove');

        $entityManager = $this->createEntityManager([$record]);
        $entityManager->expects($this->once())->method('removeEntity')->with($record);

        $cleanup = new LegacyExtensionCleanup($entityManager, $fileManager, $this->createStub(Log::class));

        $this->assertSame(1, $cleanup->run($this->filesDir));
    }

    /**
     * @param string[] $fileList
     */
    private function createRecord(string $id, bool $isInstalled, array $fileList): Entity
    {
        $record = $this->createStub(Entity::class);
        $record->method('getId')->willReturn($id);
        $record->method('get')->willReturnMap([
            ['isInstalled', $isInstalled],
            ['fileList', $fileList],
        ]);

        return $record;
    }

    /**
     * @param Entity[] $records
     * @return EntityManager&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createEntityManager(array $records): EntityManager
    {
        $collection = new EntityCollection($records);

        $builder = $this->createStub(RDBSelectBuilder::class);
        $builder->method('find')->willReturn($collection);

        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())
            ->method('where')
            ->with(['name' => LegacyExtensionCleanup::LEGACY_NAME])
            ->willReturn($builder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Extension')->willReturn($repository);

        return $entityManager;
    }
}
