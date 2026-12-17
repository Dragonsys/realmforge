<?php

declare(strict_types=1);

namespace RealmForge\Modules\Footera;

use RealmForge\Core\Module;

/**
 * A module on API 2 for the footer tests (tests/php/FooterLinksTest.php, FooterLinksPageTest.php): `footer.links` gets a link
 * whose label needs escaping, and one that depends on who looks (the context's `player`); `nav.links` gets one for the bar.
 */
final class Footera extends Module
{
    /**
     * @param list<array{0:string,1:string}> $links @param array<string,mixed> $context
     * @return list<array{0:string,1:string}>
     */
    public function footer(array $links, array $context): array
    {
        $links[] = ['/m/footera', 'Rules & <terms>'];
        $player = $context['player'] ?? null;
        $links[] = is_array($player) ? ['/m/footera/player', 'Player ' . $player['username']] : ['/m/footera/visitor', 'Visitor'];
        return $links;
    }

    /**
     * @param list<array{0:string,1:string}> $links
     * @return list<array{0:string,1:string}>
     */
    public function menu(array $links): array
    {
        $links[] = ['/m/footera/menu', 'Menu A'];
        return $links;
    }
}
