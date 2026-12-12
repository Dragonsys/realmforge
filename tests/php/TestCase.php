<?php

declare(strict_types=1);

namespace RealmForge\Tests;

/** Tiny dependency-free test base class, with the PHPUnit assertion names (no PHPUnit required). */
abstract class TestCase
{
    public int $assertions = 0;

    /** Override to skip the whole class with a reason. */
    public function skipReason(): ?string
    {
        return null;
    }

    public function setUp(): void {}

    public function tearDown(): void {}

    public static function setUpBeforeClass(): void {}

    public static function tearDownAfterClass(): void {}

    protected function assertTrue(mixed $v, string $msg = ''): void
    {
        $this->assertions++;
        if ($v !== true) {
            throw new AssertionFailed($msg ?: 'Expected true, got ' . var_export($v, true));
        }
    }

    protected function assertFalse(mixed $v, string $msg = ''): void
    {
        $this->assertions++;
        if ($v !== false) {
            throw new AssertionFailed($msg ?: 'Expected false, got ' . var_export($v, true));
        }
    }

    protected function assertNull(mixed $v, string $msg = ''): void
    {
        $this->assertTrue($v === null, $msg ?: 'Expected null, got ' . var_export($v, true));
    }

    protected function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new AssertionFailed(($msg ? "$msg: " : '') . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    protected function assertContains(string $needle, string $haystack, string $msg = ''): void
    {
        $this->assertions++;
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(($msg ? "$msg: " : '') . "Expected to find '$needle' in '" . mb_substr($haystack, 0, 600) . "'");
        }
    }

    protected function assertNotContains(string $needle, string $haystack, string $msg = ''): void
    {
        $this->assertions++;
        if (str_contains($haystack, $needle)) {
            throw new AssertionFailed(($msg ? "$msg: " : '') . "Did not expect '$needle' in '" . mb_substr($haystack, 0, 600) . "'");
        }
    }

    protected function assertCount(int $n, array $a, string $msg = ''): void
    {
        $this->assertSame($n, count($a), $msg ?: 'count');
    }

    /** @param callable(): mixed $fn */
    protected function assertThrows(string $class, callable $fn, string $msg = ''): \Throwable
    {
        $this->assertions++;
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $class) {
                return $e;
            }
            throw new AssertionFailed(($msg ? "$msg: " : '') . "Expected $class, got " . get_class($e) . ': ' . $e->getMessage());
        }
        throw new AssertionFailed(($msg ? "$msg: " : '') . "Expected $class, nothing was thrown");
    }
}

class AssertionFailed extends \Exception {}
