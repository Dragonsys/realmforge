<?php

declare(strict_types=1);

/** Escape a value for HTML text or a quoted attribute. Every template uses it for every value it prints. */
function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
