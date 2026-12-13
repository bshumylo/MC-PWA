<?php

namespace tests\unit\Espo\Modules\McPwa\Classes\Acl;

use Espo\Core\Acl\ScopeData;
use Espo\Entities\User;
use Espo\Modules\McPwa\Classes\Acl\AdminOnlyChecker;
use Espo\ORM\Entity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AdminOnlyChecker guards the generic REST API of PwaSubscription and
 * PwaInstallation. Read and delete must follow the effective admin check
 * (OAuth token scopes honoured); create and edit are never allowed.
 */
class AdminOnlyCheckerTest extends TestCase
{
    /**
     * @return array<string, array{bool, mixed, bool}>
     */
    public static function userProvider(): array
    {
        // [isAdmin, scopes attribute, expected read/delete access]
        return [
            'admin, session login' => [true, null, true],
            'admin, token with admin scope' => [true, ['Admin'], true],
            'admin, token without admin scope' => [true, ['Account'], false],
            'admin, empty scope list' => [true, [], false],
            'regular user' => [false, null, false],
        ];
    }

    #[DataProvider('userProvider')]
    public function testAccess(bool $isAdmin, mixed $scopes, bool $expected): void
    {
        $user = $this->createStub(User::class);
        $user->method('isAdmin')->willReturn($isAdmin);
        $user->method('get')->willReturnCallback(fn (string $name) => $name === 'scopes' ? $scopes : null);

        $data = $this->createStub(ScopeData::class);
        $entity = $this->createStub(Entity::class);

        $checker = new AdminOnlyChecker();

        // Read and delete follow the effective admin check.
        $this->assertSame($expected, $checker->check($user, $data), 'check');
        $this->assertSame($expected, $checker->checkRead($user, $data), 'checkRead');
        $this->assertSame($expected, $checker->checkDelete($user, $data), 'checkDelete');
        $this->assertSame($expected, $checker->checkEntityRead($user, $entity, $data), 'checkEntityRead');
        $this->assertSame($expected, $checker->checkEntityDelete($user, $entity, $data), 'checkEntityDelete');

        // Create and edit are never allowed through the generic API.
        $this->assertFalse($checker->checkCreate($user, $data), 'checkCreate');
        $this->assertFalse($checker->checkEdit($user, $data), 'checkEdit');
        $this->assertFalse($checker->checkEntityCreate($user, $entity, $data), 'checkEntityCreate');
        $this->assertFalse($checker->checkEntityEdit($user, $entity, $data), 'checkEntityEdit');
    }
}
