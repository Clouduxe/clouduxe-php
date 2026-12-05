<?php

declare(strict_types=1);

// The client's surface and its security rules (rulings-b3 2026-11-10 18:5x, the TypeScript review's rules in PHP):
// exact headers and no telemetry; the version pin; CLOUDUXE_API_KEY; header-safe keys refused without echo (and never
// in a trace, a dump or a serialized string); https only (http for localhost) with no credentials in the base URL;
// finite options; path traversal refused twice over; the query and the body as the API reads them.

use Clouduxe\Clouduxe;
use Clouduxe\Exception\ApiError;
use Clouduxe\Generated\Meta;
use Clouduxe\HttpRequest;
use Clouduxe\HttpResponse;
use Clouduxe\Internal\Requester;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeTransport;
use Clouduxe\Tests\Support;

$ok = static fn (string $sdk): \Closure => static fn (): HttpResponse => FakeTransport::json(200, Support::examples()->responses->{$sdk}->value);
$powerBody = ['action' => 'restart'];
$noEnv = static function (): void {
    putenv('CLOUDUXE_API_KEY');
};
/** Every place a key could leak from an exception: its string, its trace as text and as data. */
$leaks = static function (\Throwable $e, string $secret): void {
    $where = ['string' => (string) $e, 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString(), 'trace args' => print_r($e->getTrace(), true)];
    $p = $e->getPrevious();
    if ($p !== null) {
        $where['previous'] = (string) $p;
    }
    foreach ($where as $what => $text) {
        Assert::notContains($text, $secret, $what);
    }
};

return [
    'a read sends exactly Authorization, Clouduxe-Version, User-Agent and Accept: no telemetry' => static function () use ($ok): void {
        $t = new FakeTransport($ok('account.get'));
        Support::client($t)->account->get();
        $h = Support::headers($t->requests[0]);
        Assert::same(['authorization', 'clouduxe-version', 'user-agent', 'accept'], array_keys($h));
        Assert::same('Bearer ' . Support::KEY, $h['authorization']);
        Assert::same(Meta::API_VERSION, $h['clouduxe-version']);
        Assert::same('clouduxe-php/' . Clouduxe::VERSION, $h['user-agent']);
        Assert::same('application/json', $h['accept']);
        Assert::same('GET', $t->requests[0]->method);
        Assert::same(Meta::BASE_URL . '/account', $t->requests[0]->url);
        Assert::same(null, $t->requests[0]->body);
    },

    'a keyed write adds Content-Type and an Idempotency-Key (a v4 UUID); orders.preview, unkeyed, gets none' => static function () use ($ok, $powerBody): void {
        $t = new FakeTransport($ok('services.power'));
        Support::client($t)->services->power('svc_1', $powerBody);
        $h = Support::headers($t->requests[0]);
        Assert::same(['authorization', 'clouduxe-version', 'user-agent', 'accept', 'content-type', 'idempotency-key'], array_keys($h));
        Assert::same('application/json', $h['content-type']);
        Assert::true(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $h['idempotency-key']) === 1, 'a v4 UUID: ' . $h['idempotency-key']);
        Assert::same('{"action":"restart"}', $t->requests[0]->body);
        Assert::same(Meta::BASE_URL . '/services/svc_1/power', $t->requests[0]->url);
        $t = new FakeTransport($ok('orders.preview'));
        Support::client($t)->orders->preview(Support::copy(Support::examples()->requests->{'orders.preview'}->value));
        Assert::true(!isset(Support::headers($t->requests[0])['idempotency-key']), 'orders.preview has no key');
    },

    'the caller\'s idempotencyKey is sent as it is; a key a header cannot carry is refused before any request' => static function () use ($ok, $powerBody): void {
        $t = new FakeTransport($ok('services.power'));
        Support::client($t)->services->power('svc_1', $powerBody, ['idempotencyKey' => 'my-key-1']);
        Assert::same('my-key-1', Support::headers($t->requests[0])['idempotency-key']);
        foreach (["bad\nkey", 'bad key', '', "bad\rkey"] as $bad) {
            Assert::throws(static fn () => Support::client($t)->services->power('svc_1', $powerBody, ['idempotencyKey' => $bad]), \InvalidArgumentException::class, '/idempotencyKey must be printable ASCII/');
        }
        Assert::same(1, count($t->requests));
        Assert::throws(static fn () => Support::client($t)->account->get(['idempotencyKey' => 'k']), \InvalidArgumentException::class, '/account\.get takes no option idempotencyKey/');
    },

    'the version pin: default the contract\'s, or the one passed' => static function () use ($ok): void {
        $t = new FakeTransport($ok('account.get'));
        $cx = Support::client($t, null, ['version' => '2027-01-15']);
        $cx->account->get();
        Assert::same('2027-01-15', Support::headers($t->requests[0])['clouduxe-version']);
        Assert::same('2027-01-15', $cx->apiVersion);
        Assert::same(Meta::API_VERSION, Support::client($t)->apiVersion);
        Assert::throws(static fn () => Support::client($t, null, ['version' => "2026-12-01\nX-Evil: 1"]), \InvalidArgumentException::class, '/version holds a character/');
    },

    'CLOUDUXE_API_KEY is read when no key is passed (getenv\'s false counts as none); with neither, refused' => static function () use ($ok, $noEnv): void {
        putenv('CLOUDUXE_API_KEY=cxk_live_fromEnv123');
        try {
            foreach ([[], ['apiKey' => null], ['apiKey' => false], ['apiKey' => '']] as $opts) {
                $t = new FakeTransport($ok('account.get'));
                $cx = new Clouduxe($opts + ['transport' => $t]);
                $cx->account->get();
                Assert::same('Bearer cxk_live_fromEnv123', Support::headers($t->requests[0])['authorization']);
                Assert::same(false, $cx->testMode);
            }
        } finally {
            $noEnv();
        }
        Assert::throws(static fn () => new Clouduxe(['apiKey' => getenv('CLOUDUXE_API_KEY')]), \InvalidArgumentException::class, '/No API key/');
        Assert::throws(static fn () => new Clouduxe(), \InvalidArgumentException::class, '/No API key/');
        Assert::same(true, Support::client(new FakeTransport($ok('account.get')))->testMode);
    },

    'a key a header cannot carry is refused, never echoed: not in the message, the trace or its arguments' => static function () use ($leaks, $noEnv): void {
        $secret = 'SECRETkey';
        // Built and caught here, never inside a closure: a closure's captured values would show in the trace itself.
        foreach (["\n", "\r", "\0", ' ', "\xC3\xA9", "\t", "\n\n"] as $bad) {
            $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::json(200, []));
            $options = ['apiKey' => 'cxk_live_' . $secret . $bad . 'X', 'transport' => $t];
            try {
                new Clouduxe($options);
                throw new \AssertionError('a key with a bad character was accepted');
            } catch (\InvalidArgumentException $e) {
                Assert::contains($e->getMessage(), 'The API key holds a character');
                $leaks($e, $secret);
            }
            Assert::same(0, count($t->requests));
        }
        foreach (["\n", ' ', "\t"] as $bad) {
            putenv('CLOUDUXE_API_KEY=cxk_live_' . $secret . $bad . 'X');
            try {
                new Clouduxe();
                throw new \AssertionError('a bad key from the environment was accepted');
            } catch (\InvalidArgumentException $e) {
                Assert::contains($e->getMessage(), 'The API key holds a character');
                $leaks($e, $secret);
            } finally {
                $noEnv();
            }
        }
    },

    'a good key never shows in an exception from the constructor or a call, a dump, or a serialized client' => static function () use ($leaks): void {
        $e = Assert::throws(static fn () => new Clouduxe(['apiKey' => Support::KEY, 'baseUrl' => 'http://api.example.com/v1']), \InvalidArgumentException::class);
        $leaks($e, 'SECRETkey');
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(500, 'api_error', 'internal'));
        $cx = Support::client($t, null, ['maxRetries' => 0]);
        $e = Assert::throws(static fn () => $cx->account->get(), ApiError::class);
        $leaks($e, 'SECRETkey');
        ob_start();
        var_dump($cx);
        var_dump($cx->services);
        var_dump($t->requests[0]);
        $dump = (string) ob_get_clean();
        Assert::notContains($dump, 'SECRETkey', 'var_dump');
        Assert::notContains(print_r($cx, true) . print_r($cx->services, true) . print_r($t->requests[0], true), 'SECRETkey', 'print_r');
        Assert::throws(static fn () => serialize($cx), \LogicException::class, '/never serialized/');
        Assert::throws(static fn () => serialize($t->requests[0]), \LogicException::class, '/never serialized/');
    },

    'the key object itself dumps redacted and refuses serialize' => static function (): void {
        $k = new \Clouduxe\Internal\ApiKey(Support::KEY);
        ob_start();
        var_dump($k);
        $dump = (string) ob_get_clean() . print_r($k, true);
        Assert::notContains($dump, 'SECRETkey', 'a dump of the key');
        Assert::contains($dump, '[redacted]');
        Assert::throws(static fn () => serialize($k), \LogicException::class, '/never serialized/');
    },

    'the base URL: https, or http for localhost only; no user name, password, query or fragment; never echoed' => static function () use ($ok): void {
        $make = static fn (#[\SensitiveParameter] string $u, ?FakeTransport $t = null): Clouduxe => new Clouduxe(['apiKey' => Support::KEY, 'baseUrl' => $u, 'transport' => $t ?? new FakeTransport($ok('account.get'))]);
        foreach (['http://api.example.com/v1', 'ftp://api.example.com/v1', 'http://localhost.example.com/v1', 'http://127.0.0.2/v1'] as $u) {
            $e = Assert::throws(static fn () => $make($u), \InvalidArgumentException::class, '/baseUrl must be https/');
            Assert::notContains($e->getMessage(), 'example', 'the message repeats the URL');
        }
        foreach (['https://user:pa55word@api.example.com/v1', 'https://user@api.example.com/v1'] as $u) {
            try {
                $make($u);
                throw new \AssertionError('a base URL with a credential was accepted');
            } catch (\InvalidArgumentException $e) {
                Assert::contains($e->getMessage(), 'user name or password');
                Assert::notContains($e->getMessage() . $e->getTraceAsString() . print_r($e->getTrace(), true), 'pa55word', 'the credential');
            }
        }
        Assert::throws(static fn () => $make('https://api.example.com/v1?x=1'), \InvalidArgumentException::class, '/query or a fragment/');
        Assert::throws(static fn () => $make('https://api.example.com/v1#x'), \InvalidArgumentException::class, '/query or a fragment/');
        try {
            $make('not a url pa55word');
            throw new \AssertionError('not a URL was accepted');
        } catch (\InvalidArgumentException $e) {
            Assert::notContains($e->getMessage(), 'pa55word', 'not a URL');
        }
        Assert::throws(static fn () => $make('https:///v1'), \InvalidArgumentException::class, '/not a URL/');
        foreach (['http://localhost:8080/v1/' => true, 'http://127.0.0.1/v1' => true, 'http://[::1]:9/v1' => true, 'https://api.example.com/v1//' => false] as $u => $http) {
            $t = new FakeTransport($ok('account.get'));
            $make($u, $t)->account->get();
            Assert::same(rtrim($u, '/') . '/account', $t->requests[0]->url, $u);
            Assert::same($http, $t->requests[0]->allowHttp, $u);
        }
    },

    'options are checked: an unknown key, a non-finite or negative number, a fraction of a retry' => static function () use ($ok): void {
        $t = new FakeTransport($ok('account.get'));
        Assert::throws(static fn () => Support::client($t, null, ['apikey' => 'x']), \InvalidArgumentException::class, '/new Clouduxe takes no option apikey/');
        foreach ([NAN, INF, -1, 0, 'x'] as $bad) {
            Assert::throws(static fn () => Support::client($t, null, ['timeout' => $bad]), \InvalidArgumentException::class, '/timeout must be/');
            Assert::throws(static fn () => Support::client($t)->account->get(['timeout' => $bad]), \InvalidArgumentException::class, '/timeout must be/');
        }
        foreach ([NAN, -1, 1.5, '3'] as $bad) {
            Assert::throws(static fn () => Support::client($t, null, ['maxRetries' => $bad]), \InvalidArgumentException::class, '/maxRetries must be/');
            Assert::throws(static fn () => Support::client($t)->account->get(['maxRetries' => $bad]), \InvalidArgumentException::class, '/maxRetries must be/');
        }
        foreach ([NAN, -1] as $bad) {
            Assert::throws(static fn () => Support::client($t, null, ['maxRetryAfter' => $bad]), \InvalidArgumentException::class, '/maxRetryAfter must be/');
        }
        Assert::throws(static fn () => Support::client($t, null, ['transport' => new \stdClass()]), \InvalidArgumentException::class, '/transport must implement/');
        Assert::same(0, count($t->requests));
        Support::client($t)->account->get(['timeout' => 5]);
        Assert::same(5.0, $t->requests[0]->timeout);
        Support::client($t)->account->get();
        Assert::same(30.0, $t->requests[1]->timeout);
    },

    'path parameters "", "." and ".." are refused before any request; others are encoded whole' => static function () use ($ok): void {
        $t = new FakeTransport($ok('services.get'));
        foreach (['', '.', '..'] as $bad) {
            Assert::throws(static fn () => Support::client($t)->services->get($bad), \InvalidArgumentException::class, '/serviceId must be an id/');
        }
        Assert::same(0, count($t->requests));
        Support::client($t)->services->get('../wallet');
        Support::client($t)->services->get('a/b?c#d %2e%2e');
        Assert::same(Meta::BASE_URL . '/services/..%2Fwallet', $t->requests[0]->url);
        Assert::same(Meta::BASE_URL . '/services/a%2Fb%3Fc%23d%20%252e%252e', $t->requests[1]->url);
    },

    'the requester refuses a path that is not its operation\'s (the second layer behind PathParam)' => static function () use ($ok): void {
        $t = new FakeTransport($ok('services.get'));
        $cx = Support::client($t);
        $r = (new \ReflectionProperty($cx->services, 'requester'))->getValue($cx->services);
        Assert::true($r instanceof Requester, 'the requester');
        foreach (['/services/..', '/services/.', '/services/', '/wallet', '/services/a/b', '/services'] as $bad) {
            Assert::throws(static fn () => $r->call('services.get', $bad, null, []), \InvalidArgumentException::class, '/is not that operation\'s path/');
        }
        Assert::same(0, count($t->requests));
    },

    'the query: booleans as true and false, null left out, numbers as written; a list or object refused' => static function () use ($ok): void {
        $t = new FakeTransport($ok('services.list'));
        Support::client($t)->services->list(['reference' => true, 'region' => null, 'limit' => 5, 'type' => 'vps']);
        Support::client($t)->services->list(['reference' => false]);
        Assert::same(Meta::BASE_URL . '/services?reference=true&limit=5&type=vps', $t->requests[0]->url);
        Assert::same(Meta::BASE_URL . '/services?reference=false', $t->requests[1]->url);
        Assert::throws(static fn () => Support::client($t)->services->list(['type' => ['vps']]), \InvalidArgumentException::class, '/query parameter type must be/');
        Assert::throws(static fn () => Support::client($t)->services->list(['limit' => NAN]), \InvalidArgumentException::class, '/query parameter limit must be/');
        Assert::same(2, count($t->requests));
    },

    'the body: an empty PHP array goes out as {} where the contract has an object, a list stays a list' => static function () use ($ok): void {
        $t = new FakeTransport($ok('services.update'));
        Support::client($t)->services->update('svc_1', ['metadata' => []]);
        Support::client($t)->services->update('svc_1', []);
        Support::client($t)->services->update('svc_1', (object) ['metadata' => (object) ['0' => 'a', 'team' => null]]);
        Assert::same('{"metadata":{}}', $t->requests[0]->body);
        Assert::same('{}', $t->requests[1]->body);
        Assert::same('{"metadata":{"0":"a","team":null}}', $t->requests[2]->body);
        $t = new FakeTransport($ok('orders.create'));
        Support::client($t)->orders->create(['items' => [['planId' => 'p', 'billingCycleMonths' => 1, 'sshKeyIds' => [], 'metadata' => [], 'options' => []]]]);
        Assert::same('{"items":[{"planId":"p","billingCycleMonths":1,"sshKeyIds":[],"metadata":{},"options":{}}]}', $t->requests[0]->body);
        Assert::throws(static fn () => Support::client($t)->orders->create(['items' => [['planId' => NAN]]]), \InvalidArgumentException::class, '/cannot be sent as JSON/');
    },

    'a redirect is ApiError: never followed, never retried' => static function (): void {
        $t = new FakeTransport(static fn (): HttpResponse => new HttpResponse(302, ['location' => 'https://elsewhere.example/v1/account'], ''));
        $e = Assert::throws(static fn () => Support::client($t)->account->get(), ApiError::class, '/redirects are never followed/');
        Assert::same(302, $e->status);
        Assert::same(1, count($t->requests));
    },

    'a 2xx whose body is not a JSON object is ApiError, not retried' => static function (): void {
        foreach (['not json', '[1,2]', ''] as $body) {
            $t = new FakeTransport(static fn (): HttpResponse => new HttpResponse(200, [], $body));
            Assert::throws(static fn () => Support::client($t)->account->get(), ApiError::class, '/not JSON|not an object/');
            Assert::same(1, count($t->requests));
        }
    },

    'webhooks and testMode hang off the client; waitForAction is a method' => static function () use ($ok): void {
        $cx = Support::client(new FakeTransport($ok('account.get')));
        Assert::true($cx->webhooks instanceof \Clouduxe\Webhooks, 'webhooks');
        Assert::true(method_exists($cx, 'waitForAction'), 'waitForAction');
        foreach (array_unique(array_map(static fn (string $s): string => explode('.', $s)[0], array_keys(Meta::OPERATIONS))) as $resource) {
            Assert::true(is_object($cx->{$resource}), $resource);
        }
    },
];
