<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Lang;

/** An order in words, for the order page and the reports: "Move to Hillfort." */
final class OrderWords
{
    public function __construct(private Lang $lang) {}

    /**
     * An order in words, with the places named as the map names them.
     * @param array<string,mixed> $o an order: `type`, and `to`, `at` or `from` and `to` as the type reads them, and `retreat`
     * @param array<string,string> $places place key => name
     */
    public function summary(array $o, array $places): string
    {
        $name = static fn(?string $key): string => $key === null ? '' : ($places[$key] ?? $key);
        $text = match (true) {
            $o['type'] === 'hold' => $this->lang->t('orders.is_hold'),
            $o['type'] === 'move' => $this->lang->t('orders.is_move', ['to' => $name($o['to'] ?? null)]),
            $o['type'] === 'support' && isset($o['at']) => $this->lang->t('orders.is_support_hold', ['at' => $name($o['at'])]),
            $o['type'] === 'support' => $this->lang->t('orders.is_support_move', ['from' => $name($o['from'] ?? null), 'to' => $name($o['to'] ?? null)]),
            default => $this->lang->name((string)$o['type'], 'order'),
        };
        if (($o['retreat'] ?? []) !== []) {
            $text .= ' ' . $this->lang->t('orders.is_retreat', ['places' => implode(', ', array_map($name, $o['retreat']))]);
        }
        return $text;
    }
}
