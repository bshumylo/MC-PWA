<?php

namespace tests\unit\Espo\Modules\McPwa\Api;

use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\Modules\McPwa\Api\PostSubscription;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A scope-restricted OAuth token must not register a push subscription:
 * the subscription would receive the text of all notifications of the user.
 */
class PostSubscriptionTest extends TestCase
{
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

        // The empty body fails the next check (endpoint validation),
        // which shows that the scope guard let the request through.
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Invalid endpoint.');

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

    private function createAction(User $user): PostSubscription
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $name) => in_array($name, ['pwaEnabled', 'pwaPushEnabled'], true) ? true : null
        );

        return new PostSubscription($config, $this->createStub(EntityManager::class), $user);
    }

    private function createRequest(): Request
    {
        $request = $this->createStub(Request::class);
        $request->method('getHeader')->willReturnCallback(
            fn (string $name) => $name === 'X-Requested-With' ? 'XMLHttpRequest' : null
        );
        $request->method('getParsedBody')->willReturn(new stdClass());

        return $request;
    }
}
