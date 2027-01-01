<?php
/**
 * @var ?array $round @var bool $open @var ?array $turn @var ?array $side @var ?array $flash
 * @var ?array $join the join form: `mode` and the `seats` (key, name, taken); only for a player with no side
 * @var ?list<array> $units the side's units, each with its places, its order in words and its `extras`, the ruleset's own order types it may be given, each with the `place` it takes (`none`, `adjacent` or `any`) and, for an `any` type the ruleset narrows, the `places` it may name (key => label; else null); only for a side
 * @var ?list<array{type:string, label:string, place:string, per_turn:int, used:int, places:?array<string,string>}> $side_kinds the kinds of order the side gives as a whole, each with the `places` the ruleset narrows it to (null: every place)
 * @var ?list<array> $side_gave the orders the side gave as a whole for this turn, each with its `slot`, `type` and `summary` in words
 * @var ?array<string,string> $side_places every place of the map, key => label, for those that name one
 * @var bool $support @var int $retreats how many places a retreat may list (0: none) @var bool $rename
 * @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\GamePaths $paths @var \RealmForge\Core\Lang $lang
 */
$field = static fn(string $unit, string $name): string => 'unit' . $unit . '_' . $name;
?>
<section class="card narrow">
    <h1><?= e($lang->page('orders')) ?></h1>
    <?php if (($flash ?? null) !== null): ?><p class="notice <?= $flash['kind'] === 'error' ? 'error' : 'ok' ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>
    <?php if ($round === null): ?>
        <p><?= e($lang->t('orders.none')) ?></p>
    <?php elseif (!$open || $turn === null): ?>
        <p><?= e($lang->t('orders.over')) ?></p>
    <?php else: ?>
        <p><?= e($lang->t('orders.turn', ['turn' => $turn['turn_no']])) ?>
            <?= e($lang->t('orders.deadline', ['until' => gmdate('j M H:i', $turn['deadline']) . ' UTC'])) ?></p>
        <?php if ($side === null): ?>
            <p class="muted"><?= e($lang->t('orders.no_side')) ?></p>
            <form method="post" action="<?= e($paths->url('/orders/join')) ?>">
                <?= $csrf->field() ?>
                <?php if ($join['mode'] === 'seats'): ?>
                    <fieldset>
                        <legend><?= e($lang->t('orders.choose_seat')) ?></legend>
                        <?php foreach ($join['seats'] as $i => $seat): ?>
                            <label class="choice">
                                <input type="radio" name="seat" value="<?= e($seat['key']) ?>" <?= $seat['taken'] ? 'disabled' : '' ?> <?= $i === 0 ? 'required' : '' ?>>
                                <?= e($seat['name']) ?><?= $seat['taken'] ? ' ' . e($lang->t('orders.seat_taken')) : '' ?>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endif; ?>
                <label for="side_name"><?= e($lang->t('orders.side_name')) ?></label>
                <input id="side_name" name="name" type="text" <?= $join['mode'] === 'seats' ? '' : 'required' ?> minlength="3" maxlength="32">
                <button type="submit"><?= e($lang->t('orders.join')) ?></button>
            </form>
        <?php elseif ($side['status'] === 'out'): ?>
            <p><?= e($lang->t('orders.side_out', ['name' => $side['name']])) ?></p>
        <?php else: ?>
            <p><?= e($lang->t('orders.side', ['name' => $side['name'], 'units' => count($units)])) ?>
                <?= e($lang->t($turn['ordered'] === 1 ? 'orders.ordered_one' : 'orders.ordered', ['ordered' => $turn['ordered'], 'units' => $turn['units']])) ?></p>
            <?php if ($side['status'] === 'dormant'): ?><p class="notice error" role="status"><?= e($lang->t('orders.dormant')) ?></p><?php endif; ?>
            <?php if (!$turn['orders_open']): ?><p class="notice error" role="status"><?= e($lang->t('orders.locked')) ?></p><?php endif; ?>
            <p class="muted"><?= e($lang->t('orders.hint')) ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($round !== null && $side !== null): ?>
        <p><a href="<?= e($paths->url('/reports')) ?>"><?= e($lang->t('orders.reports_link')) ?></a></p>
    <?php endif; ?>
</section>

<?php if ($side !== null && $side['status'] !== 'out' && $turn !== null && $open && $side_kinds !== []): ?>
    <section class="card narrow">
        <h2><?= e($lang->t('orders.side_title')) ?></h2>
        <p class="muted"><?= e($lang->t('orders.side_hint')) ?></p>
        <?php if ($side_gave === []): ?>
            <p><?= e($lang->t('orders.side_none')) ?></p>
        <?php else: ?>
            <ul>
                <?php foreach ($side_gave as $o): ?>
                    <li>
                        <?= e($o['summary']) ?>
                        <?php if ($turn['orders_open']): ?>
                            <form method="post" action="<?= e($paths->url('/orders/side-order')) ?>" class="inline">
                                <?= $csrf->field() ?>
                                <input type="hidden" name="slot" value="<?= e((string)$o['slot']) ?>">
                                <button type="submit" name="do" value="clear" class="small secondary"><?= e($lang->t('orders.side_clear')) ?></button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($turn['orders_open']): foreach ($side_kinds as $kind): $key = 'side_' . $kind['type']; ?>
            <form method="post" action="<?= e($paths->url('/orders/side-order')) ?>">
                <?= $csrf->field() ?>
                <input type="hidden" name="type" value="<?= e($kind['type']) ?>">
                <h3><?= e($kind['label']) ?></h3>
                <p class="muted"><?= e($lang->t('orders.side_used', ['used' => $kind['used'], 'max' => $kind['per_turn']])) ?></p>
                <?php if ($kind['place'] !== 'none'): ?>
                    <label for="<?= e($key . '_place') ?>"><?= e($lang->t('orders.place')) ?></label>
                    <select id="<?= e($key . '_place') ?>" name="place" <?= $kind['place'] === 'required' ? 'required' : '' ?>>
                        <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                        <?php foreach ($kind['places'] ?? $side_places as $place => $label): ?>
                            <option value="<?= e((string)$place) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <?php if ($side_gave !== []): ?>
                    <label for="<?= e($key . '_slot') ?>"><?= e($lang->t('orders.side_slot')) ?></label>
                    <select id="<?= e($key . '_slot') ?>" name="slot">
                        <option value=""><?= e($lang->t('orders.side_slot_new')) ?></option>
                        <?php foreach ($side_gave as $o): ?>
                            <option value="<?= e((string)$o['slot']) ?>"><?= e($lang->t('orders.side_slot_replace', ['order' => $o['summary']])) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <button type="submit" name="do" value="save"><?= e($lang->t('orders.side_save')) ?></button>
            </form>
        <?php endforeach; endif; ?>
    </section>
<?php endif; ?>

<?php if ($side !== null && $side['status'] !== 'out' && $turn !== null && $open): ?>
    <?php foreach ($units as $u): $id = (string)$u['unit_id']; ?>
        <section class="card narrow">
            <h2><?= e($u['label']) ?></h2>
            <p class="muted"><?= e($lang->t('orders.stands_at', ['place' => $u['where']])) ?></p>
            <p><?= e($lang->t('orders.current')) ?> <strong><?= e($u['summary']) ?></strong></p>
            <?php if ($turn['orders_open']): ?>
                <?php
                $current = $u['order'] === null ? 'hold' : ($u['order']['type'] === 'support' ? (isset($u['order']['at']) ? 'support_hold' : 'support_move') : $u['order']['type']);
                $types = ['hold'];
                if ($u['can_move'] && $u['moves'] !== []) {
                    $types[] = 'move';
                }
                if ($support && $u['reach'] !== []) {
                    array_push($types, 'support_hold', 'support_move');
                }
                // the fields each order type reads, written on its option for the page's script to show and hide (the server reads only
                // these too): the place for a move or a support, where the supported unit starts for a support of a move, and the fall-back
                // places for any order
                $fields = ['hold' => [], 'move' => ['place'], 'support_hold' => ['place'], 'support_move' => ['place', 'from']];
                // the ruleset's own orders of a unit: each takes no place, one next to the unit, or one anywhere on the map. A type whose
                // places the ruleset narrows has a list of its own (`place_any_<type>`); the others share the full one (`place_any`)
                $usesReach = count($types) > 1;
                $usesAny = false;
                $anyType = false;
                $narrowed = [];
                foreach ($u['extras'] as $x) {
                    $types[] = $x['type'];
                    $hasList = $x['place'] === 'any' && $x['places'] !== null;
                    $fields[$x['type']] = match (true) {
                        $x['place'] === 'none' => [],
                        $hasList => ['place_any_' . $x['type']],
                        $x['place'] === 'any' => ['place_any'],
                        default => ['place'],
                    };
                    $usesReach = $usesReach || $x['place'] === 'adjacent';
                    if ($hasList) {
                        $narrowed[$x['type']] = $x['places'];
                    } elseif ($x['place'] === 'any') {
                        $usesAny = true;
                        $anyType = $anyType || $x['type'] === $current;
                    }
                }
                $retreatFields = $retreats > 0 && $u['reach'] !== [] ? ['fallback'] : [];
                $chosen = $u['order']['to'] ?? $u['order']['at'] ?? null;
                ?>
                <form method="post" action="<?= e($paths->url('/orders/order')) ?>">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="unit" value="<?= e($id) ?>">
                    <label for="<?= e($field($id, 'type')) ?>"><?= e($lang->t('orders.order')) ?></label>
                    <select id="<?= e($field($id, 'type')) ?>" name="type">
                        <?php foreach ($types as $type): ?>
                            <option value="<?= e($type) ?>" data-fields="<?= e(implode(' ', array_merge($fields[$type] ?? [], $retreatFields))) ?>" <?= $type === $current ? 'selected' : '' ?>><?= e($lang->name($type, 'order')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($usesReach): ?>
                        <div class="order-field" data-field="place">
                            <label for="<?= e($field($id, 'place')) ?>"><?= e($lang->t('orders.place')) ?></label>
                            <select id="<?= e($field($id, 'place')) ?>" name="place">
                                <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                                <?php foreach ($u['reach_labels'] as $key => $label): ?>
                                    <option value="<?= e($key) ?>" <?= !$anyType && (string)$key === $chosen ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if (in_array('support_move', $types, true)): ?>
                            <div class="order-field" data-field="from">
                                <label for="<?= e($field($id, 'from')) ?>"><?= e($lang->t('orders.from')) ?></label>
                                <select id="<?= e($field($id, 'from')) ?>" name="from">
                                    <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                                    <?php foreach ($u['next_to_reach'] as $key => $label): ?>
                                        <option value="<?= e($key) ?>" <?= (string)$key === ($u['order']['from'] ?? null) ? 'selected' : '' ?>><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($usesAny): ?>
                        <div class="order-field" data-field="place_any">
                            <label for="<?= e($field($id, 'place_any')) ?>"><?= e($lang->t('orders.place_any')) ?></label>
                            <select id="<?= e($field($id, 'place_any')) ?>" name="place_any">
                                <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                                <?php foreach ($side_places as $key => $label): ?>
                                    <option value="<?= e((string)$key) ?>" <?= $anyType && (string)$key === $chosen ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($narrowed as $type => $places): ?>
                        <div class="order-field" data-field="<?= e('place_any_' . $type) ?>">
                            <label for="<?= e($field($id, 'place_any_' . $type)) ?>"><?= e($lang->t('orders.place')) ?></label>
                            <select id="<?= e($field($id, 'place_any_' . $type)) ?>" name="<?= e('place_any_' . $type) ?>">
                                <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                                <?php foreach ($places as $key => $label): ?>
                                    <option value="<?= e((string)$key) ?>" <?= $type === $current && (string)$key === $chosen ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endforeach; ?>
                    <?php for ($i = 0; $i < $retreats && $u['reach'] !== []; $i++): ?>
                        <div class="order-field" data-field="fallback">
                            <label for="<?= e($field($id, 'retreat' . $i)) ?>"><?= e($lang->t('orders.retreat_choice', ['n' => $i + 1])) ?></label>
                            <select id="<?= e($field($id, 'retreat' . $i)) ?>" name="retreat[]">
                                <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                                <?php foreach ($u['reach_labels'] as $key => $label): ?>
                                    <option value="<?= e($key) ?>" <?= (string)$key === ($u['order']['retreat'][$i] ?? null) ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endfor; ?>
                    <button type="submit" name="do" value="save"><?= e($lang->t('orders.save')) ?></button>
                    <?php if ($u['order'] !== null): ?>
                        <button type="submit" name="do" value="clear" class="secondary"><?= e($lang->t('orders.clear')) ?></button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
            <?php if ($rename): ?>
                <form method="post" action="<?= e($paths->url('/orders/rename')) ?>">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="unit" value="<?= e($id) ?>">
                    <label for="<?= e($field($id, 'name')) ?>"><?= e($lang->t('orders.unit_name')) ?></label>
                    <input id="<?= e($field($id, 'name')) ?>" name="name" type="text" maxlength="32" value="<?= e($u['name'] ?? '') ?>">
                    <button type="submit" class="small"><?= e($lang->t('orders.rename')) ?></button>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
