<?php

namespace tests\unit\Espo\Modules\McPwa\Classes\Acl;

use Espo\Entities\User;
use Espo\Modules\McPwa\Classes\Acl\EffectiveAdmin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EffectiveAdminTest extends TestCase
{
    /**
     * @return array<string, array{bool, mixed, bool, bool}>
     */
    public static function provider(): array
    {
        // [isAdmin, scopes attribute, expected check, expected restricted]
        return [
            'admin, session login' => [true, null, true, false],
            'admin, token with admin scope' => [true, ['Admin', 'Account'], true, true],
            'admin, token without admin scope' => [true, ['Account'], false, true],
            'admin, empty scope list' => [true, [], false, true],
            'regular user' => [false, null, false, false],
            'regular user, scoped token' => [false, ['Account'], false, true],
        ];
    }

    #[DataProvider('provider')]
    public function testCheck(bool $isAdmin, mixed $scopes, bool $expectedCheck, bool $expectedRestricted): void
    {
        $user = $this->createStub(User::class);
        $user->method('isAdmin')->willReturn($isAdmin);
        $user->method('get')->willReturnCallback(fn (string $name) => $name === 'scopes' ? $scopes : null);

        $this->assertSame($expectedCheck, EffectiveAdmin::check($user));
        $this->assertSame($expectedRestricted, EffectiveAdmin::hasRestrictedScopes($user));
    }
}
