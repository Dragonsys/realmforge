<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AdminRoles;

/**
 * The admin roles and the one table that says which admin page needs which (docs/CORE_SPEC.md#admin-panel): each role
 * includes the one before, a path that is not in the table needs the admin role, and a path is read as the router reads it.
 */
final class AdminRolesTest extends TestCase
{
    public function testTheRolesIncludeTheOnesBeforeThem(): void
    {
        $this->assertSame(['moderator', 'gamemaster', 'admin'], AdminRoles::ALL);
        foreach (['moderator' => 1, 'gamemaster' => 2, 'admin' => 3] as $role => $rank) {
            $this->assertSame($rank, AdminRoles::rank($role));
        }
        $this->assertSame(0, AdminRoles::rank(null));
        $this->assertSame(0, AdminRoles::rank('superuser'));
        $this->assertTrue(AdminRoles::valid('gamemaster'));
        $this->assertFalse(AdminRoles::valid('owner'));
        $this->assertFalse(AdminRoles::valid(null));
        foreach (AdminRoles::ALL as $i => $role) {
            foreach (AdminRoles::ALL as $j => $needed) {
                $this->assertSame($i >= $j, AdminRoles::includes($role, $needed), "$role includes $needed");
            }
            $this->assertFalse(AdminRoles::includes(null, $role), "no role includes nothing of $role");
        }
        $this->assertFalse(AdminRoles::includes('owner', 'moderator'), 'a name that is no role includes nothing');
        $this->assertSame('Moderator', AdminRoles::label('moderator'));
        $this->assertSame('Administrator', AdminRoles::label('admin'));
        $this->assertSame('None', AdminRoles::label(null));
    }

    public function testEveryPageInTheTableNamesARealRole(): void
    {
        foreach (AdminRoles::PAGES as $path => $role) {
            $this->assertTrue(AdminRoles::valid($role), "$path needs $role");
            $this->assertTrue(str_starts_with($path, '/admin'), "$path is an admin page");
        }
    }

    public function testEachPageNeedsItsRole(): void
    {
        $moderator = ['/admin', '/admin/players', '/admin/players/7', '/admin/players/7/ban',
            '/admin/players/7/unban', '/admin/announcements', '/admin/announcements/3/delete'];
        $gamemaster = ['/admin/rounds',
            '/admin/rounds/4/end', '/admin/map', '/admin/map/regenerate', '/admin/tasks/backup/run', '/admin/computer-players',
            '/admin/computer-players/add', '/admin/computer-players/9/remove', '/admin/computer-players/9/wake', '/admin/computer-players/9/calls'];
        $admin = ['/admin/settings', '/admin/modules', '/admin/modules/chronicle', '/admin/modules/chronicle/install', '/admin/ruleset',
            '/admin/navigation', '/admin/privacy', '/admin/privacy/en', '/admin/game-list', '/admin/game-list/register', '/admin/backups',
            '/admin/backups/x.sql.gz', '/admin/migrate', '/admin/something-new', '/admin/players/7/other',
            '/admin/players/7/rename', '/admin/players/7/role', '/admin/computer-players/settings', '/admin/computer-players/llm',
            '/admin/computer-players/9/llm'];   // the last two are routes the one-form editor no longer has
        foreach ([AdminRoles::MODERATOR => $moderator, AdminRoles::GAMEMASTER => $gamemaster, AdminRoles::ADMIN => $admin] as $needed => $paths) {
            foreach ($paths as $path) {
                $this->assertSame($needed, AdminRoles::required($path), "$path needs $needed");
                foreach (AdminRoles::ALL as $role) {
                    $this->assertSame(AdminRoles::rank($role) >= AdminRoles::rank($needed), AdminRoles::allows($role, $path), "$role at $path");
                }
                $this->assertFalse(AdminRoles::allows(null, $path), "no role at $path");
            }
        }
    }

    public function testThePartsOfThePlayerEditorNeedTheirRole(): void
    {
        $this->assertSame(['reset_password' => 'gamemaster', 'game' => 'gamemaster'], AdminRoles::PLAYER_FIELDS);
        foreach (['username', 'banned', 'locked_until', 'unlock', 'sign_out'] as $field) {
            $this->assertTrue(AdminRoles::allowsField('moderator', $field), "a moderator may use $field");
            $this->assertFalse(AdminRoles::allowsField(null, $field), "nobody may use $field");
        }
        foreach (['reset_password', 'game'] as $field) {
            $this->assertFalse(AdminRoles::allowsField('moderator', $field), "a moderator may not use $field");
            $this->assertTrue(AdminRoles::allowsField('gamemaster', $field), "a gamemaster may use $field");
            $this->assertTrue(AdminRoles::allowsField('admin', $field), "an admin may use $field");
            $this->assertFalse(AdminRoles::allowsField(null, $field), "nobody may use $field");
        }
    }

    public function testAPathIsReadAsTheRouterReadsIt(): void
    {
        $this->assertSame('moderator', AdminRoles::required('/admin/players/'), 'one trailing slash is ignored');
        $this->assertSame('moderator', AdminRoles::required('/admin/players?q=ann&page=2'), 'the query is not part of the path');
        $this->assertSame('gamemaster', AdminRoles::required('/admin/rounds/12/end?x=/admin'));
        $this->assertSame('admin', AdminRoles::required('/admin/players//ban'), 'an empty segment is not a placeholder value');
        $this->assertSame('admin', AdminRoles::required('/Admin/Settings'), 'case counts');
        $this->assertSame('admin', AdminRoles::required(''), 'nothing at all needs the top role');
        $this->assertSame('admin', AdminRoles::required('/admin/players/7/ban/more'), 'a longer path is another page');
        $this->assertSame('admin', AdminRoles::required('/admin/tasks/backup'), 'a shorter path is another page');
        $this->assertSame('moderator', AdminRoles::required('/admin/players/%37/ban'), 'a placeholder takes any one segment');
    }
}
