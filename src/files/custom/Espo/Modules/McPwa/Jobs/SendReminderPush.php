<?php

namespace Espo\Modules\McPwa\Jobs;

use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobDataLess;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Language;
use Espo\Core\AclManager;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Modules\McPwa\Classes\Push\Dispatcher;
use Espo\Modules\McPwa\Classes\Push\UserPreferences;
use Espo\Modules\McPwa\Classes\Text;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Scheduled job (every minute). Sends Web Push messages for popup reminders
 * that have become due since the previous run.
 *
 * Popup reminders in the CRM do not create Notification records (they are
 * delivered to open clients only), so the Notification hook never fires for
 * them. This job covers that gap: it picks up Reminder records of type Popup
 * whose remindAt falls into the (lastCheck, now] window and pushes them to
 * all subscriptions of the target user.
 *
 * Deduplication is time-window based: the upper bound of the processed
 * window is persisted in the internal config parameter
 * `pwaReminderPushCheckedAt` (only when at least one reminder was found,
 * to avoid rewriting the config file every minute).
 *
 * One run handles at most MAX_REMINDERS_PER_RUN reminders; the rest are
 * picked up by the next run (the checkpoint stops at the last handled one).
 */
class SendReminderPush implements JobDataLess
{
    /** Max look-behind if the checkpoint is stale or absent. */
    private const MAX_WINDOW_SECONDS = 600;

    private const BODY_MAX_LENGTH = 160;

    private const MAX_REMINDERS_PER_RUN = 500;

    /** @var array<string, ?User> Users loaded in this run. */
    private array $users = [];

    /** @var array<string, string> Time zones of users, loaded in this run. */
    private array $timeZones = [];

    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        private Dispatcher $dispatcher,
        private UserPreferences $userPreferences,
        private Language $language,
        private Log $log,
        private InjectableFactory $injectableFactory,
        private AclManager $aclManager,
    ) {}

    public function run(): void
    {
        if (!$this->config->get('pwaEnabled') || !$this->config->get('pwaPushEnabled')) {
            return;
        }

        $nowTs = time();
        $to = gmdate('Y-m-d H:i:s', $nowTs);

        $checkpoint = $this->config->get('pwaReminderPushCheckedAt');

        $fromTs = is_string($checkpoint) ? strtotime($checkpoint . ' UTC') : false;

        if ($fromTs === false || $fromTs < $nowTs - self::MAX_WINDOW_SECONDS) {
            $fromTs = $nowTs - self::MAX_WINDOW_SECONDS;
        }

        $from = gmdate('Y-m-d H:i:s', $fromTs);

        $this->users = [];
        $this->timeZones = [];

        $reminders = iterator_to_array(
            $this->entityManager
                ->getRDBRepository('Reminder')
                ->where([
                    'type' => 'Popup',
                    'remindAt>' => $from,
                    'remindAt<=' => $to,
                ])
                ->order('remindAt')
                ->limit(0, self::MAX_REMINDERS_PER_RUN)
                ->find(),
            false
        );

        if (count($reminders) === self::MAX_REMINDERS_PER_RUN) {
            [$reminders, $to] = $this->cutAtLastTime($reminders, $to);
        }

        $found = $reminders !== [];

        $subscriptionsByUser = [];

        foreach ($reminders as $reminder) {
            $userId = $reminder->get('userId');

            if (!$userId) {
                continue;
            }

            $user = $this->getUser($userId);

            if (!$user instanceof User || !$user->isActive() || $user->isPortal()) {
                continue;
            }

            if (!$this->userPreferences->isAllowed($user, 'Reminder')) {
                continue;
            }

            if (!array_key_exists($userId, $subscriptionsByUser)) {
                $subscriptionsByUser[$userId] = iterator_to_array(
                    $this->entityManager
                        ->getRDBRepository('PwaSubscription')
                        ->where(['userId' => $userId])
                        ->find()
                );
            }

            $subscriptions = $subscriptionsByUser[$userId];

            if ($subscriptions === []) {
                continue;
            }

            try {
                $payload = json_encode(
                    $this->buildPayload($reminder, $user),
                    JSON_UNESCAPED_UNICODE
                );
            } catch (\Throwable $e) {
                $this->log->warning('McPwa: reminder payload failed: ' . $e->getMessage());

                continue;
            }

            if ($payload === false) {
                continue;
            }

            foreach ($subscriptions as $subscription) {
                $this->dispatcher->deliver($subscription, $payload);
            }
        }

        if ($found) {
            $configWriter = $this->injectableFactory->create(ConfigWriter::class);

            $configWriter->set('pwaReminderPushCheckedAt', $to);
            $configWriter->save();
        }
    }

    /**
     * A full batch can end in the middle of one second. The reminders of that last second
     * are left to the next run, and the checkpoint stops before them, so none is lost or sent twice.
     * If the whole batch is one second, all reminders of that second are read now.
     *
     * @param list<Entity> $reminders Sorted by remindAt.
     * @return array{list<Entity>, string} The reminders to handle now and the new checkpoint.
     */
    private function cutAtLastTime(array $reminders, string $to): array
    {
        $lastTime = (string) $reminders[count($reminders) - 1]->get('remindAt');

        $before = array_values(array_filter(
            $reminders,
            fn (Entity $reminder) => (string) $reminder->get('remindAt') !== $lastTime
        ));

        if ($before === []) {
            $all = iterator_to_array(
                $this->entityManager
                    ->getRDBRepository('Reminder')
                    ->where([
                        'type' => 'Popup',
                        'remindAt' => $lastTime,
                    ])
                    ->find(),
                false
            );

            return [$all, $lastTime];
        }

        return [$before, (string) $before[count($before) - 1]->get('remindAt')];
    }

    private function getUser(string $userId): ?User
    {
        if (!array_key_exists($userId, $this->users)) {
            $user = $this->entityManager->getEntityById('User', $userId);

            $this->users[$userId] = $user instanceof User ? $user : null;
        }

        return $this->users[$userId];
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string}
     */
    private function buildPayload(Entity $reminder, User $user): array
    {
        $entityType = (string) $reminder->get('entityType');
        $entityId = (string) $reminder->get('entityId');

        $title = Text::translate($this->language, 'reminder', 'mcPwaPush');

        $body = '';
        $url = '';

        if ($entityType !== '' && $entityId !== '') {
            $entity = $this->entityManager->getEntityById($entityType, $entityId);

            // The job runs as system: do not leak records the user cannot read.
            if ($entity && !$this->aclManager->checkEntityRead($user, $entity)) {
                $entity = null;
            } elseif ($entity) {
                $url = '#' . $entityType . '/view/' . $entityId;
            }

            if ($entity) {
                $name = $entity->hasAttribute('name')
                    ? trim((string) $entity->get('name'))
                    : '';

                $scopeLabel = Text::translate($this->language, $entityType, 'scopeNames');

                $title = Text::translate($this->language, 'reminder', 'mcPwaPush') .
                    ': ' . $scopeLabel;

                $body = $name;

                $startAt = $entity->hasAttribute('dateStart')
                    ? $entity->get('dateStart')
                    : null;

                if (is_string($startAt) && $startAt !== '') {
                    $formatted = $this->formatDateForUser($startAt, $user->getId());

                    if ($formatted !== '') {
                        $body = trim($body . ' — ' . $formatted, ' —');
                    }
                }
            }
        }

        if (trim($body) === '') {
            $body = Text::translate($this->language, 'reminder', 'mcPwaPush');
        }

        return [
            'title' => $title,
            'body' => mb_substr($body, 0, self::BODY_MAX_LENGTH),
            'url' => $url,
            'tag' => 'espo-reminder-' . $reminder->getId(),
        ];
    }

    /**
     * Formats a UTC datetime string in the user's (or system) time zone.
     */
    private function formatDateForUser(string $utcDateTime, string $userId): string
    {
        try {
            $timeZone = $this->getTimeZone($userId);

            $dt = new \DateTimeImmutable($utcDateTime, new \DateTimeZone('UTC'));

            return $dt
                ->setTimezone(new \DateTimeZone($timeZone))
                ->format('d.m H:i');
        } catch (\Throwable) {
            return '';
        }
    }

    private function getTimeZone(string $userId): string
    {
        if (!array_key_exists($userId, $this->timeZones)) {
            $preferences = $this->entityManager->getEntityById('Preferences', $userId);

            $this->timeZones[$userId] = (string) (
                ($preferences ? $preferences->get('timeZone') : null) ?:
                $this->config->get('timeZone') ?:
                'UTC'
            );
        }

        return $this->timeZones[$userId];
    }
}
