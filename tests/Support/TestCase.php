<?php

declare(strict_types=1);

namespace Icafe\Tests\Support;

/**
 * 极简断言/用例框架，零依赖。
 */
final class TestCase
{
    public int $passed = 0;
    public int $failed = 0;

    /** @var list<string> */
    public array $failures = [];

    public function run(string $name, callable $test): void
    {
        try {
            $test($this);
            ++$this->passed;
            echo "  PASS  {$name}\n";
        } catch (\Throwable $e) {
            ++$this->failed;
            $this->failures[] = $name . ' :: ' . $e->getMessage();
            echo "  FAIL  {$name} -> {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}\n";
        }
    }

    public function assertTrue(mixed $value, string $message = 'expected true'): void
    {
        if ($value !== true) {
            throw new \AssertionError($message . ' (got ' . var_export($value, true) . ')');
        }
    }

    public function assertFalse(mixed $value, string $message = 'expected false'): void
    {
        if ($value !== false) {
            throw new \AssertionError($message . ' (got ' . var_export($value, true) . ')');
        }
    }

    public function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \AssertionError(
                ($message !== '' ? $message . ' — ' : '')
                . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true),
            );
        }
    }

    public function assertNull(mixed $value, string $message = 'expected null'): void
    {
        if ($value !== null) {
            throw new \AssertionError($message . ' (got ' . var_export($value, true) . ')');
        }
    }

    public function assertThrows(string $exceptionClass, callable $fn, string $message = ''): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!($e instanceof $exceptionClass)) {
                throw new \AssertionError(
                    ($message !== '' ? $message . ' — ' : '')
                    . "expected {$exceptionClass}, got " . $e::class,
                );
            }

            return $e;
        }

        throw new \AssertionError(
            ($message !== '' ? $message . ' — ' : '') . "expected {$exceptionClass}, nothing was thrown",
        );
    }
}
