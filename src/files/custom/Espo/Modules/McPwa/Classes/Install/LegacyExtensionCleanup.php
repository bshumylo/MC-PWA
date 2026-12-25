<?php

namespace Espo\Modules\McPwa\Classes\Install;

use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Log;
use Espo\ORM\EntityManager;

/**
 * Removes the extension records of the old name "MC PWA" (versions up to 1.3.4).
 *
 * EspoCRM finds the installed version of an extension by the name in the manifest.
 * Since 1.4.0 the name is "PWA", so the installer treats 1.4.0 as a new extension:
 * it does not uninstall the old version and keeps the old record "MC PWA" as installed.
 * Both records then own the same files. If an administrator later uninstalled
 * "MC PWA", EspoCRM would delete these files and run the old uninstall scripts,
 * which delete the push subscriptions, the settings and the VAPID keys.
 *
 * This class does what EspoCRM does in an ordinary upgrade. For each old record:
 * - it deletes the old files that the new version does not have;
 * - it deletes the stored package of the old version;
 * - it deletes the old record.
 * The data of the extension (subscriptions, settings, keys) stays.
 */
class LegacyExtensionCleanup
{
    public const LEGACY_NAME = 'MC PWA';

    /** The only folders that the extension owns. */
    public const OWN_PATH_PREFIXES = [
        'custom/Espo/Modules/McPwa/',
        'client/custom/modules/mc-pwa/',
    ];

    private const PACKAGE_DIR = 'data/upload/extensions';
    private const BACKUP_DIR = 'data/.backup/extensions';

    public function __construct(
        private EntityManager $entityManager,
        private FileManager $fileManager,
        private Log $log,
    ) {}

    /**
     * @param ?string $newFilesDir The "files" folder of the package that is being installed.
     *   If it is null or absent, old files are not deleted.
     * @return int The number of old records that were removed.
     */
    public function run(?string $newFilesDir): int
    {
        $records = $this->entityManager
            ->getRDBRepository('Extension')
            ->where(['name' => self::LEGACY_NAME])
            ->find();

        $newFileList = $this->getNewFileList($newFilesDir);

        $count = 0;

        foreach ($records as $record) {
            $id = (string) $record->getId();
            $fileList = self::normalizeFileList($record->get('fileList'));

            if (!self::isOwnFileList($fileList)) {
                $this->log->warning(
                    "PWA: the extension record '" . self::LEGACY_NAME . "' ($id) has files outside " .
                    "the folders of this extension. It was not changed. Check it in Administration > Extensions."
                );

                continue;
            }

            if ($record->get('isInstalled') && $newFileList !== null) {
                $orphanList = self::getOrphanFileList($fileList, $newFileList);

                if ($orphanList !== []) {
                    // Throws an error if a file cannot be deleted; the installer then reverts the install.
                    $this->fileManager->remove($orphanList, null, true);
                }
            }

            $this->removePackageFiles($id);

            // As EspoCRM does in an upgrade: mark the old version as uninstalled, then delete the record.
            $record->set('isInstalled', false);
            $this->entityManager->saveEntity($record);
            $this->entityManager->removeEntity($record);

            $this->log->info("PWA: removed the old extension record '" . self::LEGACY_NAME . "' ($id).");

            $count++;
        }

        return $count;
    }

    /**
     * @param string[] $fileList
     */
    public static function isOwnFileList(array $fileList): bool
    {
        foreach ($fileList as $file) {
            if (!self::isOwnFile($file)) {
                return false;
            }
        }

        return true;
    }

    public static function isOwnFile(string $file): bool
    {
        if (str_contains($file, '..') || str_contains($file, '\\')) {
            return false;
        }

        foreach (self::OWN_PATH_PREFIXES as $prefix) {
            if (str_starts_with($file, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The old files that the new package does not have.
     *
     * @param string[] $oldFileList
     * @param string[] $newFileList
     * @return string[]
     */
    public static function getOrphanFileList(array $oldFileList, array $newFileList): array
    {
        return array_values(array_diff($oldFileList, $newFileList));
    }

    /**
     * @return string[]
     */
    public static function normalizeFileList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }

    /**
     * @return ?string[]
     */
    private function getNewFileList(?string $newFilesDir): ?array
    {
        if ($newFilesDir === null || !is_dir($newFilesDir)) {
            $this->log->warning('PWA: the package files were not found; old files are not deleted.');

            return null;
        }

        /** @var string[] $list */
        $list = $this->fileManager->getFileList($newFilesDir, true, '', true, true);

        return array_map(fn ($file) => str_replace('\\', '/', $file), $list);
    }

    /**
     * The stored package and the uninstall scripts of the old version. Not critical:
     * a failure is logged and the install goes on.
     */
    private function removePackageFiles(string $id): void
    {
        if (!preg_match('/^[a-zA-Z0-9]+$/', $id)) {
            return;
        }

        $archive = self::PACKAGE_DIR . '/' . $id . 'z';
        $backupDir = self::BACKUP_DIR . '/' . $id;

        if (file_exists($archive) && !$this->fileManager->removeFile($archive)) {
            $this->log->warning("PWA: could not delete the old package file $archive.");
        }

        if (is_dir($backupDir) && !$this->fileManager->removeInDir($backupDir, true)) {
            $this->log->warning("PWA: could not delete the old package folder $backupDir.");
        }
    }
}
