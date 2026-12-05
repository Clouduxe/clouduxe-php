<?php

declare(strict_types=1);

namespace Clouduxe\Tests;

final class Assert
{
    public static function same(mixed $expected, mixed $actual, string $what = ''): void
    {
        if ($expected !== $actual) {
            throw new \AssertionError(($what === '' ? '' : $what . ': ') . 'expected ' . self::show($expected) . ', got ' . self::show($actual));
        }
    }

    public static function true(bool $condition, string $what): void
    {
        if (!$condition) {
            throw new \AssertionError($what);
        }
    }

    public static function contains(string $haystack, string $needle, string $what = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new \AssertionError(($what === '' ? '' : $what . ': ') . self::show($needle) . ' not in ' . self::show(substr($haystack, 0, 300)));
        }
    }

    public static function notContains(string $haystack, string $needle, string $what): void
    {
        if (str_contains($haystack, $needle)) {
            throw new \AssertionError($what . ': ' . self::show($needle) . ' was found');
        }
    }

    /**
     * Runs $fn and answers what it threw, which must be a $class whose message matches $pattern.
     *
     * @template E of \Throwable
     * @param class-string<E> $class
     * @return E
     */
    public static function throws(callable $fn, string $class, ?string $pattern = null): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!$e instanceof $class) {
                throw new \AssertionError('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
            }
            if ($pattern !== null && preg_match($pattern, $e->getMessage()) !== 1) {
                throw new \AssertionError('the message ' . self::show($e->getMessage()) . ' does not match ' . $pattern);
            }
            return $e;
        }
        throw new \AssertionError('expected ' . $class . ', nothing was thrown');
    }

    private static function show(mixed $v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return is_string($s) ? $s : get_debug_type($v);
    }
}
