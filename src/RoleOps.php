<?php

declare(strict_types=1);

namespace LynxChan;

/**
 * Staff role hierarchy and permission checks.
 * Mirrors LynxChan's role model:
 *   0 = Root
 *   1 = Admin
 *   2 = Global Volunteer
 *   3 = Global Janitor
 *   4 = Regular User
 * Plus per-board owner and board volunteers.
 */
final class RoleOps
{
    public const ROLE_ROOT = 0;
    public const ROLE_ADMIN = 1;
    public const ROLE_GLOBAL_VOLUNTEER = 2;
    public const ROLE_GLOBAL_JANITOR = 3;
    public const ROLE_USER = 4;

    public static function getRoleLabel(int $role): string
    {
        return match ($role) {
            self::ROLE_ROOT => 'Root',
            self::ROLE_ADMIN => 'Admin',
            self::ROLE_GLOBAL_VOLUNTEER => 'Global volunteer',
            self::ROLE_GLOBAL_JANITOR => 'Global janitor',
            default => 'Regular user',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function getAssignableRoles(int $actorRole): array
    {
        $roles = [
            self::ROLE_ADMIN => 'Admin',
            self::ROLE_GLOBAL_VOLUNTEER => 'Global volunteer',
            self::ROLE_GLOBAL_JANITOR => 'Global janitor',
            self::ROLE_USER => 'Regular user',
        ];
        if ($actorRole === self::ROLE_ROOT) {
            return $roles;
        }
        unset($roles[self::ROLE_ADMIN]);
        return $roles;
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function globalRole(?array $user): int
    {
        if ($user === null) {
            return self::ROLE_USER;
        }
        return (int) ($user['global_role'] ?? self::ROLE_USER);
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function isRoot(?array $user): bool
    {
        return $user !== null && self::globalRole($user) === self::ROLE_ROOT;
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function isAdmin(?array $user): bool
    {
        return $user !== null && self::globalRole($user) <= self::ROLE_ADMIN;
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function isGlobalVolunteer(?array $user): bool
    {
        return $user !== null && self::globalRole($user) <= self::ROLE_GLOBAL_VOLUNTEER;
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function isGlobalStaff(?array $user): bool
    {
        return $user !== null && self::globalRole($user) <= self::ROLE_GLOBAL_JANITOR;
    }

    /**
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public static function isBoardOwner(array $board, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        return (string) ($board['owner'] ?? '') === (string) ($user['login'] ?? '');
    }

    /**
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public static function isBoardVolunteer(array $board, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        return in_array((string) ($user['login'] ?? ''), $board['volunteers'] ?? [], true);
    }

    /**
     * True if user can moderate a specific board (global staff <= Janitor, board owner, or board volunteer).
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public static function canModerateBoard(array $board, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::isGlobalStaff($user)) {
            return true;
        }
        return self::isBoardOwner($board, $user) || self::isBoardVolunteer($board, $user);
    }

    /**
     * True if user can change board-level settings, filters, rules, banners, flags, CSS, or volunteers.
     *
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public static function canOwnOrAdminBoard(array $board, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::isAdmin($user)) {
            return true;
        }
        return self::isBoardOwner($board, $user);
    }

    /**
     * True if user can issue global bans, range bans, hash bans, or close global reports.
     *
     * @param array<string, mixed>|null $user
     */
    public static function canManageGlobalModeration(?array $user): bool
    {
        return self::isGlobalVolunteer($user);
    }

    /**
     * True if user can see unhashed IP addresses (default Admin+, configurable via clearIpMinRole).
     *
     * @param array<string, mixed>|null $user
     */
    public static function canSeeClearIp(?array $user, int $clearIpMinRole = self::ROLE_ADMIN): bool
    {
        return $user !== null && self::globalRole($user) <= $clearIpMinRole;
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function requireLoggedIn(?array $user): void
    {
        if ($user === null) {
            throw new \RuntimeException('denied');
        }
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public static function requireGlobalRole(?array $user, int $maxRole): void
    {
        if ($user === null || self::globalRole($user) > $maxRole) {
            throw new \RuntimeException('denied');
        }
    }

    /**
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public static function requireBoardMod(array $board, ?array $user): void
    {
        if (!self::canModerateBoard($board, $user)) {
            throw new \RuntimeException('denied');
        }
    }

    /**
     * @param array<string, mixed> $board
     * @param array<string, mixed>|null $user
     */
    public static function requireBoardOwnerOrAdmin(array $board, ?array $user): void
    {
        if (!self::canOwnOrAdminBoard($board, $user)) {
            throw new \RuntimeException('denied');
        }
    }
}
