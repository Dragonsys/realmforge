<?php

declare(strict_types=1);

namespace RealmForge\Modules\Footerb;

use RealmForge\Core\Module;

/** A module on API 2 for the footer tests: `footer.links` gets one link. */
final class Footerb extends Module
{
    /**
     * @param list<array{0:string,1:string}> $links
     * @return list<array{0:string,1:string}>
     */
    public function footer(array $links): array
    {
        $links[] = ['/m/footerb', 'Second'];
        return $links;
    }
}
