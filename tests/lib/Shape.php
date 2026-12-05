<?php

declare(strict_types=1);

namespace Clouduxe\Tests;

/**
 * The PHP counterpart of TypeScript's `satisfies` (P11.19 Q4): a decoded example checked against a generated shape
 * (see ClouduxeObject). Strict, as the contract is: a missing required field, a wrong const, a wrong JSON type, a null
 * where none is allowed and a field the contract does not name are each a problem. Enums are open, so not checked.
 */
final class Shape
{
    /**
     * @param array<int, mixed> $shape
     * @return list<string> the problems, each with its path
     */
    public static function check(mixed $v, array $shape, string $at = '$'): array
    {
        switch ($shape[0]) {
            case 'any':
                return [];
            case 'scalar':
                return in_array(self::jsonType($v), $shape[1], true) || ($v !== null && is_int($v) && in_array('number', $shape[1], true)) ? [] : [$at . ': a ' . self::jsonType($v) . ', not ' . implode(' or ', $shape[1])];
            case 'const':
                return $v === $shape[1] ? [] : [$at . ': not the const ' . $shape[1]];
            case 'model':
                if ($v === null) {
                    return $shape[2] ? [] : [$at . ': null'];
                }
                return self::object($v, $shape[1]::PROPERTIES, $shape[1]::EXTRA, $at);
            case 'list':
                if ($v === null) {
                    return $shape[2] ? [] : [$at . ': null'];
                }
                if (!is_array($v) || !array_is_list($v)) {
                    return [$at . ': not a list'];
                }
                $out = [];
                foreach ($v as $i => $x) {
                    array_push($out, ...self::check($x, $shape[1], $at . '[' . $i . ']'));
                }
                return $out;
            case 'map':
                if ($v === null) {
                    return $shape[2] ? [] : [$at . ': null'];
                }
                return self::object($v, [], $shape[1], $at);
            case 'object':
                if ($v === null) {
                    return $shape[2] ? [] : [$at . ': null'];
                }
                return self::object($v, $shape[1], $shape[3], $at);
            case 'union':
                if ($v === null) {
                    return $shape[3] ? [] : [$at . ': null'];
                }
                if (!$v instanceof \stdClass) {
                    return [$at . ': not an object'];
                }
                $tag = $v->{$shape[1]} ?? null;
                if (!is_string($tag) || !isset($shape[2][$tag])) {
                    return [$at . ': no known ' . $shape[1]];
                }
                return self::check($v, ['model', $shape[2][$tag], false], $at);
            case 'oneOf':
                foreach ($shape[1] as $branch) {
                    if (self::check($v, $branch, $at) === []) {
                        return [];
                    }
                }
                return [$at . ': no oneOf branch fits'];
        }
        return [$at . ': an unknown shape ' . (string) $shape[0]];
    }

    /**
     * @param array<string, array{0: bool, 1: array<int, mixed>}> $props
     * @param array<int, mixed>|null $extra
     * @return list<string>
     */
    private static function object(mixed $v, array $props, ?array $extra, string $at): array
    {
        if (!$v instanceof \stdClass) {
            return [$at . ': not an object'];
        }
        $out = [];
        $fields = get_object_vars($v);
        foreach ($props as $name => [$required, $shape]) {
            if (!array_key_exists($name, $fields)) {
                if ($required) {
                    $out[] = $at . '.' . $name . ': missing';
                }
                continue;
            }
            array_push($out, ...self::check($fields[$name], $shape, $at . '.' . $name));
        }
        foreach ($fields as $name => $x) {
            if (isset($props[(string) $name])) {
                continue;
            }
            if ($extra === null) {
                $out[] = $at . '.' . $name . ': a field the contract does not name';
            } else {
                array_push($out, ...self::check($x, $extra, $at . '.' . $name));
            }
        }
        return $out;
    }

    private static function jsonType(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            is_string($v) => 'string',
            is_int($v) => 'integer',
            is_float($v) => 'number',
            is_bool($v) => 'boolean',
            is_array($v) => 'array',
            default => 'object',
        };
    }
}
