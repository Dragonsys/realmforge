<?php
/**
 * @var ?array $round @var bool $open @var ?array $turn @var ?array $side @var ?array $flash
 * @var ?array $join the join form: `mode` and the `seats` (key, name, taken); only for a player with no side
 * @var ?list<array> $units the side's units, each with its places and its order in words; only for a side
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
                <?= e($lang->t('orders.ordered', ['ordered' => $turn['ordered'], 'units' => $turn['units']])) ?></p>
            <?php if ($side['status'] === 'dormant'): ?><p class="notice error" role="status"><?= e($lang->t('orders.dormant')) ?></p><?php endif; ?>
            <?php if (!$turn['orders_open']): ?><p class="notice error" role="status"><?= e($lang->t('orders.locked')) ?></p><?php endif; ?>
            <p class="muted"><?= e($lang->t('orders.hint')) ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($round !== null && $side !== null): ?>
        <p><a href="<?= e($paths->url('/reports')) ?>"><?= e($lang->t('orders.reports_link')) ?></a></p>
    <?php endif; ?>
</section>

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
                $chosen = $u['order']['to'] ?? $u['order']['at'] ?? null;
                ?>
                <form method="post" action="<?= e($paths->url('/orders/order')) ?>">
                    <?= $csrf->field() ?>
                    <input type="hidden" name="unit" value="<?= e($id) ?>">
                    <label for="<?= e($field($id, 'type')) ?>"><?= e($lang->t('orders.order')) ?></label>
                    <select id="<?= e($field($id, 'type')) ?>" name="type">
                        <?php foreach ($types as $type): ?>
                            <option value="<?= e($type) ?>" <?= $type === $current ? 'selected' : '' ?>><?= e($lang->name($type, 'order')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (count($types) > 1): ?>
                        <label for="<?= e($field($id, 'place')) ?>"><?= e($lang->t('orders.place')) ?></label>
                        <select id="<?= e($field($id, 'place')) ?>" name="place">
                            <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                            <?php foreach ($u['reach_labels'] as $key => $label): ?>
                                <option value="<?= e($key) ?>" <?= (string)$key === $chosen ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (in_array('support_move', $types, true)): ?>
                            <label for="<?= e($field($id, 'from')) ?>"><?= e($lang->t('orders.from')) ?></label>
                            <select id="<?= e($field($id, 'from')) ?>" name="from">
                                <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                                <?php foreach ($u['next_to_reach'] as $key => $label): ?>
                                    <option value="<?= e($key) ?>" <?= (string)$key === ($u['order']['from'] ?? null) ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php for ($i = 0; $i < $retreats && $u['reach'] !== []; $i++): ?>
                        <label for="<?= e($field($id, 'retreat' . $i)) ?>"><?= e($lang->t('orders.retreat_choice', ['n' => $i + 1])) ?></label>
                        <select id="<?= e($field($id, 'retreat' . $i)) ?>" name="retreat[]">
                            <option value=""><?= e($lang->t('orders.no_place')) ?></option>
                            <?php foreach ($u['reach_labels'] as $key => $label): ?>
                                <option value="<?= e($key) ?>" <?= (string)$key === ($u['order']['retreat'][$i] ?? null) ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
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
