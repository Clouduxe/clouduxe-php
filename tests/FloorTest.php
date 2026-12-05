<?php

declare(strict_types=1);

// The PHP 8.2 floor (rulings-b3 2026-11-10 21:1x Q2): the runner has 8.3 only, so the package's source is held to
// 8.2 by its tokens until P11.22's matrix runs each version. Partial by nature; test/sdk-php/text.test.mjs holds a
// text scan of the same list.

use Clouduxe\Tests\Assert;

/** @return list<string> every src file */
$sources = static function (): array {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() === 'php') {
            $out[] = $f->getPathname();
        }
    }
    sort($out);
    return $out;
};
/** @return list<string> what in a source is newer than PHP 8.2 */
$newer = static function (string $code): array {
    $functions = ['json_validate', 'mb_str_pad', 'str_increment', 'str_decrement', 'array_find', 'array_find_key', 'array_any', 'array_all', 'mb_trim', 'mb_ltrim', 'mb_rtrim', 'mb_ucfirst', 'mb_lcfirst', 'bcround', 'http_get_last_response_headers'];
    $attributes = ['override', 'deprecated'];
    $found = [];
    $tokens = array_values(array_filter(token_get_all($code), static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $t) {
        if (!is_array($t)) {
            continue;
        }
        $text = strtolower(ltrim($t[1], '\\'));
        $next = $tokens[$i + 1] ?? null;
        if (in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) && in_array($text, $functions, true) && $next === '(') {
            $found[] = $text . '()';
        }
        if ($t[0] === T_ATTRIBUTE) {
            $name = $tokens[$i + 1] ?? null;
            if (is_array($name) && in_array(strtolower(ltrim($name[1], '\\')), $attributes, true)) {
                $found[] = '#[' . ltrim($name[1], '\\') . ']';
            }
        }
        // A typed class constant (8.3): const, a type, a name, then =.
        if ($t[0] === T_CONST) {
            $a = $tokens[$i + 1] ?? null;
            $b = $tokens[$i + 2] ?? null;
            if (is_array($a) && is_array($b) && $b[0] === T_STRING && ($tokens[$i + 3] ?? null) === '=') {
                $found[] = 'a typed constant ' . $b[1];
            }
        }
        // A dynamic class constant fetch (8.3): Foo::{$name}.
        if ($t[0] === T_DOUBLE_COLON && ($tokens[$i + 1] ?? null) === '{') {
            $found[] = 'Foo::{$x}';
        }
    }
    return $found;
};

return [
    'the token scan finds each newer construct in a planted file' => static function () use ($newer): void {
        Assert::same(['json_validate()'], $newer('<?php json_validate($x);'));
        Assert::same(['#[Override]'], $newer('<?php class A { #[\\Override] public function f(): void {} }'));
        Assert::same(['a typed constant X'], $newer('<?php class A { public const string X = "x"; }'));
        Assert::same(['Foo::{$x}'], $newer('<?php Foo::{$x};'));
        Assert::same(['array_find()'], $newer('<?php array_find([], fn () => true);'));
        Assert::same([], $newer('<?php class A { public const X = 1; } readonly class B {} $x = (new A())::X;'));
    },

    'nothing in src is newer than PHP 8.2' => static function () use ($sources, $newer): void {
        $files = $sources();
        Assert::true(count($files) > 130, 'src files: ' . count($files));
        foreach ($files as $f) {
            Assert::same([], $newer((string) file_get_contents($f)), basename($f));
        }
    },

    'the runner\'s PHP is at least the floor' => static function (): void {
        Assert::true(PHP_VERSION_ID >= 80200, PHP_VERSION);
    },
];
