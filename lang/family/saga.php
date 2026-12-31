<?php

declare(strict_types=1);

/**
 * Term fallbacks of the Saga family (see the top of src/Core/Lang.php): term key => the key it reads as when the ruleset's own lang file
 * does not set it. The core's pages (the front page's button, the Rankings table) speak of an "empire"; a Saga game has characters, so
 * there they say whatever the ruleset calls one. A ruleset that sets `term.empire` itself keeps its own word.
 */
return [
    'term.empire' => 'term.character',
    'term.empires' => 'term.characters',
];
