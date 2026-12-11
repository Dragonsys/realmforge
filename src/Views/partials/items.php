<?php
/**
 * Defines $items(array $map, string $kind): "10 soldiers, 3 archers" for a key => count map, with the ruleset's names.
 * @var \RealmForge\Core\Lang $lang
 */
$items = static function (array $map, string $kind) use ($lang): string {
    $parts = [];
    foreach ($map as $k => $n) {
        if ((int)$n !== 0) {
            $parts[] = $lang->number((int)$n) . ' ' . $lang->name((string)$k, $kind);
        }
    }
    return $parts === [] ? 'none' : implode(', ', $parts);
};
