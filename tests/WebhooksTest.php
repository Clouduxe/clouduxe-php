<?php

declare(strict_types=1);

// $cx->webhooks->verify (spec 8.6 and 12) against P11.19's shared vector, packages/sdk-typescript/test/webhook-vector.json
// (provisional until P11.14's signer reproduces it): the whole cxwhsec_ secret is the key, the HMAC runs over "<t>."
// and the raw body bytes (a body that is not UTF-8 included), any v1 may match (rotation), t is held to the tolerance
// either way, and nothing but a raw string body is taken.

use Clouduxe\Exception\SignatureVerificationError;
use Clouduxe\Model\Action;
use Clouduxe\Model\Event;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeTransport;
use Clouduxe\Tests\Support;
use Clouduxe\Webhooks;

$v = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/packages/sdk-typescript/test/webhook-vector.json'), false, 512, JSON_THROW_ON_ERROR);
$body = (string) base64_decode($v->bodyBase64, true);
$t = (int) $v->t;
$wh = new Webhooks();
$verify = static fn (mixed $raw, mixed $header, mixed $secret = null, array $opts = []): Event => $wh->verify($raw, $header, $secret ?? $v->secret, $opts + ['now' => $t]);
$refused = static function (callable $fn, string $pattern): void {
    Assert::throws($fn, SignatureVerificationError::class, $pattern);
};

return [
    'the shared vector verifies and answers the event, its data.object as its model' => static function () use ($verify, $body, $v): void {
        $e = $verify($body, 't=' . $v->t . ',v1=' . $v->v1);
        Assert::true($e instanceof Event, 'an Event');
        Assert::same('action.completed', $e->type);
        Assert::true($e->data->object instanceof Action, 'data.object is an Action');
        Assert::same(json_encode(json_decode($body)), json_encode($e));
        $cx = Support::client(new FakeTransport(static fn () => FakeTransport::json(200, [])));
        Assert::same('action.completed', $cx->webhooks->verify($body, 't=' . $v->t . ',v1=' . $v->v1, $v->secret, ['now' => (int) $v->t])->type);
    },

    'the HMAC runs over the raw bytes: a body that is not UTF-8 verifies as sent, and not once changed' => static function () use ($verify, $v, $refused): void {
        $raw = (string) base64_decode($v->rawBytes->bodyBase64, true);
        Assert::true(preg_match('//u', $raw) !== 1, 'the vector body is not UTF-8');
        $e = $verify($raw, 't=' . $v->t . ',v1=' . $v->rawBytes->v1);
        Assert::same('event', $e->object);
        $refused(static fn () => $verify(str_replace("\xff", '?', $raw), 't=' . $v->t . ',v1=' . $v->rawBytes->v1), '/No signature matches/');
    },

    'rotation: either of two v1 values may match; the old one alone does not verify under the new secret' => static function () use ($verify, $body, $v, $refused): void {
        Assert::same('event', $verify($body, 't=' . $v->t . ',v1=' . $v->rotation->v1Old . ',v1=' . $v->v1)->object);
        Assert::same('event', $verify($body, 't=' . $v->t . ',v1=' . $v->v1 . ',v1=' . $v->rotation->v1Old)->object);
        Assert::same('event', $verify($body, ['t=' . $v->t, 'v1=' . $v->v1])->object);
        $refused(static fn () => $verify($body, 't=' . $v->t . ',v1=' . $v->rotation->v1Old), '/No signature matches/');
        Assert::same('event', $verify($body, 't=' . $v->t . ',v1=' . $v->rotation->v1Old, $v->rotation->oldSecret)->object);
    },

    'a changed body, a changed t, another secret or a malformed v1 does not verify' => static function () use ($verify, $body, $v, $refused): void {
        $sig = 't=' . $v->t . ',v1=' . $v->v1;
        $refused(static fn () => $verify($body . ' ', $sig), '/No signature matches/');
        $refused(static fn () => $verify($body, 't=' . ((int) $v->t + 1) . ',v1=' . $v->v1, null, ['now' => (int) $v->t + 1]), '/No signature matches/');
        $refused(static fn () => $verify($body, $sig, 'cxwhsec_other'), '/No signature matches/');
        $refused(static fn () => $verify($body, 't=' . $v->t . ',v1=' . substr($v->v1, 0, 63)), '/no v1 signature/');
        $refused(static fn () => $verify($body, 'v1=' . $v->v1), '/no timestamp/');
        $refused(static fn () => $verify($body, 't=1,t=2,v1=' . $v->v1), '/bad timestamp/');
        $refused(static fn () => $verify($body, 't=x,v1=' . $v->v1), '/bad timestamp/');
    },

    'the tolerance is 300 s either way by default, and may be set' => static function () use ($verify, $body, $v, $refused): void {
        $sig = 't=' . $v->t . ',v1=' . $v->v1;
        $t = (int) $v->t;
        Assert::same('event', $verify($body, $sig, null, ['now' => $t + 300])->object);
        Assert::same('event', $verify($body, $sig, null, ['now' => $t - 300])->object);
        $refused(static fn () => $verify($body, $sig, null, ['now' => $t + 301]), '/more than 300 s/');
        $refused(static fn () => $verify($body, $sig, null, ['now' => $t - 301]), '/more than 300 s/');
        Assert::same('event', $verify($body, $sig, null, ['now' => $t + 1000, 'tolerance' => 1000])->object);
        $refused(static fn () => (new Webhooks())->verify($body, $sig, $v->secret), '/more than 300 s/');
    },

    'only finite options: NaN or infinite tolerance and clock, and a negative tolerance, are refused' => static function () use ($verify, $body, $v): void {
        $sig = 't=' . $v->t . ',v1=' . $v->v1;
        foreach ([['tolerance' => NAN], ['tolerance' => INF], ['tolerance' => -1], ['now' => NAN], ['now' => INF], ['tolerance' => '300'], ['nowSec' => 1]] as $bad) {
            Assert::throws(static fn () => $verify($body, $sig, null, $bad), \InvalidArgumentException::class);
        }
    },

    'only a raw string body, a header and a secret are taken; getenv\'s false is no secret' => static function () use ($verify, $body, $v, $refused): void {
        $sig = 't=' . $v->t . ',v1=' . $v->v1;
        $refused(static fn () => $verify(json_decode($body, true), $sig), '/raw body/');
        $refused(static fn () => $verify(json_decode($body), $sig), '/raw body/');
        $refused(static fn () => $verify($body, null), '/header is missing/');
        $refused(static fn () => $verify($body, []), '/header is missing/');
        $refused(static fn () => $verify($body, [1]), '/header is missing/');
        $refused(static fn () => (new Webhooks())->verify($body, $sig, false, ['now' => (int) $v->t]), '/secret is empty/');
        $refused(static fn () => (new Webhooks())->verify($body, $sig, '', ['now' => (int) $v->t]), '/secret is empty/');
    },

    'every v1 is compared in constant time with hash_equals (a source pin: a plain compare behaves the same)' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/Webhooks.php');
        Assert::contains($src, 'if (hash_equals($expected, $sig)) {');
        Assert::true(preg_match('/(===|!==|==|strcmp)[^;\n]*\$sig|\$sig\s*(===|!==|==)/', $src) !== 1, 'no plain compare of a signature');
    },

    'a verified body that is not a JSON object is refused' => static function () use ($v, $refused): void {
        $t = (string) $v->t;
        foreach (['not json', '[1]'] as $raw) {
            $sig = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $raw, $v->secret);
            $refused(static fn () => (new Webhooks())->verify($raw, $sig, $v->secret, ['now' => (int) $t]), '/not JSON|not a JSON object/');
        }
    },
];

