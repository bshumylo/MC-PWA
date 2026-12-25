<?php

use Espo\Core\Container;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;

/**
 * PWA: generates VAPID keys (if absent) and sets default parameters.
 * Since 1.4.0 it also removes the old extension record "MC PWA" (see LegacyExtensionCleanup).
 */
class AfterInstall
{
    public function run(Container $container): void
    {
        $config = $container->getByClass(Config::class);

        $configWriter = $container
            ->getByClass(InjectableFactory::class)
            ->create(ConfigWriter::class);

        $defaults = [
            'pwaEnabled' => true,
            'pwaPushEnabled' => true,
            'pwaStatsEnabled' => false,
            'pwaSubscriptionMaxFailures' => 10,
            'pwaInstallationRetentionDays' => 365,
            'pwaSubscriptionsEnabled' => true,
            'pwaBottomBarEnabled' => false,
            'pwaBottomBarShowLabels' => true,
            'pwaBottomBarItems' => [],
            'pwaThemeColor' => '#337ab7',
            'pwaBackgroundColor' => '#ffffff',
            'pwaPushNotificationTypes' => [
                'Assign',
                'EmailReceived',
                'Message',
                'Note',
                'MentionInPost',
                'System',
            ],
        ];

        foreach ($defaults as $param => $value) {
            if ($config->get($param) === null) {
                $configWriter->set($param, $value);
            }
        }

        if (!$config->get('pwaVapidPublicKey') || !$config->get('pwaVapidPrivateKey')) {
            $keys = $this->generateVapidKeys();

            if ($keys !== null) {
                $configWriter->set('pwaVapidPublicKey', $keys['publicKey']);
                $configWriter->set('pwaVapidPrivateKey', $keys['privateKey']);
            }
        }

        $this->migrateBottomBarItems($config, $configWriter);

        $configWriter->save();

        $this->ensureScheduledJob($container);

        $this->backfillEndpointHashes($container);

        $this->removeLegacyExtensionRecords($container);
    }

    /**
     * The extension was named "MC PWA" up to 1.3.4. EspoCRM installs 1.4.0 ("PWA") as a new
     * extension and keeps the old record. The old record is removed here, so nobody can
     * uninstall it later: that would delete the files and the data of the new version.
     * If an old file cannot be deleted, the install stops and the installer restores the files that
     * 1.4.0 replaced. It does not restore database changes; installing 1.4.0 again finishes the job.
     */
    private function removeLegacyExtensionRecords(Container $container): void
    {
        $class = 'Espo\\Modules\\McPwa\\Classes\\Install\\LegacyExtensionCleanup';

        if (!class_exists($class)) {
            throw new \RuntimeException('PWA: the class LegacyExtensionCleanup is missing. The package is broken.');
        }

        // This script runs from the unpacked package: <package>/scripts/AfterInstall.php.
        $newFilesDir = dirname(__DIR__) . '/files';

        $container->getByClass(InjectableFactory::class)->create($class)->run($newFilesDir);
    }

    /**
     * Old subscriptions (before 1.1) have no endpoint hash, and the lookup now uses the hash.
     * The daily cleanup job does the same, so a failure here does not stop the install.
     */
    private function backfillEndpointHashes(Container $container): void
    {
        $class = 'Espo\\Modules\\McPwa\\Classes\\Push\\EndpointHashBackfill';

        try {
            if (!class_exists($class)) {
                return;
            }

            $container->getByClass(InjectableFactory::class)->create($class)->run();
        } catch (\Throwable $e) {
            $container->getByClass(\Espo\Core\Utils\Log::class)
                ->warning(
                    'PWA: endpoint hash backfill failed; the daily cleanup job tries again: ' . $e->getMessage(),
                    ['exception' => $e]
                );
        }
    }


    /**
     * Converts bottom bar items of the v1.0.x format ({url, label, iconClass,
     * iconColor} objects) to the tabList-like format (scope strings and
     * {type: 'url'} objects).
     */
    private function migrateBottomBarItems(Config $config, ConfigWriter $configWriter): void
    {
        $list = $config->get('pwaBottomBarItems');

        if (!is_array($list)) {
            return;
        }

        $changed = false;
        $result = [];

        foreach ($list as $item) {
            if (is_object($item)) {
                $item = get_object_vars($item);
            }

            if (!is_array($item) || isset($item['type']) || !isset($item['url'])) {
                $result[] = $item;

                continue;
            }

            $changed = true;

            $url = (string) $item['url'];

            if (preg_match('/^#([A-Za-z][A-Za-z0-9]*)$/', $url, $m)) {
                $result[] = $m[1];

                continue;
            }

            $result[] = [
                'id' => (string) random_int(1, 1000000),
                'type' => 'url',
                'text' => $item['label'] ?? $url,
                'url' => $url,
                'iconClass' => $item['iconClass'] ?? null,
                'color' => $item['iconColor'] ?? null,
                'aclScope' => null,
                'onlyAdmin' => false,
                'openInNewTab' => (bool) preg_match('~^https?://~i', $url),
            ];
        }

        if ($changed) {
            $configWriter->set('pwaBottomBarItems', $result);
        }
    }

    /**
     * Creates the scheduled jobs of the extension that are absent: the every-minute reminder push
     * and the daily cleanup. Renames the existing jobs that still have the old default name.
     */
    private function ensureScheduledJob(Container $container): void
    {
        $entityManager = $container->getByClass(\Espo\ORM\EntityManager::class);

        $jobs = [
            'McPwaSendReminderPush' => ['PWA: Reminder Push', '* * * * *', 'MC PWA: Reminder Push'],
            'McPwaCleanup' => ['PWA: Cleanup', '30 3 * * *', 'MC PWA: Cleanup'],
        ];

        foreach ($jobs as $job => [$name, $scheduling, $legacyName]) {
            $existing = $entityManager
                ->getRDBRepository('ScheduledJob')
                ->where(['job' => $job])
                ->findOne();

            if ($existing) {
                // Up to 1.3.4 the jobs were named "MC PWA: ...". A name that an admin changed stays.
                if ($existing->get('name') === $legacyName) {
                    $existing->set('name', $name);
                    $entityManager->saveEntity($existing);
                }

                continue;
            }

            $entityManager->createEntity('ScheduledJob', [
                'name' => $name,
                'job' => $job,
                'status' => 'Active',
                'scheduling' => $scheduling,
            ]);
        }
    }

    /**
     * @return array{publicKey: string, privateKey: string}|null
     */
    private function generateVapidKeys(): ?array
    {
        if (!function_exists('openssl_pkey_new')) {
            return null;
        }

        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        if ($key === false) {
            return null;
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || !isset($details['ec']['x'], $details['ec']['y'])) {
            return null;
        }

        $publicRaw = "\x04" .
            str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT) .
            str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        $privatePem = '';

        if (!openssl_pkey_export($key, $privatePem)) {
            return null;
        }

        return [
            'publicKey' => rtrim(strtr(base64_encode($publicRaw), '+/', '-_'), '='),
            'privateKey' => $privatePem,
        ];
    }
}
