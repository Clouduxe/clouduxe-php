<?php

declare(strict_types=1);

namespace Clouduxe\Tests;

use Clouduxe\Clouduxe;
use Clouduxe\HttpRequest;

final class Support
{
    public const KEY = 'cxk_test_SECRETkey0123456789';

    /** A client on a fake transport and a fake clock (no network, no real sleep). */
    public static function client(FakeTransport $t, ?FakeClock $clock = null, array $options = []): Clouduxe
    {
        return new Clouduxe($options + ['apiKey' => self::KEY, 'transport' => $t], $clock ?? new FakeClock());
    }

    /** The contract's examples, decoded as the SDK decodes an answer (objects as stdClass). */
    public static function examples(): \stdClass
    {
        static $ex = null;
        $ex ??= json_decode((string) file_get_contents(__DIR__ . '/../fixtures/examples.gen.json'), false, 512, JSON_THROW_ON_ERROR);
        return $ex;
    }

    /** A deep copy of a decoded example, so a test can change it. */
    public static function copy(mixed $v): mixed
    {
        return json_decode((string) json_encode($v), false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> a request's header lines by lower-case name */
    public static function headers(HttpRequest $r): array
    {
        $out = [];
        foreach ($r->headerLines() as $line) {
            $i = strpos($line, ':');
            $out[strtolower(substr($line, 0, (int) $i))] = trim(substr($line, (int) $i + 1));
        }
        return $out;
    }

    /** The local mock of the API (test/sdk-php/mock.mjs), started by the Node driver. */
    public static function mockUrl(): string
    {
        $u = getenv('CX_MOCK_URL');
        if (!is_string($u) || $u === '') {
            throw new \RuntimeException('CX_MOCK_URL is not set: run the PHP tests through test/sdk-php/php.test.mjs');
        }
        return $u;
    }

    /** A base URL for one mock scenario, unique to the calling test. */
    public static function scenario(string $kind): string
    {
        static $n = 0;
        $n++;
        return self::mockUrl() . '/s/' . $kind . '.' . getmypid() . '-' . $n . '/v1';
    }

    /**
     * What the mock recorded for a scenario's base URL.
     *
     * @return list<\stdClass> each {method, path, query, headers, body}
     */
    public static function recorded(string $base): array
    {
        $id = explode('/', substr($base, strlen(self::mockUrl() . '/s/')))[0];
        $ch = curl_init(self::mockUrl() . '/record/' . $id);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $body = curl_exec($ch);
        if (!is_string($body)) {
            throw new \RuntimeException('the mock did not answer its record');
        }
        return json_decode($body, false, 512, JSON_THROW_ON_ERROR);
    }
}
