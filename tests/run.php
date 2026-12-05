<?php

declare(strict_types=1);

// The PHP SDK's tests, with no dependency (PHPUnit would need Composer's registry). Each tests/*Test.php answers an
// array of test name => closure. One line per test: "ok <file> :: <name>" or "not ok <file> :: <name> :: <message>",
// then "summary <passed> <failed>". Any warning, notice or deprecation fails the test that raised it.
// test/sdk-php/php.test.mjs runs this on the runner, with CX_MOCK_URL set to its local mock of the API.
//   php sdks/php/tests/run.php [FileTest]
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $no, $file, $line);
});
require __DIR__ . '/bootstrap.php';

$only = $argv[1] ?? null;
$files = glob(__DIR__ . '/*Test.php');
sort($files);
$passed = 0;
$failed = 0;
foreach ($files as $file) {
    $base = basename($file, '.php');
    if ($only !== null && $only !== $base) {
        continue;
    }
    $tests = require $file;
    foreach ($tests as $name => $fn) {
        try {
            $fn();
            echo 'ok ' . $base . ' :: ' . $name . "\n";
            $passed++;
        } catch (Throwable $e) {
            $where = basename($e->getFile()) . ':' . $e->getLine();
            echo 'not ok ' . $base . ' :: ' . $name . ' :: ' . str_replace(["\r", "\n"], ' ', get_class($e) . ': ' . $e->getMessage() . ' at ' . $where) . "\n";
            $failed++;
        }
    }
}
echo 'summary ' . $passed . ' ' . $failed . "\n";
exit($failed === 0 ? 0 : 1);
