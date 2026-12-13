<?php

namespace Espo\Modules\McPwa\Classes\Acl;

use Espo\Entities\User;

/**
 * Admin check for the current user that honours OAuth token scopes.
 *
 * Since EspoCRM 10.1, an OAuth client can act as an administrator with a
 * restricted set of scopes (the `scopes` attribute of the current user).
 * `User::isAdmin()` ignores those scopes, so the core advises not to use it
 * for access checks. This mirrors core `User::isEffectiveAdmin()` (10.1+)
 * and stays compatible with 10.0, where the attribute is never set.
 */
final class EffectiveAdmin
{
    /** Core `Espo\Core\Acl\Scope::ADMIN` (10.1+). */
    private const ADMIN_SCOPE = 'Admin';

    public static function check(User $user): bool
    {
        if (!$user->isAdmin()) {
            return false;
        }

        $scopes = self::getScopes($user);

        return $scopes === null || in_array(self::ADMIN_SCOPE, $scopes, true);
    }

    /**
     * True when the request is authorized with a scope-restricted OAuth token.
     */
    public static function hasRestrictedScopes(User $user): bool
    {
        return self::getScopes($user) !== null;
    }

    /**
     * @return ?string[]
     */
    private static function getScopes(User $user): ?array
    {
        $scopes = $user->get('scopes');

        return is_array($scopes) ? $scopes : null;
    }
}
