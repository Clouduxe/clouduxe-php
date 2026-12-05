<?php

declare(strict_types=1);

// The default transport over a real socket, against test/sdk-php/mock.mjs (the Node driver's local mock of the API on
// 127.0.0.1; never a live call): the exact headers on the wire, a redirect not followed, a hung answer timed out, a
// dropped connection, an edge page, Retry-After, https only unless the base URL is localhost, and the pinned options.

use Clouduxe\Clouduxe;
use Clouduxe\CurlTransport;
use Clouduxe\Exception\ApiError;
use Clouduxe\Exception\ConnectionError;
use Clouduxe\HttpRequest;
use Clouduxe\Internal\ApiKey;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeClock;
use Clouduxe\Tests\Support;
use Clouduxe\TransportFailure;

$client = static fn (string $base, array $o = [], ?FakeClock $c = null): Clouduxe => new Clouduxe($o + ['apiKey' => Support::KEY, 'baseUrl' => $base], $c ?? new FakeClock());
$names = static function (\stdClass $headers): array {
    $k = array_keys(get_object_vars($headers));
    sort($k);
    return $k;
};

return [
    'on the wire: a read sends only the API headers (plus Host); a keyed write adds its body headers and key' => static function () use ($client, $names): void {
        $base = Support::scenario('api');
        $cx = $client($base);
        $cx->account->get();
        $cx->services->power('svc_1', ['action' => 'restart']);
        $rec = Support::recorded($base);
        Assert::same(2, count($rec));
        Assert::same(['accept', 'authorization', 'clouduxe-version', 'host', 'user-agent'], $names($rec[0]->headers));
        Assert::same('GET', $rec[0]->method);
        Assert::same('/v1/account', $rec[0]->path);
        Assert::same('Bearer ' . Support::KEY, $rec[0]->headers->authorization);
        Assert::same('clouduxe-php/' . Clouduxe::VERSION, $rec[0]->headers->{'user-agent'});
        Assert::same(['accept', 'authorization', 'clouduxe-version', 'content-length', 'content-type', 'host', 'idempotency-key', 'user-agent'], $names($rec[1]->headers));
        Assert::same('POST', $rec[1]->method);
        Assert::same('/v1/services/svc_1/power', $rec[1]->path);
        Assert::same('{"action":"restart"}', $rec[1]->body);
    },

    'a redirect is never followed: ApiError, one request' => static function () use ($client): void {
        $base = Support::scenario('redirect');
        $e = Assert::throws(static fn () => $client($base)->account->get(), ApiError::class, '/redirects are never followed/');
        Assert::same(302, $e->status);
        Assert::same(1, count(Support::recorded($base)));
    },

    'a hung answer times out at the attempt\'s timeout: ConnectionError, timedOut' => static function () use ($client): void {
        $base = Support::scenario('hang');
        $start = microtime(true);
        $e = Assert::throws(static fn () => $client($base, ['timeout' => 1, 'maxRetries' => 0])->account->get(), ConnectionError::class, '/timed out after 1 s/');
        Assert::same(true, $e->timedOut);
        Assert::true(microtime(true) - $start < 8, 'the timeout held');
    },

    'a dropped connection is ConnectionError; a read is retried past one' => static function () use ($client): void {
        $base = Support::scenario('destroy');
        $e = Assert::throws(static fn () => $client($base, ['maxRetries' => 0])->account->get(), ConnectionError::class, '/no answer/');
        Assert::same(false, $e->timedOut);
        $base = Support::scenario('flaky');
        $clock = new FakeClock();
        $client($base, [], $clock)->account->get();
        Assert::same(2, count(Support::recorded($base)));
        Assert::same(1, count($clock->sleeps));
    },

    'an edge page (520, HTML) is ApiError with the X-Request-Id, and retried' => static function () use ($client): void {
        $base = Support::scenario('edge');
        $e = Assert::throws(static fn () => $client($base, ['maxRetries' => 0])->account->get(), ApiError::class);
        Assert::same(520, $e->status);
        Assert::same(null, $e->errorCode);
        Assert::same('req_edge', $e->requestId);
        $base = Support::scenario('edge');
        $client($base)->account->get();
        Assert::same(2, count(Support::recorded($base)));
    },

    'Retry-After read from the wire' => static function () use ($client): void {
        $base = Support::scenario('retryafter');
        $clock = new FakeClock();
        $client($base, [], $clock)->account->get();
        Assert::same([2.0], $clock->sleeps);
        Assert::same(2, count(Support::recorded($base)));
    },

    'an empty metadata map goes over the wire as {}' => static function () use ($client): void {
        $base = Support::scenario('api');
        $client($base)->services->update('svc_1', ['metadata' => []]);
        Assert::same('{"metadata":{}}', Support::recorded($base)[0]->body);
    },

    'curl speaks https only unless the request allows http (a localhost base URL)' => static function (): void {
        $base = Support::scenario('api');
        $req = static fn (bool $http): HttpRequest => new HttpRequest('GET', $base . '/account', new ApiKey(Support::KEY), ['Accept: application/json'], null, 5.0, $http);
        Assert::throws(static fn () => (new CurlTransport())->send($req(false)), TransportFailure::class);
        Assert::same(0, count(Support::recorded($base)));
        Assert::same(200, (new CurlTransport())->send($req(true))->status);
        Assert::same(1, count(Support::recorded($base)));
    },

    'the pinned curl options: no redirects, https only, TLS verified, the timeouts, Expect suppressed' => static function (): void {
        $o = CurlTransport::options(new HttpRequest('POST', 'https://api.example.test/v1/x', new ApiKey(Support::KEY), ['Accept: application/json'], '{}', 30.0, false));
        Assert::same(false, $o[CURLOPT_FOLLOWLOCATION]);
        Assert::same(0, $o[CURLOPT_MAXREDIRS]);
        Assert::same(CURLPROTO_HTTPS, $o[CURLOPT_PROTOCOLS]);
        Assert::same(CURLPROTO_HTTPS, $o[CURLOPT_REDIR_PROTOCOLS]);
        Assert::same(true, $o[CURLOPT_SSL_VERIFYPEER]);
        Assert::same(2, $o[CURLOPT_SSL_VERIFYHOST]);
        Assert::same(30000, $o[CURLOPT_TIMEOUT_MS]);
        Assert::same(10000, $o[CURLOPT_CONNECTTIMEOUT_MS]);
        Assert::same(['Authorization: Bearer ' . Support::KEY, 'Accept: application/json', 'Expect:'], $o[CURLOPT_HTTPHEADER]);
        Assert::same('{}', $o[CURLOPT_POSTFIELDS]);
        Assert::same('POST', $o[CURLOPT_CUSTOMREQUEST]);
        $o = CurlTransport::options(new HttpRequest('GET', 'http://localhost/v1/x', new ApiKey(Support::KEY), [], null, 2.5, true));
        Assert::same(CURLPROTO_HTTPS | CURLPROTO_HTTP, $o[CURLOPT_PROTOCOLS]);
        Assert::same(2500, $o[CURLOPT_CONNECTTIMEOUT_MS]);
        Assert::true(!isset($o[CURLOPT_POSTFIELDS]), 'no body');
    },

    'curl\'s local setup failures are LogicException, never TransportFailure (a source pin: neither can be forced here; review N3)' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/CurlTransport.php');
        Assert::same(1, substr_count($src, 'new TransportFailure('), 'only curl_exec\'s failure is a TransportFailure');
        Assert::true(preg_match('/if \(\$ch === false\) \{\s*throw new \\\\LogicException\(/', $src) === 1, 'curl_init failing is a LogicException');
        Assert::true(preg_match('/if \(!curl_setopt_array\(\$ch, \$options\)\) \{\s*throw new \\\\LogicException\(/', $src) === 1, 'curl_setopt_array refusing is a LogicException');
    },

    'a header line with a line break or a NUL never reaches curl' => static function (): void {
        foreach (["X: a\r\nY: b", "X: a\nY", "X: a\0"] as $bad) {
            Assert::throws(static fn () => CurlTransport::options(new HttpRequest('GET', 'https://x.test/v1', new ApiKey(Support::KEY), [$bad], null, 1.0, false)), \InvalidArgumentException::class, '/line break or a NUL/');
        }
        Assert::throws(static fn () => CurlTransport::options(new HttpRequest('GET', 'https://x.test/v1', new ApiKey("k\r\nX-Evil: 1"), [], null, 1.0, false)), \InvalidArgumentException::class, '/line break or a NUL/');
    },
];
