<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GameError;
use RealmForge\Saga\PlaceService;

require_once __DIR__ . '/SagaGameCase.php';

/**
 * Moving between the menu places of a Saga game (docs/SAGA_PLAN.md): a place is reached by a link from the one the character stands
 * in, it must admit the character (the living, the dead or both) and it costs the budgets the ruleset gives it. Every refusal leaves
 * the character where it was, with what it had.
 */
final class SagaPlaceTest extends SagaGameCase
{
    private function refused(callable $do, string $key): GameError
    {
        $e = $this->assertThrows(GameError::class, $do);
        $this->assertSame($key, $e->key);
        return $e;
    }

    public function testThePlaceRulesAreWhoMayEnter(): void
    {
        $this->assertTrue(PlaceService::admits('both', true));
        $this->assertTrue(PlaceService::admits('both', false));
        $this->assertTrue(PlaceService::admits('living', true));
        $this->assertFalse(PlaceService::admits('living', false));
        $this->assertTrue(PlaceService::admits('dead', false));
        $this->assertFalse(PlaceService::admits('dead', true));
    }

    public function testAPlaceListsItsExitsWithWhatTheyCostAndWhoMayGo(): void
    {
        $c = $this->hero();
        $here = $this->game->places->around($c->state);
        $this->assertSame('camp', $here['place']);
        $this->assertSame(['shop', 'rest', 'bank'], $here['actions']);
        $this->assertSame([
            ['place' => 'thicket', 'cost' => ['moves' => 1], 'may' => true, 'why' => null],
            ['place' => 'shrine', 'cost' => [], 'may' => false, 'why' => 'dead_only'],
        ], $here['exits']);
        $broke = $this->set($c, ['budgets' => ['fights' => 11, 'moves' => 0]]);
        $this->assertSame('budget', $this->game->places->around($broke->state)['exits'][0]['why'], 'a walk it cannot pay for is shown, and not allowed');
    }

    public function testAWalkSpendsTheMovesItCosts(): void
    {
        $c = $this->hero();
        $out = $this->game->places->move($c->id, 'thicket');
        $this->assertSame(['place' => 'thicket', 'spent' => ['moves' => 1]], $out);
        $s = $this->reload($c);
        $this->assertSame('thicket', $s->state->place);
        $this->assertSame(19, $s->state->budgets['moves']);
        $this->assertSame(11, $s->state->budgets['fights'], 'the fights are not touched');
        $this->assertTrue($s->actedAt !== null, 'walking counts as playing');
        $this->game->places->move($c->id, 'barrow');
        $this->assertSame(17, $this->reload($c)->state->budgets['moves'], 'the barrow costs two');
        $this->game->places->move($c->id, 'thicket');
        $this->game->places->move($c->id, 'camp');
        $this->assertSame(16, $this->reload($c)->state->budgets['moves'], 'only the thicket again; the camp is free');
        $this->assertSame('camp', $this->reload($c)->state->place);
    }

    public function testOnlyLinkedPlacesCanBeWalkedTo(): void
    {
        $c = $this->hero();
        $this->refused(fn() => $this->game->places->move($c->id, 'barrow'), 'no_path');
        $this->refused(fn() => $this->game->places->move($c->id, 'nowhere'), 'no_path');
        $this->refused(fn() => $this->game->places->move($c->id, 'camp'), 'no_path');
        $this->assertSame('camp', $this->reload($c)->state->place);
        $this->assertSame(20, $this->reload($c)->state->budgets['moves']);
    }

    public function testTheLivingAndTheDeadHavePlacesOfTheirOwn(): void
    {
        $c = $this->hero();
        $this->refused(fn() => $this->game->places->move($c->id, 'shrine'), 'place_dead_only');
        $this->game->characters->defeat($c->id);
        $dead = $this->reload($c);
        $this->assertSame('shrine', $dead->state->place);
        $this->refused(fn() => $this->game->places->move($c->id, 'camp'), 'place_living_only');
        $here = $this->game->places->around($dead->state);
        $this->assertSame('living_only', $here['exits'][0]['why']);
        $this->assertSame('dead', $here['for']);
    }

    public function testAPlaceForBothAdmitsTheDeadAndTheFallenAreMovedThere(): void
    {
        $c = $this->hero();
        $this->game->places->move($c->id, 'thicket');
        $this->game->places->move($c->id, 'barrow');
        $this->assertSame('barrow', $this->game->characters->defeat($c->id)->state->place, 'the barrow admits the dead, so they stay where they fell');
        $other = $this->hero('Other', 'scout', 'marsh');
        $this->game->places->move($other->id, 'thicket');
        $this->assertSame('shrine', $this->game->characters->defeat($other->id)->state->place, 'one that fell where the dead may not go is taken to the shrine');
        $this->refused(fn() => $this->game->places->move($other->id, 'camp'), 'place_living_only');
    }

    public function testAWalkNeedsTheMovesAndTakesNothingWhenItCannotBePaid(): void
    {
        $c = $this->hero();
        $this->set($c, ['budgets' => ['fights' => 11, 'moves' => 0]]);
        $e = $this->refused(fn() => $this->game->places->move($c->id, 'thicket'), 'not_enough_budget');
        $this->assertSame(['budget' => 'moves', 'need' => 1, 'have' => 0], $e->params);
        $this->assertSame('camp', $this->reload($c)->state->place);
        $this->set($c, ['budgets' => ['fights' => 11, 'moves' => 1]]);
        $this->game->places->move($c->id, 'thicket');
        $this->assertSame(0, $this->reload($c)->state->budgets['moves']);
        $this->refused(fn() => $this->game->places->move($c->id, 'barrow'), 'not_enough_budget');
    }

    public function testNoOneWalksOnceTheRoundIsOver(): void
    {
        $c = $this->hero();
        $this->db()->execute("UPDATE rounds SET status = 'ended' WHERE round_id = :r", ['r' => $this->round]);
        $this->refused(fn() => $this->game->places->move($c->id, 'thicket'), 'round_closed');
        $this->refused(fn() => $this->game->places->move($c->id + 50, 'thicket'), 'no_character');
    }
}
