<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Lang;

/**
 * Puts a stored turn report into words for the pages (docs/ORDERS_PLAN.md#the-turn-report). A report holds place keys, unit types, side
 * names and outcomes, never English; every sentence here comes from a language key (`report.*`), so a ruleset can word its own,
 * and a place or a party the side could not see is "a place you could not see" or "something you could not see".
 */
final class ReportWords
{
    private OrderWords $orders;

    /** @param array<string,string> $places place key => name */
    public function __construct(private Lang $lang, private array $places)
    {
        $this->orders = new OrderWords($lang);
    }

    /**
     * The report as a page shows it.
     * @param array<string,mixed> $report as ReportBuilder::forSide() made it
     * @return array{turn:int, settled:string, counts:array<string,int>, units:list<array<string,mixed>>, side_orders:list<string>, seen:list<string>,
     *     board:list<array{place:string, units:list<string>}>, notes:list<string>, changes:list<string>, standing:string, next:string}
     */
    public function tell(array $report): array
    {
        $units = [];
        foreach ((array)($report['orders'] ?? []) as $entry) {
            $units[] = $this->unit((array)$entry);
        }
        $gave = [];
        foreach ((array)($report['side_orders'] ?? []) as $order) {
            $gave[] = $this->lang->t('report.side_ordered', ['detail' => $this->orders->side((array)$order, $this->places)]);
        }
        $seen = [];
        foreach ((array)($report['seen'] ?? []) as $event) {
            $seen[] = $this->event((array)$event);
        }
        $notes = [];
        foreach ((array)($report['notes'] ?? []) as $note) {
            $note = (array)$note;
            $notes[] = $this->lang->t('report.note.' . (string)($note['key'] ?? ''), (array)($note['params'] ?? []));
        }
        $changes = [];
        foreach ((array)($report['changes'] ?? []) as $change) {
            $changes[] = $this->change((array)$change);
        }
        $rank = $report['rank'] ?? null;
        $next = $report['next_deadline'] ?? null;
        return [
            'turn' => (int)($report['turn'] ?? 0),
            'settled' => $this->lang->t('report.settled', ['until' => (int)($report['resolved_at'] ?? 0)]),
            'counts' => array_map('intval', (array)($report['summary'] ?? [])),
            'units' => $units,
            'side_orders' => $gave,
            'seen' => $seen,
            'board' => $this->board((array)($report['board'] ?? [])),
            'notes' => $notes,
            'changes' => $changes,
            'standing' => is_int($rank)
                ? $this->lang->t('report.standing', ['score' => (int)($report['score'] ?? 0), 'rank' => $rank])
                : $this->lang->t('report.standing_out', ['score' => (int)($report['score'] ?? 0)]),
            'next' => is_int($next) ? $this->lang->t('report.next', ['until' => $next]) : $this->lang->t('report.no_next'),
        ];
    }

    // ------------------------------------------------------------------ the side's own units

    /**
     * One of the side's own units: its name and place, the order it was given, why it was changed (when it was), and how it came out.
     * @param array<string,mixed> $e
     * @return array{label:string, where:string, given:string, why:?string, result:string}
     */
    private function unit(array $e): array
    {
        $given = $e['given'] ?? null;
        $reason = $e['reason'] ?? null;
        return [
            'label' => isset($e['name']) && $e['name'] !== '' ? (string)$e['name'] : $this->lang->name((string)$e['type'], 'unit'),
            'where' => $this->place((string)$e['from']),
            'given' => is_array($given) ? $this->lang->t('report.unit.ordered', ['detail' => $this->orders->summary($given, $this->places)])
                : $this->lang->t('report.unit.no_order'),
            'why' => is_string($reason) ? $this->lang->t('report.reason.' . $reason) : null,
            'result' => $this->result($e),
        ];
    }

    /**
     * How a unit's turn came out.
     * @param array<string,mixed> $e
     */
    private function result(array $e): string
    {
        $from = $this->place((string)$e['from']);
        $to = (string)(((array)($e['applied'] ?? []))['to'] ?? '');
        $aimed = $to === '' ? '' : $this->place($to);
        switch ((string)$e['outcome']) {
            case UnitResult::MOVED:
                return $this->lang->t('report.unit.moved', ['first' => $from, 'second' => $this->place((string)$e['to'])]);
            case UnitResult::SUPPORTED:
                return $this->lang->t('report.unit.supported');
            case UnitResult::VOID:
                return $this->lang->t('report.unit.void');
            case UnitResult::CUT:
                return $this->lang->t('report.unit.cut', $this->cut($e));
            case UnitResult::RETREATED:
            case UnitResult::DESTROYED:
                return $this->dislodged($e);
            case UnitResult::BOUNCED:
                return $this->bounced($e, $aimed);
            default:
                return $this->lang->t('report.unit.held', ['first' => $from]);
        }
    }

    /**
     * @param array<string,mixed> $e
     * @return array<string,string>
     */
    private function cut(array $e): array
    {
        $cut = (array)($e['cut'] ?? []);
        return ['other' => $this->who($this->party($cut['by'] ?? null)), 'first' => $this->place(isset($cut['from']) ? (string)$cut['from'] : null)];
    }

    /** @param array<string,mixed> $e */
    private function bounced(array $e, string $aimed): string
    {
        $bounce = (array)($e['bounce'] ?? []);
        $by = $this->party($bounce['by'] ?? null);
        return match ((string)($bounce['against'] ?? 'none')) {
            'standoff' => $this->lang->t('report.unit.bounced_standoff', ['second' => $aimed]),
            'own' => $this->lang->t('report.unit.bounced_own', ['second' => $aimed, 'other' => mb_strtolower($this->lang->name((string)($by['type'] ?? ''), 'unit'))]),
            'unit', 'unseen' => $this->lang->t('report.unit.bounced_unit', ['second' => $aimed, 'other' => $this->who($by)]),
            default => $this->lang->t('report.unit.bounced_none', ['second' => $aimed]),
        };
    }

    /** @param array<string,mixed> $e */
    private function dislodged(array $e): string
    {
        $pushed = (array)($e['dislodged'] ?? []);
        $params = ['first' => $this->place((string)$e['from']), 'second' => $this->place(isset($pushed['from']) ? (string)$pushed['from'] : null),
            'other' => $this->who($this->party($pushed['by'] ?? null))];
        return $e['to'] === null
            ? $this->lang->t('report.unit.dislodged_destroyed', $params)
            : $this->lang->t('report.unit.dislodged_retreated', $params + ['place' => $this->place((string)$e['to'])]);
    }

    /**
     * A unit the settle hook added to the side or took from it, as a sentence.
     * @param array<string,mixed> $c
     */
    private function change(array $c): string
    {
        $who = $this->who(['side_id' => 0, 'side' => '', 'type' => (string)($c['type'] ?? ''), 'own' => true]);
        if (isset($c['name']) && $c['name'] !== '') {
            $who = $this->lang->t('report.board.named', ['name' => (string)$c['name'], 'who' => $who]);
        }
        return $this->lang->t(($c['kind'] ?? '') === 'remove' ? 'report.change.remove' : 'report.change.create',
            ['who' => $who, 'first' => $this->place(isset($c['place']) ? (string)$c['place'] : null)]);
    }

    // ------------------------------------------------------------------ the rest of the board

    /**
     * One event the side saw, as a sentence (and the order behind it, when the side may see it).
     * @param array<string,mixed> $e
     */
    private function event(array $e): string
    {
        $who = array_values((array)($e['who'] ?? []));
        $first = $this->who($this->party($who[0] ?? null));
        $params = ['who' => $first, 'Who' => self::capital($first), 'other' => $this->who($this->party($who[1] ?? null)),
            'first' => $this->place(isset($e['place_a']) ? (string)$e['place_a'] : null),
            'second' => $this->place(isset($e['place_b']) ? (string)$e['place_b'] : null)];
        $kind = (string)($e['kind'] ?? '');
        if ($kind === 'standoff') {
            $params['who'] = $this->lang->andList(array_map(fn(mixed $p): string => $this->who($this->party($p)), $who));
        }
        $key = $kind === 'bounce' && !isset($who[1]) ? 'bounce_open' : $kind;
        $text = $this->lang->t('report.event.' . $key, $params);
        $order = $e['order'] ?? null;
        return is_array($order) ? $text . ' ' . $this->lang->t('report.event.order', ['detail' => $this->orders->summary($order, $this->places)]) : $text;
    }

    /**
     * The units on the board, by place.
     * @param array<mixed> $board
     * @return list<array{place:string, units:list<string>}>
     */
    private function board(array $board): array
    {
        $by = [];
        foreach ($board as $row) {
            $row = (array)$row;
            $by[(string)$row['place']][] = (bool)($row['own'] ?? false) && isset($row['name']) && $row['name'] !== ''
                ? $this->lang->t('report.board.named', ['name' => (string)$row['name'], 'who' => $this->who($this->party($row))])
                : $this->who($this->party($row));
        }
        $out = [];
        foreach ($by as $place => $units) {
            $out[] = ['place' => $this->place((string)$place), 'units' => $units];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($a['place'], $b['place']));
        return $out;
    }

    // ------------------------------------------------------------------ names

    /** A place by its name, or "a place you could not see" for one the side did not see. */
    private function place(?string $key): string
    {
        if ($key === null || $key === '') {
            return $this->lang->t('report.place_unseen');
        }
        return $this->places[$key] ?? $key;
    }

    /**
     * A party of an event as stored: its side's id and name, its type and whether it is the side's own; null for one not seen.
     * @return ?array{side_id:int, side:string, type:string, own:bool}
     */
    private function party(mixed $p): ?array
    {
        if (!is_array($p) || !isset($p['type'])) {
            return null;
        }
        return ['side_id' => (int)($p['side_id'] ?? 0), 'side' => (string)($p['side'] ?? ''), 'type' => (string)$p['type'], 'own' => (bool)($p['own'] ?? false)];
    }

    /**
     * A party as a phrase: "your footman", "the tower of South Keep", or "something you could not see".
     * @param ?array{side_id:int, side:string, type:string, own:bool} $p
     */
    private function who(?array $p): string
    {
        if ($p === null) {
            return $this->lang->t('report.who_unseen');
        }
        $type = mb_strtolower($this->lang->name($p['type'], 'unit'));
        return $this->lang->t($p['own'] ? 'report.who_own' : 'report.who', ['name' => $type, 'owner' => $p['side']]);
    }

    private static function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
