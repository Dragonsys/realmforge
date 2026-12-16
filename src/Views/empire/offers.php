<?php
/**
 * The offers (shared feature `offers`): its own page, like the bank. The panel itself is the shared view
 * shared/offers/panel, which a family or ruleset may override.
 *
 * @var \RealmForge\Engine\Empire $empire @var \RealmForge\Shared\Offers\OffersService $offers
 * @var list<array<string,mixed>> $open @var int $now @var \RealmForge\Core\Csrf $csrf @var \RealmForge\Core\Lang $lang
 */
?>
<h1><?= e($lang->page('offers')) ?></h1>
<?php include dirname(__DIR__) . '/partials/empire_tabs.php'; ?>
<?= $this->render('shared/offers/panel', ['open' => $open, 'lang' => $lang, 'csrf' => $csrf, 'resources' => $empire->state->resources,
    'now' => $now], null) ?>
<?= $ui->place('offers') ?>
