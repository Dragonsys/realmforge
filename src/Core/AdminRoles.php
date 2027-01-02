<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The admin panel's three roles and which page needs which (docs/CORE_SPEC.md#admin-panel). Each role includes the one
 * before it: a gamemaster can do everything a moderator can, an admin everything a gamemaster can. The server password
 * signs in as a full admin. The whole decision is the one table PAGES: the admin guard looks up the request's path in it,
 * the menu and the forms are drawn from the same lookup, and a page that is not in the table needs the admin role.
 */
final class AdminRoles
{
    public const MODERATOR = 'moderator';
    public const GAMEMASTER = 'gamemaster';
    public const ADMIN = 'admin';

    /** The roles, lowest first. */
    public const ALL = [self::MODERATOR, self::GAMEMASTER, self::ADMIN];

    private const LABELS = [self::MODERATOR => 'Moderator', self::GAMEMASTER => 'Gamemaster', self::ADMIN => 'Administrator'];

    /**
     * The lowest role each admin path needs; `{name}` stands for any one segment (as in the router). The first match wins.
     * A path not listed here needs the admin role: settings, modules, the ruleset, navigation, privacy, the game list,
     * backups, migrations, and every page a module or a later version adds.
     */
    public const PAGES = [
        // a moderator: the dashboard, the player list and what keeps the community in order
        '/admin' => self::MODERATOR,
        '/admin/players' => self::MODERATOR,
        '/admin/players/{id}' => self::MODERATOR,
        '/admin/players/{id}/ban' => self::MODERATOR,
        '/admin/players/{id}/unban' => self::MODERATOR,
        '/admin/announcements' => self::MODERATOR,
        '/admin/announcements/{id}/delete' => self::MODERATOR,
        // a gamemaster: also the game itself
        '/admin/rounds' => self::GAMEMASTER,
        '/admin/rounds/{id}/end' => self::GAMEMASTER,
        '/admin/map' => self::GAMEMASTER,
        '/admin/map/regenerate' => self::GAMEMASTER,
        '/admin/universe' => self::GAMEMASTER,
        '/admin/universe/create' => self::GAMEMASTER,
        '/admin/universe/regenerate' => self::GAMEMASTER,
        '/admin/turn' => self::GAMEMASTER,
        '/admin/turn/deadline' => self::GAMEMASTER,
        '/admin/tasks/{name}/run' => self::GAMEMASTER,
        '/admin/computer-players' => self::GAMEMASTER,
        '/admin/computer-players/add' => self::GAMEMASTER,
        '/admin/computer-players/{id}/remove' => self::GAMEMASTER,
        '/admin/computer-players/{id}/wake' => self::GAMEMASTER,
        '/admin/computer-players/{id}/calls' => self::GAMEMASTER,
        // (/admin/computer-players/settings, /llm and {id}/llm are not listed: the settings, the key and the budgets need an admin)
    ];

    /**
     * The lowest role each part of the player editor's one form needs (docs/CORE_SPEC.md#admin-panel). A part that is not
     * listed (the name, the ban, a lock and lifting it, signing out everywhere) needs a moderator. `admin_role` is no part of
     * this table: only the server password may set a role. The editor leaves out what the admin's role does not allow, and
     * PlayerAdmin::save() refuses the whole save when a post carries one anyway.
     */
    public const PLAYER_FIELDS = [
        'reset_password' => self::GAMEMASTER,
        'game' => self::GAMEMASTER,
    ];

    /** True when $role may use the part of the player editor's form (a key of PLAYER_FIELDS; any other part needs a moderator). */
    public static function allowsField(?string $role, string $field): bool
    {
        return self::includes($role, self::PLAYER_FIELDS[$field] ?? self::MODERATOR);
    }

    /** True for one of the three role names. */
    public static function valid(?string $role): bool
    {
        return $role !== null && in_array($role, self::ALL, true);
    }

    /** How high the role stands: 1, 2 or 3; 0 for none (or a name that is not a role). */
    public static function rank(?string $role): int
    {
        $at = $role === null ? false : array_search($role, self::ALL, true);
        return $at === false ? 0 : $at + 1;
    }

    /** True when $role is $needed or above it. */
    public static function includes(?string $role, string $needed): bool
    {
        return self::rank($role) >= self::rank($needed) && self::rank($role) > 0;
    }

    /** The name a person reads: "Moderator", "Gamemaster", "Administrator". */
    public static function label(?string $role): string
    {
        return $role === null ? 'None' : (self::LABELS[$role] ?? $role);
    }

    /** The lowest role the path needs. A path that is not in PAGES needs the admin role. */
    public static function required(string $path): string
    {
        $wanted = self::segments($path);
        foreach (self::PAGES as $pattern => $role) {
            $segments = self::segments($pattern);
            if (count($segments) !== count($wanted)) {
                continue;
            }
            foreach ($segments as $i => $segment) {
                $any = strlen($segment) > 2 && $segment[0] === '{' && str_ends_with($segment, '}') && $wanted[$i] !== '';
                if (!$any && $segment !== $wanted[$i]) {
                    continue 2;
                }
            }
            return $role;
        }
        return self::ADMIN;
    }

    /** True when $role may open the path. */
    public static function allows(?string $role, string $path): bool
    {
        return self::includes($role, self::required($path));
    }

    /**
     * The segments of a path, as the router reads them: the query is dropped and one trailing slash is ignored.
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        $path = trim((string)(parse_url($path, PHP_URL_PATH) ?? ''));
        if (str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }
        return $path === '' ? [] : explode('/', ltrim($path, '/'));
    }
}
