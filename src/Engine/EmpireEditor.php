<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerEditor;
use RealmForge\Core\RoundService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;

/**
 * The admin's player editor for the empire family (docs/CORE_SPEC.md#admin-panel): the player's empire in the running round.
 * An admin can rename it, set the exact amount of anything it holds, set its turns, end or give back its protection, and
 * bring it back into play. Amounts, turns and protection go through EmpireService::change() (the same lock, score, limits
 * and defeat check as every other change, and allowed for an empire that is out of play); the rename is its own
 * statement. Every call runs inside the caller's transaction, which also holds the admin log row.
 *
 * Amounts are whole numbers from 0 to EmpireService::MAX_COUNT, a meter lies between its own lowest and highest value, and
 * the tax rate between the ruleset's bounds. The limits the game keeps (workers never outnumber the people, buildings fit
 * the land) trim what an edit leaves over them; the result says what was trimmed, and the log keeps the value that stuck.
 */
final class EmpireEditor implements PlayerEditor
{
    /** The groups of amounts the editor sets, in the order the form shows them. `state` holds the people and the tax rate. */
    private const GROUPS = ['resources', 'land', 'buildings', 'units', 'workers', 'meters', 'state'];

    /** The types of field a ruleset may add (RulesetInterface::editorFields()). */
    private const OWN_TYPES = ['text', 'number', 'decimal', 'choice', 'checkbox', 'note'];

    private Lang $lang;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireStore $store,
        private EmpireService $empires,
        private Protection $protection,
        private TurnService $turns,
        private Defeat $defeat,
        private RoundService $rounds,
        private Clock $clock,
    ) {
        $this->lang = new Lang($ruleset->key());
    }

    public function describe(int $userId): ?array
    {
        $e = $this->empireOf($userId);
        if ($e === null) {
            return null;
        }
        $left = $this->protection->remaining($e);
        $facts = [
            'Name' => $e->name,
            'Status' => $e->inPlay() ? 'In play' : 'Out of play (' . $e->status . ')'
                . ($e->outReason === null ? '' : ': ' . $this->lang->name($e->outReason, 'reason'))
                . ($e->outAt === null ? '' : ', since ' . gmdate('Y-m-d H:i', $e->outAt) . ' UTC'),
            'Score' => $this->lang->number($e->score),
        ];
        if ($this->turns->maxTurns() > 0) {
            $facts['Turns'] = $this->lang->number($e->turns) . ' of ' . $this->lang->number($this->turns->maxTurns());
        }
        $facts['Protection'] = $left > 0 ? $this->protectionText($left) . ' left'
            : ($e->protectionEndedAt !== null ? 'Ended early' : 'None');
        $term = $this->lang->term('empire', true);
        $fields = [['name' => 'name', 'label' => "{$term} name", 'type' => 'text', 'value' => $e->name]];
        if ($this->turns->maxTurns() > 0) {
            $fields[] = ['name' => 'turns', 'label' => 'Turns', 'type' => 'number', 'value' => (string)$e->turns,
                'min' => '0', 'max' => (string)$this->turns->maxTurns(), 'group' => 'Turns'];
        }
        if ($left > 0) {
            $fields[] = ['name' => 'protection_end', 'label' => 'End protection now', 'type' => 'checkbox', 'value' => '',
                'group' => 'Protection', 'note' => "The {$this->lang->term('empire')} can be attacked from then on."];
        }
        if ($this->mayRestoreProtection($e)) {
            $fields[] = ['name' => 'protection_restore', 'label' => 'Give protection back', 'type' => 'checkbox', 'value' => '',
                'group' => 'Protection', 'note' => $this->restoreNote()];
        }
        if (!$e->inPlay()) {
            $fields[] = ['name' => 'return', 'label' => 'Bring back into play', 'type' => 'checkbox', 'value' => '',
                'group' => 'Out of play', 'note' => 'Keeps the state it has now, with any amounts set in the same save. Alliances and '
                    . 'treaties are not restored. If it still meets the game\'s defeat conditions the save is refused.'];
        }
        $fields[] = ['name' => '', 'type' => 'note', 'value' => '', 'group' => 'Amounts',
            'label' => 'Whole numbers from 0 to ' . $this->lang->number(EmpireService::MAX_COUNT) . '. The game\'s limits still apply: '
                . 'workers never outnumber the people and buildings must fit the land, so a value that breaks them is trimmed. '
                . 'An amount left as it is changes nothing.'];
        $own = array_values(array_map(static fn(array $f): array => $f['field'], $this->ownFields($e)));
        return ['heading' => $term, 'facts' => $facts, 'fields' => array_merge($fields, $this->amountFields($e->state), $own)];
    }

    public function apply(int $userId, array $input): array
    {
        // one transaction, so a change refused after an earlier step (a return that falls again at once) leaves nothing behind
        return $this->db->transaction(function () use ($userId, $input): array {
            $e = $this->empireOf($userId) ?? throw new GameError('admin_no_empire');
            if (self::ticked($input, 'protection_end') && self::ticked($input, 'protection_restore')) {
                throw new GameError('admin_protection_both');
            }
            // The return comes last, so that amounts set in the same save count when the empire is checked for a defeat again.
            $done = [
                isset($input['name']) ? $this->rename($e, (string)$input['name']) : null,
                isset($input['amount']) ? $this->amounts($e, is_array($input['amount']) ? $input['amount'] : []) : null,
            ];
            foreach (isset($input['ruleset']) ? $this->rulesetFields($userId, $input['ruleset']) : [] as $own) {
                $done[] = $own;
            }
            array_push($done,
                isset($input['turns']) ? $this->setTurns($e, (string)$input['turns']) : null,
                self::ticked($input, 'protection_end') ? $this->endProtection($e) : null,
                self::ticked($input, 'protection_restore') ? $this->restoreProtection($e) : null,
                self::ticked($input, 'return') ? $this->bringBack($e) : null,
            );
            return array_values(array_filter($done));
        });
    }

    /** @param array<string,mixed> $input */
    private static function ticked(array $input, string $name): bool
    {
        return !in_array($input[$name] ?? '', ['', '0', false, null], true);
    }

    /** The player's empire in the running round, out of play or not. */
    private function empireOf(int $userId): ?Empire
    {
        $round = $this->rounds->current();
        return $round === null ? null : $this->store->forPlayer($round['round_id'], $userId);
    }

    // ------------------------------------------------------------------ name

    /** @return ?array{action:string, changes:array<string,mixed>, notice:string} null when the name is as it was */
    private function rename(Empire $e, string $name): ?array
    {
        $name = EmpireService::cleanName($name);
        $from = $this->db->fetchValue('SELECT name FROM empires WHERE empire_id = :id FOR UPDATE', ['id' => $e->id]);
        if ($from === $name) {
            return null;
        }
        if ($this->db->fetchValue('SELECT 1 FROM empires WHERE round_id = :r AND name = :n AND empire_id <> :id',
            ['r' => $e->roundId, 'n' => $name, 'id' => $e->id]) !== null) {
            throw new GameError('name_taken');
        }
        $this->db->execute('UPDATE empires SET name = :n WHERE empire_id = :id', ['n' => $name, 'id' => $e->id]);
        return ['action' => 'empire.rename', 'changes' => ['name' => ['from' => $from, 'to' => $name]],
            'notice' => "The {$this->lang->term('empire')} is now called $name."];
    }

    // ------------------------------------------------------------------ amounts

    /**
     * The amount fields: one per resource, land type, building, unit, job and meter the ruleset has, and the people and tax
     * rate when it has them.
     * @return list<array{name:string, label:string, type:string, value:string, min:string, max:string, group:string}>
     */
    private function amountFields(EmpireState $s): array
    {
        $fields = [];
        foreach (self::GROUPS as $group) {
            foreach ($this->keys($group) as $key => $label) {
                $meter = $group === 'meters' ? $this->ruleset->meters()[$key] : null;
                $bounds = $this->bounds($group, $key);
                $fields[] = ['name' => "amount[$group][$key]", 'label' => $label, 'type' => $meter === null ? 'number' : 'decimal',
                    'value' => $this->shown($this->current($s, $group, $key)), 'min' => (string)$bounds[0], 'max' => (string)$bounds[1],
                    'group' => $this->groupTitle($group)];
            }
        }
        return $fields;
    }

    /** @return array<string,string> the group's keys the ruleset has, key => the label the form shows */
    private function keys(string $group): array
    {
        $labels = [];
        switch ($group) {
            case 'resources':
                foreach (array_keys($this->ruleset->resources()) as $k) {
                    $labels[(string)$k] = $this->lang->name((string)$k, 'resource');
                }
                break;
            case 'land':
                foreach (array_keys($this->ruleset->landTypes()) as $k) {
                    $labels[(string)$k] = $this->lang->name((string)$k, 'land');
                }
                break;
            case 'buildings':
                foreach (array_keys($this->ruleset->buildings()) as $k) {
                    $labels[(string)$k] = $this->lang->name((string)$k, 'building');
                }
                break;
            case 'units':
                foreach (array_keys($this->ruleset->units()) as $k) {
                    $labels[(string)$k] = $this->lang->name((string)$k, 'unit');
                }
                break;
            case 'workers':
                foreach (array_keys($this->ruleset->jobs()) as $k) {
                    $labels[(string)$k] = $this->lang->name((string)$k, 'job');
                }
                break;
            case 'meters':
                foreach (array_keys($this->ruleset->meters()) as $k) {
                    $labels[(string)$k] = $this->lang->name((string)$k, 'meter');
                }
                break;
            default:
                if ($this->ruleset->population() !== []) {
                    $labels['population'] = 'People';
                    if (isset($this->ruleset->population()['tax_rate'])) {
                        $labels['tax_rate'] = 'Tax rate (%)';
                    }
                }
        }
        return $labels;
    }

    private function groupTitle(string $group): string
    {
        return match ($group) {
            'resources' => 'Resources',
            'land' => $this->lang->term('land', true),
            'buildings' => 'Buildings',
            'units' => 'Units',
            'workers' => 'Workers',
            'meters' => 'Meters',
            default => 'People and tax',
        };
    }

    /** @return array{0:int|float, 1:int|float} the lowest and highest value the field takes */
    private function bounds(string $group, string $key): array
    {
        if ($group === 'meters') {
            $def = $this->ruleset->meters()[$key];
            return [$def['min'], $def['max']];
        }
        if ($group === 'state' && $key === 'tax_rate') {
            $range = $this->ruleset->population()['tax_rate'];
            return [(int)$range['min'], (int)$range['max']];
        }
        return [0, EmpireService::MAX_COUNT];
    }

    /** A value as the form shows it: a whole number as it is, a meter with at most four decimals. */
    private function shown(int|float $v): string
    {
        return is_int($v) ? (string)$v : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    }

    private function current(EmpireState $s, string $group, string $key): int|float
    {
        return match ($group) {
            'resources' => $s->resources[$key] ?? 0,
            'land' => $s->land[$key] ?? 0,
            'buildings' => $s->buildings[$key] ?? 0,
            'units' => $s->units[$key] ?? 0,
            'workers' => $s->workers[$key] ?? 0,
            'meters' => $s->meters[$key] ?? $this->ruleset->meters()[$key]['start'],
            default => $key === 'tax_rate' ? $s->taxRate : $s->population,
        };
    }

    /**
     * Read the posted amounts: group => key => value, each checked against the ruleset and its bounds. A value that is the
     * current one (the form is filled in with them) is dropped, so the result holds only what would change.
     * @param array<mixed> $asked
     * @return array<string,array<string,int|float>>
     * @throws GameError unknown_field, bad_amount
     */
    private function parseAmounts(array $asked, EmpireState $s): array
    {
        $out = [];
        foreach ($asked as $group => $items) {
            if (!is_string($group) || !in_array($group, self::GROUPS, true) || !is_array($items)) {
                throw new GameError('unknown_field', ['name' => is_string($group) ? $group : '?']);
            }
            $known = $this->keys($group);
            foreach ($items as $key => $text) {
                if (!is_string($key) || !isset($known[$key])) {
                    throw new GameError('unknown_field', ['name' => "$group.$key"]);
                }
                $text = is_string($text) ? trim($text) : '';
                if ($text === '') {
                    continue;   // a field left blank is left as it is
                }
                [$low, $high] = $this->bounds($group, $key);
                $meter = $group === 'meters';
                $valid = $meter ? preg_match('/^-?\d{1,7}(\.\d{1,4})?$/', $text) === 1 : preg_match('/^-?\d{1,9}$/', $text) === 1;
                $value = $valid ? ($meter ? round((float)$text, 4) : (int)$text) : null;
                $now = $this->current($s, $group, $key);
                if ($value !== null && $value == ($meter ? round((float)$now, 4) : $now)) {
                    continue;   // the amount it has now
                }
                if ($value === null || $value < $low || $value > $high) {
                    throw new GameError('bad_amount', ['name' => $known[$key], 'min' => $low, 'max' => $high]);
                }
                $out[$group][$key] = $value;
            }
        }
        return $out;
    }

    /**
     * @param array<mixed> $asked
     * @return ?array{action:string, changes:array<string,mixed>, notice:string} null when no amount differs from its current value
     */
    private function amounts(Empire $e, array $asked): ?array
    {
        $wanted = $this->parseAmounts($asked, $e->state);
        if ($wanted === []) {
            return null;
        }
        $diff = [];   // "group.key" => [from, wanted]
        $after = $this->empires->change($e->id, function (Empire $x) use ($wanted, &$diff): void {
            $s = $x->state;
            $fields = ['resources' => $s->resources, 'land' => $s->land, 'buildings' => $s->buildings, 'units' => $s->units,
                'workers' => $s->workers, 'meters' => $s->meters, 'skills' => $s->skills];
            $population = $s->population;
            $tax = $s->taxRate;
            foreach ($wanted as $group => $items) {
                foreach ($items as $key => $value) {
                    $from = $this->current($s, $group, $key);
                    if ($from == $value) {
                        continue;
                    }
                    $diff["$group.$key"] = [$from, $value];
                    if ($group === 'state') {
                        $key === 'tax_rate' ? $tax = (int)$value : $population = (int)$value;
                        continue;
                    }
                    $fields[$group][$key] = $value;
                    if ($group === 'workers') {
                        $def = $this->ruleset->jobs()[$key];
                        if ($value === 0) {
                            unset($fields['skills'][$key]);
                        } elseif (isset($def['skill']) && !isset($fields['skills'][$key])) {
                            $fields['skills'][$key] = (float)$def['skill']['start'];
                        }
                    }
                }
            }
            if ($diff === []) {
                throw new GameError('nothing_changed');
            }
            $x->state = $s->with($fields + ['population' => $population, 'taxRate' => $tax]);
        }, true);
        $changes = [];
        $trimmed = [];
        foreach ($diff as $name => [$from, $value]) {
            [$group, $key] = explode('.', $name, 2);
            $now = $this->current($after->state, $group, $key);
            $changes[$name] = ['from' => $from, 'to' => $now] + ($now == $value ? [] : ['requested' => $value]);
            if ($now != $value) {
                $trimmed[] = ($this->keys($group)[$key] ?? $key) . ' is ' . $now . ', not ' . $value;
            }
        }
        $notice = 'Saved ' . count($changes) . ' amount' . (count($changes) === 1 ? '' : 's') . '.'
            . ($trimmed === [] ? '' : ' The game\'s limits changed ' . implode('; ', $trimmed) . '.')
            . ($after->inPlay() ? '' : ' The ' . $this->lang->term('empire') . ' fell because of this change.');
        return ['action' => 'empire.amounts', 'changes' => $changes, 'notice' => $notice];
    }

    // ------------------------------------------------------------------ the ruleset's own fields

    /**
     * The fields the ruleset adds (RulesetInterface::editorFields()), each as the form shows it: the name moves under
     * `ruleset[...]` (the form posts it as `game[ruleset][...]`, so it can never be the name of an engine field), and a
     * field with no group goes under the ruleset's name. Checked here, since a wrong field is the ruleset's bug: a name of
     * letters, digits and underscores (`cooks[downtown]` nests), a known type, each name once.
     * @return array<string, array{field:array<string,mixed>, def:array<string,mixed>}> keyed by the ruleset's own name
     */
    private function ownFields(Empire $e): array
    {
        $out = [];
        foreach ($this->ruleset->editorFields($e->state, $this->context($e)) as $def) {
            $name = (string)$def['name'];
            $type = (string)$def['type'];
            $note = $type === 'note';
            if (($note ? $name !== '' : preg_match('/^[A-Za-z][A-Za-z0-9_]*(\[[A-Za-z0-9_]+\])*$/', $name) !== 1)
                || !in_array($type, self::OWN_TYPES, true) || isset($out[$name])
                || ($type === 'choice' && (!is_array($def['options'] ?? null) || $def['options'] === []))) {
                throw new \LogicException("The ruleset '{$this->ruleset->key()}' lists a bad editor field '$name' of type '$type'.");
            }
            $field = $def + ['value' => '', 'group' => $this->ruleset->name()];
            if ($type === 'number' || $type === 'decimal') {
                $field += ['min' => '0', 'max' => (string)EmpireService::MAX_COUNT];
            }
            $field['name'] = $note ? '' : (string)preg_replace('/^([^\[]+)/', 'ruleset[$1]', $name);
            $out[$note ? 'note#' . count($out) : $name] = ['field' => $field, 'def' => $def + ['value' => '']];
        }
        return $out;
    }

    private function context(Empire $e): EditorContext
    {
        return new EditorContext($this->db, $e->id, $e->userId, $e->roundId, $this->clock->now());
    }

    /**
     * Apply the ruleset's own fields the form posts (`game[ruleset][...]`), each checked against what the ruleset declared
     * and dropped when it is as it is now; the ones that differ are set in one change of the empire, in the form's order,
     * through RulesetInterface::editorSet(). One log entry for each field. A field left blank is left as it is.
     * @return list<array{action:string, changes:array<string,mixed>, notice:string}>
     * @throws GameError unknown_field, bad_amount, bad_value, or whatever the ruleset refuses with
     */
    private function rulesetFields(int $userId, mixed $asked): array
    {
        if (!is_array($asked)) {
            throw new GameError('unknown_field', ['name' => 'ruleset']);
        }
        $e = $this->empireOf($userId) ?? throw new GameError('admin_no_empire');
        $posted = self::flatten($asked);
        $defs = $this->ownFields($e);
        foreach (array_keys($posted) as $name) {
            if (!isset($defs[$name]) || $defs[$name]['def']['type'] === 'note') {
                throw new GameError('unknown_field', ['name' => $name]);
            }
        }
        $wanted = [];   // name => [the declared field, from, to]
        foreach ($defs as $name => ['def' => $def]) {
            if (!isset($posted[$name]) || $def['type'] === 'note') {
                continue;
            }
            $change = $this->ownChange($def, $posted[$name]);
            if ($change !== null) {
                $wanted[$name] = [$def, ...$change];
            }
        }
        if ($wanted === []) {
            return [];
        }
        $context = $this->context($e);
        $after = $this->empires->change($e->id, function (Empire $x) use ($wanted, $context): void {
            $state = $x->state;
            foreach ($wanted as $name => [, , $to]) {
                $state = $this->ruleset->editorSet($name, $to, $state, $context);
            }
            $x->state = $state;
        }, true);
        $now = $this->ownFields($after);   // what stuck: a ruleset may keep a value inside its own limits
        $done = [];
        foreach ($wanted as $name => [$def, $from, $to]) {
            $changes = [$name => ['from' => $from, 'to' => $to]];
            $kept = $def['type'] === 'checkbox' ? null : $now[$name]['def']['value'] ?? null;
            $stuck = $kept === null || self::sameValue($def, $kept, $to) ? $to : self::typed($def, $kept);
            if ($stuck !== $to) {
                $changes[$name] = ['from' => $from, 'to' => $stuck, 'requested' => $to];
            }
            $label = (string)($def['label'] ?? $name);
            $shown = (string)(($def['options'] ?? [])[(string)$stuck] ?? $stuck);
            $limited = $stuck === $to ? '' : " (asked for $to; the game's limits kept it there)";
            $done[] = ['action' => self::actionOf($this->ruleset->key(), $name), 'changes' => $changes,
                'notice' => $def['type'] === 'checkbox' ? "$label: done." : "$label is now $shown$limited."];
        }
        return $done;
    }

    /**
     * One posted value against its declared field: null when it leaves the field as it is (blank, equal to the current
     * value, a checkbox not ticked or already ticked), else [from, to] as typed values.
     * @param array<string,mixed> $def
     * @return ?array{0:string|int|float|bool, 1:string|int|float|bool}
     * @throws GameError bad_amount, bad_value
     */
    private function ownChange(array $def, string $text): ?array
    {
        $type = (string)$def['type'];
        $label = (string)($def['label'] ?? $def['name']);
        $current = (string)($def['value'] ?? '');
        if ($type === 'checkbox') {
            return in_array($text, ['', '0'], true) || $current === '1' ? null : [false, true];
        }
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if ($type === 'text') {
            $max = max(1, (int)($def['max_length'] ?? 255));
            if (mb_strlen($text) > $max) {
                throw new GameError('bad_value', ['name' => $label]);
            }
            return $text === $current ? null : [$current, $text];
        }
        if ($type === 'choice') {
            if (!array_key_exists($text, (array)$def['options'])) {
                throw new GameError('bad_value', ['name' => $label]);
            }
            return $text === $current ? null : [$current, $text];
        }
        $whole = $type === 'number';
        $low = isset($def['min']) ? (float)$def['min'] : 0.0;
        $high = isset($def['max']) ? (float)$def['max'] : (float)EmpireService::MAX_COUNT;
        $valid = $whole ? preg_match('/^-?\d{1,9}$/', $text) === 1 : preg_match('/^-?\d{1,7}(\.\d{1,4})?$/', $text) === 1;
        $to = $valid ? ($whole ? (int)$text : round((float)$text, 4)) : null;
        if ($to !== null && self::sameValue($def, $current, $to)) {
            return null;
        }
        if ($to === null || $to < $low || $to > $high) {
            throw new GameError('bad_amount', ['name' => $label, 'min' => $def['min'] ?? '0', 'max' => $def['max'] ?? (string)EmpireService::MAX_COUNT]);
        }
        return [self::typed($def, $current), $to];
    }

    /** A field's text as its type's value: a whole number, a decimal to four places, or the text. @param array<string,mixed> $def */
    private static function typed(array $def, string $text): string|int|float
    {
        return match ($def['type']) {
            'number' => (int)$text,
            'decimal' => round((float)$text, 4),
            default => $text,
        };
    }

    /** Whether text $a and the value $b are the same value for the field's type. @param array<string,mixed> $def */
    private static function sameValue(array $def, string $a, string|int|float|bool $b): bool
    {
        return in_array($def['type'], ['number', 'decimal'], true) ? self::typed($def, $a) == $b : $a === (string)$b;
    }

    /**
     * Posted nested fields as bracket names: ['cooks' => ['downtown' => '3']] is 'cooks[downtown]' => '3'.
     * @param array<mixed> $posted
     * @return array<string,string>
     */
    private static function flatten(array $posted, string $prefix = ''): array
    {
        $out = [];
        foreach ($posted as $key => $value) {
            $name = $prefix === '' ? (string)$key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                $out += self::flatten($value, $name);
            } else {
                $out[$name] = is_scalar($value) ? (string)$value : '';
            }
        }
        return $out;
    }

    /** The admin log's action for a ruleset field: `empire.<ruleset key>.<field>`, brackets as dots, within the column's 48 characters. */
    private static function actionOf(string $rulesetKey, string $name): string
    {
        return substr('empire.' . $rulesetKey . '.' . str_replace(['][', '[', ']'], ['.', '.', ''], $name), 0, 48);
    }

    // ------------------------------------------------------------------ turns

    /** @return ?array{action:string, changes:array<string,mixed>, notice:string} null when blank or as it is now */
    private function setTurns(Empire $e, string $text): ?array
    {
        $max = $this->turns->maxTurns();
        $text = trim($text);
        if ($text === '') {
            return null;   // a field left blank is left as it is
        }
        if ($max < 1 || preg_match('/^\d{1,9}$/', $text) !== 1 || (int)$text > $max) {
            throw new GameError('bad_amount', ['name' => 'Turns', 'min' => 0, 'max' => $max]);
        }
        $to = (int)$text;
        if ($to === $e->turns) {
            return null;
        }
        $from = 0;
        $this->empires->change($e->id, function (Empire $x) use ($to, &$from): void {
            $from = $x->turns;
            $x->turns = $to;
        }, true);
        return ['action' => 'empire.turns', 'changes' => ['turns' => ['from' => $from, 'to' => $to]],
            'notice' => "Turns are now $to."];
    }

    // ------------------------------------------------------------------ protection

    /** @return array{action:string, changes:array<string,mixed>, notice:string} */
    private function endProtection(Empire $e): array
    {
        $changes = [];
        $this->empires->change($e->id, function (Empire $x) use (&$changes): void {
            $left = $this->protection->remaining($x);
            if ($left < 1) {
                throw new GameError('admin_not_protected');
            }
            $x->protectionEndedAt = $this->clock->now();
            $changes = [$this->protectionKey() => ['from' => $left, 'to' => 0], 'protection_ended_at' => ['from' => null, 'to' => $x->protectionEndedAt]];
        }, true);
        return ['action' => 'empire.protection_end', 'changes' => $changes, 'notice' => 'Protection has ended.'];
    }

    /** @return array{action:string, changes:array<string,mixed>, notice:string} */
    private function restoreProtection(Empire $e): array
    {
        $full = $this->fullProtection();
        $changes = [];
        $this->empires->change($e->id, function (Empire $x) use ($full, &$changes): void {
            if ($full < 1) {
                throw new GameError('admin_no_protection');
            }
            $left = $this->protection->remaining($x);
            if ($x->protectionEndedAt === null && $left >= $full) {
                throw new GameError('admin_protection_full');
            }
            $changes = [$this->protectionKey() => ['from' => $left, 'to' => $full],
                'protection_ended_at' => ['from' => $x->protectionEndedAt, 'to' => null]];
            $x->protectionEndedAt = null;
            if ($this->ruleset->turnModel() === TurnModel::DailyTurns) {
                // protection counts the turns spent: with none spent, all of it is left
                $changes['turns_used'] = ['from' => $x->turnsUsed, 'to' => 0];
                $x->turnsUsed = 0;
                return;
            }
            // protection counts the time since the empire was founded: found it again now (or at the round's start, if later)
            $start = max($this->clock->now(), (int)$this->db->fetchValue('SELECT starts_at FROM rounds WHERE round_id = :r',
                ['r' => $x->roundId]));
            $changes['created_at'] = ['from' => $x->createdAt, 'to' => $start];
            $x->createdAt = $start;
            $this->db->execute('UPDATE empires SET created_at = :t WHERE empire_id = :id', ['t' => $start, 'id' => $x->id]);
        }, true);
        return ['action' => 'empire.protection_restore', 'changes' => $changes,
            'notice' => 'Protection is back: ' . $this->protectionText($full) . ' left.'];
    }

    /** What protection is measured in: `protection_turns` for daily turns, `protection_seconds` otherwise. */
    private function protectionKey(): string
    {
        return $this->ruleset->turnModel() === TurnModel::DailyTurns ? 'protection_turns' : 'protection_seconds';
    }

    /** The whole of the ruleset's protection: turns (DailyTurns) or seconds; 0 when it has none. */
    private function fullProtection(): int
    {
        $pace = $this->ruleset->pace();
        return match ($this->ruleset->turnModel()) {
            TurnModel::DailyTurns => (int)$pace['protection_turns'],
            TurnModel::ContinuousWithActions => (int)$pace['protection_hours'] * 3600,
            TurnModel::WorldCalendar => (int)$pace['protection_days'] * (int)$pace['day_minutes'] * 60,
        };
    }

    private function protectionText(int $left): string
    {
        return $this->ruleset->turnModel() === TurnModel::DailyTurns
            ? $this->lang->number($left) . ' turn' . ($left === 1 ? '' : 's') : $this->lang->duration($left);
    }

    private function mayRestoreProtection(Empire $e): bool
    {
        $full = $this->fullProtection();
        return $full > 0 && ($e->protectionEndedAt !== null || $this->protection->remaining($e) < $full);
    }

    private function restoreNote(): string
    {
        return $this->ruleset->turnModel() === TurnModel::DailyTurns
            ? 'Counts the turns spent as none, so all ' . $this->protectionText($this->fullProtection()) . ' are left again.'
            : 'Starts the clock again now, so all ' . $this->protectionText($this->fullProtection()) . ' are left again. The '
                . $this->lang->term('empire') . '\'s creation time moves with it.';
    }

    // ------------------------------------------------------------------ out of play

    /** @return array{action:string, changes:array<string,mixed>, notice:string} */
    private function bringBack(Empire $e): array
    {
        $changes = [];
        $after = $this->empires->change($e->id, function (Empire $x) use (&$changes): void {
            $changes = ['status' => ['from' => $x->status, 'to' => Empire::ACTIVE], 'out_reason' => ['from' => $x->outReason, 'to' => null]];
            $this->defeat->reinstate($x);
        }, true);
        if (!$after->inPlay()) {
            // the change's own defeat check took it down again: keep nothing (the caller's transaction rolls back)
            throw new GameError('admin_falls_again', ['reason' => (string)$after->outReason]);
        }
        return ['action' => 'empire.return', 'changes' => $changes,
            'notice' => 'The ' . $this->lang->term('empire') . ' is back in play.'];
    }
}
