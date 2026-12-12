<?php

declare(strict_types=1);

namespace RealmForge\Modules\Chronicle;

use RealmForge\Core\Module;
use RealmForge\Core\ModuleRoutes;
use RealmForge\Core\Web;

/**
 * The war chronicle: every resolved attack is written down, and /m/chronicle lists the round's latest battles. It is
 * the example module in docs/MODULES.md.
 */
final class Chronicle extends Module
{
    /** Listener for empire.attack_resolved: runs in the attack's transaction. @param array<string,mixed> $event */
    public function recordBattle(array $event): void
    {
        $db = $this->module->db;
        $names = [];
        foreach ($db->fetchAll('SELECT empire_id, round_id, name FROM empires WHERE empire_id IN (:a, :d)',
            ['a' => $event['attacker_id'], 'd' => $event['defender_id']]) as $row) {
            $names[(int)$row['empire_id']] = $row;
        }
        $attacker = $names[(int)$event['attacker_id']] ?? null;
        $defender = $names[(int)$event['defender_id']] ?? null;
        if ($attacker === null || $defender === null) {
            return;
        }
        $db->execute(
            'INSERT INTO ' . $this->module->table('battles') . ' (round_id, attacker_id, attacker, defender_id, defender,
                kind, won, fought_at) VALUES (:r, :ai, :a, :di, :d, :k, :w, :t)',
            ['r' => $attacker['round_id'], 'ai' => $event['attacker_id'], 'a' => $attacker['name'],
                'di' => $event['defender_id'], 'd' => $defender['name'], 'k' => (string)$event['type'],
                'w' => $event['won'] ? 1 : 0, 't' => $this->module->clock->now()]
        );
    }

    /**
     * Filter for nav.links: add the page to the menu, when the setting says so.
     * @param list<array{0:string,1:string}> $links @param array<string,mixed> $context
     * @return list<array{0:string,1:string}>
     */
    public function menuLink(array $links, array $context): array
    {
        if ($this->module->setting('in_menu') === true) {
            $links[] = [$this->module->path(), (string)$this->module->setting('title')];
        }
        return $links;
    }

    public function routes(ModuleRoutes $routes, Web $web): void
    {
        $routes->get('', fn(): string => $this->page($web));
    }

    /** /m/chronicle: the round's latest battles, or only the player's when their preference says so. */
    private function page(Web $web): string
    {
        $round = $this->module->game->rounds()->current();
        $userId = $web->players->id();
        $mineOnly = $userId !== null && $this->module->preferences($userId)['mine_only'] === true;
        $battles = [];
        if ($round !== null) {
            $limit = (int)$this->module->setting('shown');
            $table = $this->module->table('battles');
            $battles = $mineOnly
                ? $this->module->db->fetchAll(
                    "SELECT b.* FROM $table b JOIN empires e ON e.round_id = b.round_id AND e.user_id = :u
                     WHERE b.round_id = :r AND e.empire_id IN (b.attacker_id, b.defender_id)
                     ORDER BY b.battle_id DESC LIMIT $limit", ['r' => $round['round_id'], 'u' => $userId])
                : $this->module->db->fetchAll(
                    "SELECT * FROM $table WHERE round_id = :r ORDER BY battle_id DESC LIMIT $limit", ['r' => $round['round_id']]);
        }
        return $web->view->render('chronicle', [
            'title' => (string)$this->module->setting('title'),
            'round' => $round,
            'battles' => $battles,
            'mineOnly' => $mineOnly,
        ]);
    }
}
