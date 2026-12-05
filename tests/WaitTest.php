<?php

declare(strict_types=1);

// waitForAction (spec 7.2, 8.4 and 12): polls every 2 s (never faster), answers at succeeded, failed or unknown (a
// failed action is answered, not thrown), treats an unknown new status as not final, and throws WaitTimeoutError with
// the last action when the timeout (seconds) runs out.

use Clouduxe\Exception\WaitTimeoutError;
use Clouduxe\HttpResponse;
use Clouduxe\Model\Action;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeClock;
use Clouduxe\Tests\FakeTransport;
use Clouduxe\Tests\Support;

$action = static function (string $status): HttpResponse {
    $a = Support::copy(Support::examples()->responses->{'actions.get'}->value);
    $a->status = $status;
    return FakeTransport::json(200, $a);
};

return [
    'polls every 2 s until a final status, and answers the action' => static function () use ($action): void {
        $clock = new FakeClock();
        $t = FakeTransport::sequence([$action('queued'), $action('running'), $action('succeeded')]);
        $a = Support::client($t, $clock)->waitForAction('act_1');
        Assert::true($a instanceof Action, 'an Action');
        Assert::same('succeeded', $a->status);
        Assert::same([2.0, 2.0], $clock->sleeps);
        Assert::same(3, count($t->requests));
        Assert::contains($t->requests[0]->url, '/actions/act_1');
    },

    'failed and unknown are final and answered; an unknown new status is waited on' => static function () use ($action): void {
        foreach (['failed', 'unknown'] as $final) {
            $a = Support::client(FakeTransport::sequence([$action($final)]))->waitForAction('act_1');
            Assert::same($final, $a->status);
        }
        $clock = new FakeClock();
        $t = FakeTransport::sequence([$action('brand_new_state'), $action('succeeded')]);
        Support::client($t, $clock)->waitForAction('act_1');
        Assert::same(2, count($t->requests));
    },

    'the timeout throws WaitTimeoutError carrying the last action' => static function () use ($action): void {
        $clock = new FakeClock();
        $t = new FakeTransport(static fn (): HttpResponse => $action('running'));
        $e = Assert::throws(static fn () => Support::client($t, $clock)->waitForAction('act_1', ['timeout' => 5]), WaitTimeoutError::class, '/still running after 5 s/');
        Assert::same('running', $e->action->status);
        Assert::same([2.0, 2.0], $clock->sleeps);
    },

    'the interval is never under 2 s; options are checked' => static function () use ($action): void {
        $clock = new FakeClock();
        $t = FakeTransport::sequence([$action('running'), $action('succeeded')]);
        Support::client($t, $clock)->waitForAction('act_1', ['interval' => 0.1]);
        Assert::same([2.0], $clock->sleeps);
        $clock = new FakeClock();
        $t = FakeTransport::sequence([$action('running'), $action('succeeded')]);
        Support::client($t, $clock)->waitForAction('act_1', ['interval' => 5]);
        Assert::same([5.0], $clock->sleeps);
        foreach ([['timeout' => NAN], ['timeout' => -1], ['interval' => INF], ['timeoutMs' => 5]] as $bad) {
            Assert::throws(static fn () => Support::client($t)->waitForAction('act_1', $bad), \InvalidArgumentException::class);
        }
    },
];
