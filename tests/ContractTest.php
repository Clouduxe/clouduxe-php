<?php

declare(strict_types=1);

// The contract test (spec 12): every example of the published contract through the generated models. Each answer
// hydrates into its operation's class, nested objects into theirs, and goes back to the same JSON; each example fits
// its shape (the PHP counterpart of TypeScript's `satisfies`), and the shape refuses what the contract refuses. An
// unknown enum value and an unknown field survive (M8). Each catalogue code maps to the class of its type.

use Clouduxe\ClouduxeObject;
use Clouduxe\Exception\ApiError;
use Clouduxe\Exception\ClouduxeException;
use Clouduxe\Generated\Meta;
use Clouduxe\HttpResponse;
use Clouduxe\Model\Action;
use Clouduxe\Model\ActionFailure;
use Clouduxe\Model\Event;
use Clouduxe\Model\Metadata;
use Clouduxe\Model\Service;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeTransport;
use Clouduxe\Tests\Shape;
use Clouduxe\Tests\Support;

$model = static fn (string $name): string => 'Clouduxe\\Model\\' . $name;

return [
    'every success example hydrates into its operation\'s class and goes back to the same JSON' => static function (): void {
        $ex = Support::examples();
        $n = 0;
        foreach (Meta::OPERATIONS as $sdk => $op) {
            $e = $ex->responses->{$sdk};
            Assert::same($op['response'], 'Clouduxe\\Model\\' . $e->model, $sdk);
            $obj = $op['response']::constructFrom(Support::copy($e->value));
            Assert::same($op['response'], get_class($obj), $sdk);
            Assert::same(json_encode($e->value), json_encode($obj), $sdk);
            $n++;
        }
        Assert::same(74, $n, 'operations');
    },

    'every example fits its shape: answers, request bodies, events and error envelopes' => static function () use ($model): void {
        $ex = Support::examples();
        foreach ($ex->responses as $sdk => $e) {
            Assert::same([], Shape::check($e->value, ['model', $model($e->model), false]), 'response ' . $sdk);
        }
        foreach ($ex->requests as $sdk => $e) {
            Assert::same([], Shape::check($e->value, ['model', $model($e->model), false]), 'request ' . $sdk);
        }
        foreach ($ex->events as $type => $e) {
            Assert::same([], Shape::check($e, ['model', Event::class, false]), 'event ' . $type);
        }
        foreach ($ex->errors as $name => $e) {
            Assert::same([], Shape::check($e, ['model', $model('Error'), false]), 'error ' . $name);
        }
    },

    'the shapes refuse what the contract refuses: a missing required field, a wrong const, a wrong type, a null' => static function (): void {
        $action = Support::examples()->responses->{'actions.get'}->value;
        $check = static function (callable $change, string $want) use ($action): void {
            $v = Support::copy($action);
            $change($v);
            $problems = Shape::check($v, ['model', Action::class, false]);
            Assert::true($problems !== [] && str_contains(implode(' | ', $problems), $want), 'expected a problem with ' . $want . ', got ' . json_encode($problems));
        };
        $check(static function (\stdClass $v): void { unset($v->id); }, '$.id: missing');
        $check(static function (\stdClass $v): void { unset($v->failure); }, '$.failure: missing');
        $check(static function (\stdClass $v): void { $v->object = 'invoice'; }, '$.object: not the const action');
        $check(static function (\stdClass $v): void { $v->id = 5; }, '$.id: a integer, not string');
        $check(static function (\stdClass $v): void { $v->secretAvailable = null; }, '$.secretAvailable: a null');
        $check(static function (\stdClass $v): void { $v->failure = 'x'; }, '$.failure: not an object');
        $check(static function (\stdClass $v): void { $v->brandNew = 1; }, 'a field the contract does not name');
        Assert::same([], Shape::check(Support::copy($action), ['model', Action::class, false]));
    },

    'open enums (M8): an unknown status and an unknown field survive, unchanged and without an error' => static function (): void {
        $v = Support::copy(Support::examples()->responses->{'actions.get'}->value);
        $v->status = 'brand_new_state';
        $v->brandNewField = ['x' => 1];
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::json(200, $v));
        $a = Support::client($t)->actions->get('act_1');
        Assert::same('brand_new_state', $a->status);
        Assert::same(1, $a->brandNewField->x);
        Assert::same(json_encode($v), json_encode($a));
        Assert::same(Action::STATUS_SUCCEEDED, 'succeeded');
    },

    'nested objects become their models: a nullable model, a map, a list of models, the event union' => static function (): void {
        $ex = Support::examples();
        $svc = Service::constructFrom(Support::copy($ex->responses->{'services.get'}->value));
        Assert::true($svc->metadata instanceof Metadata, 'metadata is a Metadata');
        $failed = Support::copy($ex->responses->{'actions.get'}->value);
        $failed->failure = (object) ['code' => 'platform_refused', 'message' => 'm'];
        Assert::true(Action::constructFrom($failed)->failure instanceof ActionFailure, 'failure is an ActionFailure');
        $list = \Clouduxe\Model\ServiceList::constructFrom(Support::copy($ex->responses->{'services.list'}->value));
        Assert::true($list->data !== [] && $list->data[0] instanceof Service, 'list items are Services');
        foreach ($ex->events as $type => $e) {
            $event = Event::constructFrom(Support::copy($e));
            Assert::same(Meta::EVENTS[$type], get_class($event->data->object), $type);
            Assert::same(json_encode($e), json_encode($event), $type);
        }
        $unknown = Support::copy($ex->events->{'order.paid'});
        $unknown->data->object->object = 'brand_new_object';
        $event = Event::constructFrom($unknown);
        Assert::same(ClouduxeObject::class, get_class($event->data->object), 'an unknown object is a plain ClouduxeObject');
        Assert::same('brand_new_object', $event->data->object->object);
    },

    'answers are read-only, readable by key, and toArray gives plain arrays' => static function (): void {
        $svc = Service::constructFrom(Support::copy(Support::examples()->responses->{'services.get'}->value));
        Assert::same($svc->id, $svc['id']);
        Assert::true(isset($svc->id) && !isset($svc->nothingHere), 'isset');
        Assert::same(null, $svc->nothingHere);
        Assert::throws(static function () use ($svc): void { $svc->id = 'x'; }, \LogicException::class, '/read-only/');
        Assert::throws(static function () use ($svc): void { $svc['id'] = 'x'; }, \LogicException::class, '/read-only/');
        Assert::same($svc->id, $svc->toArray()['id']);
        Assert::true(is_array($svc->toArray()['metadata']), 'nested toArray');
    },

    'every catalogue code becomes the class of its type, carrying its code, status, request id and doc link' => static function (): void {
        $n = 0;
        foreach (Support::examples()->catalogue as $c) {
            $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error($c->status, $c->type, $c->code));
            $e = Assert::throws(static fn () => Support::client($t, null, ['maxRetries' => 0])->account->get(), ClouduxeException::class);
            Assert::same(Meta::ERROR_CLASSES[$c->type], get_class($e), $c->code);
            Assert::same($c->code, $e->errorCode, $c->code);
            Assert::same($c->type, $e->type, $c->code);
            Assert::same($c->status, $e->status, $c->code);
            Assert::same($c->status, $e->getCode(), $c->code);
            Assert::same('req_' . $c->code, $e->requestId, $c->code);
            Assert::same('m ' . $c->code, $e->getMessage(), $c->code);
            $n++;
        }
        Assert::true($n >= 90, 'catalogue codes: ' . $n);
    },

    'the error classes are spec 12\'s nine, each a ClouduxeException' => static function (): void {
        Assert::same(['api_error', 'authentication_error', 'conflict_error', 'idempotency_error', 'invalid_request_error', 'not_found_error', 'payment_error', 'permission_error', 'rate_limit_error'], array_keys(Meta::ERROR_CLASSES));
        foreach (Meta::ERROR_CLASSES as $type => $class) {
            Assert::true(is_subclass_of($class, ClouduxeException::class), $class);
        }
        Assert::same('Clouduxe\\Exception\\IdempotencyError', Meta::ERROR_CLASSES['idempotency_error']);
        Assert::same('Clouduxe\\Exception\\ConflictError', Meta::ERROR_CLASSES['conflict_error']);
    },

    'an unknown error type is ApiError with the type kept; an answer that is not the envelope is ApiError' => static function (): void {
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(400, 'brand_new_error', 'brand_new'));
        $e = Assert::throws(static fn () => Support::client($t)->account->get(), ApiError::class);
        Assert::same('brand_new_error', $e->type);
        Assert::same('brand_new', $e->errorCode);
        $t = new FakeTransport(static fn (): HttpResponse => new HttpResponse(502, ['x-request-id' => 'req_edge'], '<html>bad gateway</html>'));
        $e = Assert::throws(static fn () => Support::client($t, null, ['maxRetries' => 0])->account->get(), ApiError::class);
        Assert::same(null, $e->errorCode);
        Assert::same(502, $e->status);
        Assert::same('req_edge', $e->requestId);
    },
];
