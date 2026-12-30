<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;

/**
 * The list of empires an attack form leaves out is a partial that the war page includes, and an include shares the page's
 * variables. Its loop once used `$s`, the war page's name for the empire's state, so the page's Books list read a skipped row
 * instead and stopped with "Attempt to read property "race" on array" (#373). The partial keeps its own names.
 */
final class SkippedPartialTest extends TestCase
{
    public function testTheSkippedListLeavesTheIncludingPagesVariablesAlone(): void
    {
        $page = (static function (): array {
            $lang = new Lang('test');
            $s = 'the empire state';
            $skipped = [['name' => 'Ann', 'reason' => 'under protection'], ['name' => 'Bob', 'reason' => 'too small']];
            ob_start();
            include dirname(__DIR__, 2) . '/src/Views/partials/skipped.php';
            return [ob_get_clean(), $s];
        })();
        $this->assertContains('<strong>Bob:</strong> too small', $page[0], 'the list still shows every skipped empire');
        $this->assertSame('the empire state', $page[1], "the page's own \$s is still the empire's state");
    }
}
