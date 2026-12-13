<?php

namespace Espo\Modules\McPwa\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Entities\User;
use Espo\Modules\McPwa\Classes\Acl\EffectiveAdmin;
use Espo\Modules\McPwa\Classes\Push\EndpointGuard;
use Espo\Modules\McPwa\Classes\Push\SubscriptionRemover;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Saves/removes a Web Push subscription for the authenticated user.
 * POST /api/v1/McPwa/subscription
 */
class PostSubscription implements Action
{
    private const MAX_SUBSCRIPTIONS_PER_USER = 10;
    private const MAX_ENDPOINT_LENGTH = 2000;

    /** The browser sends its subscription on each page load; an unchanged record is written at most this often. */
    private const REFRESH_INTERVAL = 12 * 3600;

    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        private User $user,
        private SubscriptionRemover $remover,
    ) {}

    public function process(Request $request): Response
    {
        // CSRF protection for cookie-authenticated requests: a cross-origin
        // request cannot set this header without passing a CORS preflight.
        if ($request->getHeader('X-Requested-With') !== 'XMLHttpRequest') {
            throw new Forbidden('Missing required header.');
        }

        if (!$this->config->get('pwaEnabled') || !$this->config->get('pwaPushEnabled')) {
            throw new Forbidden('PWA push is disabled.');
        }

        if ($this->user->isPortal() || !$this->user->isRegular() && !$this->user->isAdmin()) {
            throw new Forbidden('Not allowed for this user type.');
        }

        // A scope-restricted OAuth client must not receive the text of all
        // notifications of the user through its own push subscription.
        if (EffectiveAdmin::hasRestrictedScopes($this->user)) {
            throw new Forbidden('Not allowed for a scope-restricted token.');
        }

        $body = $request->getParsedBody();

        $action = $body->action ?? 'subscribe';

        $endpoint = $body->subscription->endpoint ?? null;

        if (
            !is_string($endpoint) ||
            strlen($endpoint) > self::MAX_ENDPOINT_LENGTH ||
            !EndpointGuard::isWellFormed($endpoint)
        ) {
            throw new BadRequest('Invalid endpoint.');
        }

        // The host comes from the strict shape check, not from a second URL parser.
        $host = EndpointGuard::parseHost($endpoint);
        $extraHosts = $this->config->get('pwaPushExtraHosts');

        if (
            $action !== 'unsubscribe' &&
            ($host === null || !EndpointGuard::isHostAllowed($host, is_array($extraHosts) ? $extraHosts : []))
        ) {
            throw new BadRequest('Endpoint host is not a supported push service.');
        }

        if ($action === 'unsubscribe') {
            $this->unsubscribe($endpoint);
        } else {
            if (!($this->config->get('pwaSubscriptionsEnabled') ?? true)) {
                throw new Forbidden('Push subscriptions are disabled.');
            }

            $this->subscribe($body, $endpoint);
        }

        return ResponseComposer::json(['success' => true]);
    }

    private function subscribe(object $body, string $endpoint): void
    {
        $p256dh = $body->subscription->keys->p256dh ?? null;
        $auth = $body->subscription->keys->auth ?? null;

        if (
            !is_string($p256dh) || !is_string($auth) ||
            !preg_match('/^[A-Za-z0-9_\-=]{10,255}$/', $p256dh) ||
            !preg_match('/^[A-Za-z0-9_\-=]{10,100}$/', $auth)
        ) {
            throw new BadRequest('Invalid subscription keys.');
        }

        $platform = $this->sanitize($body->platform ?? null, 60);
        $userAgent = $this->sanitize($body->userAgent ?? null, 255);

        // UTC, the same as every other date-time written by this module.
        $now = gmdate(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        $userId = $this->user->getId();

        $endpointHash = hash('sha256', $endpoint);

        // The hash column has a unique index; the endpoint column (text) has none.
        $existing = $this->entityManager
            ->getRDBRepository('PwaSubscription')
            ->where(['endpointHash' => $endpointHash])
            ->findOne();

        // An endpoint identifies a single browser/device. A row that belongs to a
        // different user is never taken over: the previous user has to unsubscribe
        // (logout does this) before the device can be bound to another account.
        if ($existing && $existing->get('userId') !== $userId) {
            throw new Conflict('Endpoint is registered for another user.');
        }

        if ($existing && $this->isUnchanged($existing, $p256dh, $auth, $platform, $userAgent)) {
            return;
        }

        if ($existing) {
            $existing->setMultiple([
                'publicKey' => $p256dh,
                'authKey' => $auth,
                'endpointHash' => $endpointHash,
                'platform' => $platform,
                'userAgent' => $userAgent,
                'modifiedAt' => $now,
            ]);

            $this->entityManager->saveEntity($existing);

            return;
        }

        $count = $this->entityManager
            ->getRDBRepository('PwaSubscription')
            ->where(['userId' => $userId])
            ->count();

        if ($count >= self::MAX_SUBSCRIPTIONS_PER_USER) {
            throw new Forbidden('Subscription limit reached.');
        }

        // A row marked as deleted still holds the unique endpoint hash.
        $this->remover->purgeMarkedDeleted($endpointHash);

        $this->entityManager->createEntity('PwaSubscription', [
            'name' => trim(($this->user->getUserName() ?? '') . ' / ' . ($platform ?? 'unknown')),
            'userId' => $userId,
            'endpoint' => $endpoint,
            'endpointHash' => $endpointHash,
            'publicKey' => $p256dh,
            'authKey' => $auth,
            'platform' => $platform,
            'userAgent' => $userAgent,
            'createdAt' => $now,
            'modifiedAt' => $now,
        ]);
    }

    private function unsubscribe(string $endpoint): void
    {
        // Scope the deletion to the current user so one user cannot remove
        // another user's subscription by guessing/learning their endpoint.
        $subscription = $this->entityManager
            ->getRDBRepository('PwaSubscription')
            ->where([
                'endpointHash' => hash('sha256', $endpoint),
                'userId' => $this->user->getId(),
            ])
            ->findOne();

        if ($subscription) {
            $this->remover->remove($subscription->getId());
        }
    }

    private function isUnchanged(
        Entity $existing,
        string $p256dh,
        string $auth,
        ?string $platform,
        ?string $userAgent,
    ): bool {
        if (
            $existing->get('publicKey') !== $p256dh ||
            $existing->get('authKey') !== $auth ||
            $existing->get('platform') !== $platform ||
            $existing->get('userAgent') !== $userAgent
        ) {
            return false;
        }

        $modifiedAt = $existing->get('modifiedAt');
        $modifiedTs = is_string($modifiedAt) ? strtotime($modifiedAt . ' UTC') : false;

        return $modifiedTs !== false && $modifiedTs > time() - self::REFRESH_INTERVAL;
    }

    private function sanitize(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        return mb_substr(strip_tags($value), 0, $maxLength);
    }
}
