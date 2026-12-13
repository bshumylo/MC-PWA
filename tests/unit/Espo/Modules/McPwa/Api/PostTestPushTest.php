<?php

namespace tests\unit\Espo\Modules\McPwa\Api;

use Espo\Core\Api\Request;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Entities\User;
use Espo\Modules\McPwa\Api\PostTestPush;
use Espo\Modules\McPwa\Classes\Push\Dispatcher;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A scope-restricted OAuth token must not send test pushes to the user's
 * devices or read the device list of the user's subscriptions.
 */
class PostTestPushTest extends TestCase
{
    private const REPOSITORY_REACHED = 'Repository reached.';

    /**
     * @return array<string, array{bool, array<int, string>}>
     */
    public static function restrictedTokenProvider(): array
    {
        // [isAdmin, token scopes]
        return [
            'regular user, scoped token' => [false, ['Account']],
            'admin, token without admin scope' => [true, ['Account']],
            'admin, token with admin scope' => [true, ['Admin', 'Account']],
            'regular user, empty scope list' => [false, []],
        ];
    }

    /**
     * @param array<int, string> $scopes
     */
    #[DataProvider('restrictedTokenProvider')]
    public function testScopeRestrictedTokenIsRefused(bool $isAdmin, array $scopes): void
    {
        $action = $this->createAction($this->createUser($isAdmin, $scopes));

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Not allowed for a scope-restricted token.');

        $action->process($this->createRequest());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function sessionLoginProvider(): array
    {
        return [
            'regular user' => [false],
            'admin' => [true],
        ];
    }

    #[DataProvider('sessionLoginProvider')]
    public function testSessionLoginPassesTheScopeGuard(bool $isAdmin): void
    {
        $action = $this->createAction($this->createUser($isAdmin, null));

        // The stubbed repository lookup is the first step after the guards,
        // so reaching it shows that the scope guard let the request through.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(self::REPOSITORY_REACHED);

        $action->process($this->createRequest());
    }

    /**
     * @param ?array<int, string> $scopes
     */
    private function createUser(bool $isAdmin, ?array $scopes): User
    {
        $user = $this->createStub(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('isRegular')->willReturn(!$isAdmin);
        $user->method('isAdmin')->willReturn($isAdmin);
        $user->method('get')->willReturnCallback(fn (string $name) => $name === 'scopes' ? $scopes : null);

        return $user;
    }

    private function createAction(User $user): PostTestPush
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $name) => in_array($name, ['pwaEnabled', 'pwaPushEnabled'], true) ? true : null
        );

        $entityManager = $this->createStub(EntityManager::class);
        $entityManager->method('getRDBRepository')
            ->willThrowException(new RuntimeException(self::REPOSITORY_REACHED));

        return new PostTestPush(
            $config,
            $entityManager,
            $user,
            $this->createStub(Dispatcher::class),
            $this->createStub(Language::class),
        );
    }

    private function createRequest(): Request
    {
        $request = $this->createStub(Request::class);
        $request->method('getHeader')->willReturnCallback(
            fn (string $name) => $name === 'X-Requested-With' ? 'XMLHttpRequest' : null
        );

        return $request;
    }
}
