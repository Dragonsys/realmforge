<?php
/**
 * The bank (shared feature `bank`): its own page, like diplomacy and the market. The panel itself is the shared
 * view shared/bank/panel, which a family or ruleset may override.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Shared\Bank\BankService $bank @var list<array<string,mixed>> $holdings
 * @var array<string,float> $rates @var int $now @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
?>
<h1><?= e($lang->page('bank')) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<?= $this->render('shared/bank/panel', ['bank' => $bank, 'lang' => $lang, 'csrf' => $csrf, 'resources' => $empire->state->resources,
    'holdings' => $holdings, 'rates' => $rates, 'now' => $now, 'back' => $paths->url('/empire/bank')], null) ?>
<?= $ui->place('bank') ?>
