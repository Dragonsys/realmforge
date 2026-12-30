<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\EngineRange;
use RealmForge\Version;

/**
 * The `engine` range of a ruleset.json or module.json (EngineRange): Composer-style caret ranges, up to eight joined by "||",
 * and the words used when a range is malformed or does not take this engine.
 */
final class EngineRangeTest extends TestCase
{
    public function testTheProblemNamesAMalformedRangeAndOneThatDoesNotFit(): void
    {
        $this->assertNull(EngineRange::problem('^0.7', '0.7.0-dev'));
        $this->assertNull(EngineRange::problem('^0.6 || ^0.7', '0.7.3'));
        $this->assertSame('it needs engine ^0.6, and this engine is 0.7.0', EngineRange::problem('^0.6', '0.7.0'));
        foreach (['>=0.7', '0.7', '', '^0.7 ||', 7, null, true, ['^0.7']] as $bad) {
            $this->assertSame('engine must be a version range such as ^0.7, or up to 8 of them joined by ||', EngineRange::problem($bad, '0.7.0'),
                json_encode($bad));
        }
        $this->assertNull(EngineRange::problem('^' . preg_replace('/^(\d+\.\d+).*/', '$1', Version::VERSION)), 'the running engine takes its own minor');
    }
}
