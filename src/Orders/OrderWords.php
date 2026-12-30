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
            default => $this->extra($o, $name),
        };
        $text = self::sentence($text);
        if (($o['retreat'] ?? []) !== []) {
            $text .= ' ' . $this->lang->t('orders.is_retreat', ['places' => implode(', ', array_map($name, $o['retreat']))]);
        }
        return self::sentence($text);
    }

    /** The text as a sentence: it ends in a full stop, unless it already ends in one (or in a mark that stands in for it). */
    private static function sentence(string $text): string
    {
        $text = rtrim($text);
        return $text === '' || preg_match('/[.!?]$/u', $text) === 1 ? $text : $text . '.';
    }

    /**
     * A unit's order of the ruleset's own type in words: the type's name as the ruleset words it (lang `order.<type>`, else the key made
     * readable, as for the orders a side gives as a whole), and the place it names, if any.
     * @param array<string,mixed> $o
     * @param callable(?string):string $name a place key as the map names it
     */
    private function extra(array $o, callable $name): string
    {
        $order = $this->lang->name((string)$o['type'], 'order');
        $place = $o['to'] ?? $o['at'] ?? null;
        return $place === null ? $order : $this->lang->t('orders.is_side_at', ['order' => $order, 'place' => $name((string)$place)]);
    }

    /**
     * An order a side gave as a whole in words: the order's name, and the place when it names one.
     * @param array<string,mixed> $o an order of a side: `type`, and `place` when it has one
     * @param array<string,string> $places place key => name
     */
    public function side(array $o, array $places): string
    {
        $order = $this->lang->name((string)$o['type'], 'order');
        $place = $o['place'] ?? null;
        return $place === null ? $this->lang->t('orders.is_side', ['order' => $order])
            : $this->lang->t('orders.is_side_at', ['order' => $order, 'place' => $places[$place] ?? (string)$place]);
    }
}
