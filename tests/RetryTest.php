<?php

declare(strict_types=1);

// Retries (spec 12; rulings-b3 2026-11-09 15:03 Q3 and 2026-11-10 18:5x): up to 3, only for a call that is safe to
// repeat (a GET, a keyed write, orders.preview), on 429, 500, 502, 503, 504, 520, 522, 524, 409 idempotency_in_progress,
// a transport failure and a timeout; the same Idempotency-Key on every attempt; the jittered backoff, or Retry-After
// when longer; a Retry-After above maxRetryAfter throws at once; getSecret only on 429 and a 503 other than
// outcome_unknown.

use Clouduxe\Exception\ApiError;
use Clouduxe\Exception\ConflictError;
use Clouduxe\Exception\ConnectionError;
use Clouduxe\Exception\IdempotencyError;
use Clouduxe\Exception\InvalidRequestError;
use Clouduxe\Exception\NotFoundError;
use Clouduxe\Exception\RateLimitError;
use Clouduxe\HttpResponse;
use Clouduxe\Internal\Requester;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeClock;
use Clouduxe\Tests\FakeTransport;
use Clouduxe\Tests\Support;
use Clouduxe\TransportFailure;

$answer = static fn (string $sdk): HttpResponse => FakeTransport::json(200, Support::examples()->responses->{$sdk}->value);
$power = static fn ($cx, array $opts = []) => $cx->services->power('svc_1', ['action' => 'restart'], $opts);
$keys = static fn (FakeTransport $t): array => array_map(static fn ($r): string => Support::headers($r)['idempotency-key'], $t->requests);

return [
    'each edge and server status is retried once and then succeeds, for a read and a keyed write' => static function () use ($answer, $power): void {
        foreach ([429, 500, 502, 503, 504, 520, 522, 524] as $status) {
            $t = FakeTransport::sequence([FakeTransport::error($status, $status === 429 ? 'rate_limit_error' : 'api_error', 'x'), $answer('account.get')]);
            Support::client($t)->account->get();
            Assert::same(2, count($t->requests), 'read ' . $status);
            $t = FakeTransport::sequence([new HttpResponse($status, [], '<html>edge</html>'), $answer('services.power')]);
            $power(Support::client($t));
            Assert::same(2, count($t->requests), 'write ' . $status);
        }
    },

    'a write keeps the same Idempotency-Key on every attempt, the caller\'s own included' => static function () use ($answer, $power, $keys): void {
        $t = FakeTransport::sequence([FakeTransport::error(503, 'api_error', 'unavailable'), new TransportFailure('reset'), FakeTransport::error(409, 'idempotency_error', 'idempotency_in_progress'), $answer('services.power')]);
        $power(Support::client($t));
        Assert::same(4, count($t->requests));
        Assert::same(1, count(array_unique($keys($t))));
        $t = FakeTransport::sequence([FakeTransport::error(500, 'api_error', 'x'), $answer('services.power')]);
        $power(Support::client($t), ['idempotencyKey' => 'mine-1']);
        Assert::same(['mine-1', 'mine-1'], $keys($t));
    },

    'up to 3 retries (4 attempts), then the last error, which carries the key it was sent with' => static function () use ($power, $keys): void {
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(503, 'api_error', 'unavailable'));
        $clock = new FakeClock();
        $e = Assert::throws(static fn () => $power(Support::client($t, $clock)), ApiError::class);
        Assert::same(4, count($t->requests));
        Assert::same($keys($t)[0], $e->idempotencyKey);
        Assert::same([0.375, 0.75, 1.5], $clock->sleeps);
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(503, 'api_error', 'unavailable'));
        Assert::throws(static fn () => Support::client($t, null, ['maxRetries' => 1])->account->get(), ApiError::class);
        Assert::same(2, count($t->requests));
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(503, 'api_error', 'unavailable'));
        Assert::throws(static fn () => Support::client($t)->account->get(['maxRetries' => 0]), ApiError::class);
        Assert::same(1, count($t->requests));
    },

    'the backoff doubles from 0.5 s to 8 s, half fixed and half random, never 0' => static function (): void {
        Assert::same(0.25, Requester::retryDelay(0, null, 0.0));
        Assert::same(0.5, Requester::retryDelay(0, null, 1.0));
        Assert::same(1.0, Requester::retryDelay(2, null, 0.0));
        Assert::same(2.0, Requester::retryDelay(2, null, 1.0));
        Assert::same(8.0, Requester::retryDelay(6, null, 1.0));
        Assert::same(4.0, Requester::retryDelay(9, null, 0.0));
    },

    'Retry-After (seconds or an HTTP date) is waited when longer than the backoff' => static function () use ($answer): void {
        $clock = new FakeClock();
        $t = FakeTransport::sequence([FakeTransport::error(429, 'rate_limit_error', 'rate_limited', ['Retry-After' => '7']), $answer('account.get')]);
        Support::client($t, $clock)->account->get();
        Assert::same([7.0], $clock->sleeps);
        $clock = new FakeClock(1796375871.0);
        $date = gmdate('D, d M Y H:i:s', 1796375871 + 12) . ' GMT';
        $t = FakeTransport::sequence([FakeTransport::error(503, 'api_error', 'unavailable', ['Retry-After' => $date]), $answer('account.get')]);
        Support::client($t, $clock)->account->get();
        Assert::same([12.0], $clock->sleeps);
        Assert::same(null, Requester::parseRetryAfter('soon', 0.0));
        Assert::same(0.0, Requester::parseRetryAfter('Thu, 01 Jan 1970 00:00:00 GMT', 100.0));
    },

    'a Retry-After above maxRetryAfter throws at once, with retryAfter set; the option moves the ceiling' => static function () use ($answer): void {
        $clock = new FakeClock();
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(429, 'rate_limit_error', 'order_limit_reached', ['Retry-After' => '120']));
        $e = Assert::throws(static fn () => Support::client($t, $clock)->account->get(), RateLimitError::class);
        Assert::same(1, count($t->requests));
        Assert::same([], $clock->sleeps);
        Assert::same(120.0, $e->retryAfter);
        $t = FakeTransport::sequence([FakeTransport::error(429, 'rate_limit_error', 'x', ['Retry-After' => '120']), $answer('account.get')]);
        Support::client($t, $clock, ['maxRetryAfter' => 300])->account->get();
        Assert::same(2, count($t->requests));
    },

    '409 is retried only for idempotency_in_progress; other 4xx never' => static function () use ($power): void {
        $cases = [[409, 'conflict_error', 'service_building', ConflictError::class], [400, 'invalid_request_error', 'parameter_invalid', InvalidRequestError::class],
            [404, 'not_found_error', 'resource_missing', NotFoundError::class], [422, 'idempotency_error', 'idempotency_mismatch', IdempotencyError::class],
            [501, 'api_error', 'not_implemented', ApiError::class]];
        foreach ($cases as [$status, $type, $code, $class]) {
            $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error($status, $type, $code));
            Assert::throws(static fn () => $power(Support::client($t)), $class);
            Assert::same(1, count($t->requests), $code);
        }
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(409, 'idempotency_error', 'idempotency_in_progress'));
        Assert::throws(static fn () => $power(Support::client($t)), IdempotencyError::class);
        Assert::same(4, count($t->requests));
    },

    'a transport failure and a timeout are retried for a read and a keyed write, then ConnectionError' => static function () use ($answer, $power): void {
        $t = FakeTransport::sequence([new TransportFailure('reset'), new TransportFailure('slow', true), $answer('account.get')]);
        Support::client($t)->account->get();
        Assert::same(3, count($t->requests));
        $t = new FakeTransport(static fn (): TransportFailure => new TransportFailure('slow', true));
        $e = Assert::throws(static fn () => $power(Support::client($t)), ConnectionError::class, '/timed out after 30 s/');
        Assert::same(true, $e->timedOut);
        Assert::same(null, $e->status);
        Assert::same(4, count($t->requests));
        Assert::true($e->getPrevious() instanceof TransportFailure, 'the cause');
    },

    'orders.preview, an unkeyed POST that writes nothing, is retried (Q6 (a))' => static function () use ($answer): void {
        $t = FakeTransport::sequence([FakeTransport::error(503, 'api_error', 'unavailable'), new TransportFailure('reset'), $answer('orders.preview')]);
        Support::client($t)->orders->preview(Support::copy(Support::examples()->requests->{'orders.preview'}->value));
        Assert::same(3, count($t->requests));
    },

    'getSecret is retried only on 429 and a 503 other than outcome_unknown: never after a lost answer' => static function () use ($answer): void {
        $get = static fn ($cx) => $cx->actions->getSecret('act_1');
        foreach ([[429, 'rate_limit_error', 'rate_limited'], [503, 'api_error', 'unavailable']] as [$status, $type, $code]) {
            $t = FakeTransport::sequence([FakeTransport::error($status, $type, $code), $answer('actions.getSecret')]);
            $get(Support::client($t));
            Assert::same(2, count($t->requests), $code);
        }
        foreach ([FakeTransport::error(503, 'api_error', 'outcome_unknown'), FakeTransport::error(500, 'api_error', 'x'), FakeTransport::error(502, 'api_error', 'x'),
            new HttpResponse(520, [], 'edge'), new HttpResponse(524, [], 'edge'), new TransportFailure('reset'), new TransportFailure('slow', true)] as $first) {
            $t = FakeTransport::sequence([$first, $answer('actions.getSecret')]);
            Assert::throws(static fn () => $get(Support::client($t)), \Clouduxe\Exception\ClouduxeException::class);
            Assert::same(1, count($t->requests), $first instanceof HttpResponse ? (string) $first->status : 'transport');
        }
    },

    'a local failure from the transport (a LogicException) is thrown at once: never retried, never a ConnectionError (review N3)' => static function (): void {
        $t = new FakeTransport(static function (): HttpResponse {
            throw new \LogicException('curl refused an option');
        });
        Assert::throws(static fn () => Support::client($t)->account->get(), \LogicException::class, '/curl refused an option/');
        Assert::same(1, count($t->requests));
    },

    'the retry decision table' => static function (): void {
        Assert::same(true, Requester::retryableAnswer('standard', 524, null));
        Assert::same(false, Requester::retryableAnswer('standard', 409, 'service_building'));
        Assert::same(true, Requester::retryableAnswer('standard', 409, 'idempotency_in_progress'));
        Assert::same(false, Requester::retryableAnswer('secret', 503, 'outcome_unknown'));
        Assert::same(true, Requester::retryableAnswer('secret', 503, 'unavailable'));
        Assert::same(false, Requester::retryableAnswer('secret', 500, null));
    },
];
