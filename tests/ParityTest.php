<?php

declare(strict_types=1);

// Surface parity over the wire (spec 12): every x-sdk-method, called through curl against test/sdk-php/mock.mjs, sends
// the contract's method and path (parameters in order), its query, its body (the contract's request example, byte for
// byte as JSON) and an Idempotency-Key exactly where the contract declares one; and answers its model.

use Clouduxe\Clouduxe;
use Clouduxe\Generated\Meta;
use Clouduxe\Page;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeClock;
use Clouduxe\Tests\Support;

return [
    'every operation over curl: method, path, query, body and key as the contract has them; its model back' => static function (): void {
        $base = Support::scenario('api');
        $cx = new Clouduxe(['apiKey' => Support::KEY, 'baseUrl' => $base, 'maxRetries' => 0], new FakeClock());
        $ex = Support::examples();
        $want = [];
        foreach (Meta::OPERATIONS as $sdk => $op) {
            [$resource, $method] = explode('.', $sdk);
            preg_match_all('/\{([A-Za-z0-9]+)\}/', $op['path'], $m);
            $args = [];
            $path = $op['path'];
            foreach ($m[1] as $i => $name) {
                $id = 'id' . ($i + 1) . '-' . $name;
                $args[] = $id;
                $path = str_replace('{' . $name . '}', $id, $path);
            }
            $query = '';
            $body = '';
            if ($op['params'] === 'body') {
                $args[] = Support::copy($ex->requests->{$sdk}->value);
                $body = (string) json_encode($ex->requests->{$sdk}->value);
            } elseif ($op['params'] === 'query') {
                $args[] = in_array('limit', $op['query'], true) ? ['limit' => 2] : [];
                $query = in_array('limit', $op['query'], true) ? 'limit=2' : '';
            }
            $out = $cx->{$resource}->{$method}(...$args);
            if ($op['list']) {
                Assert::true($out instanceof Page && $out->response instanceof $op['response'], $sdk . ' answers a Page');
            } else {
                Assert::same($op['response'], get_class($out), $sdk);
            }
            $want[] = [$sdk, $op['method'], '/v1' . $path, $query, $body, $op['keyed']];
        }
        $rec = Support::recorded($base);
        Assert::same(count($want), count($rec), 'requests');
        Assert::same(74, count($rec), 'operations');
        foreach ($want as $i => [$sdk, $method, $path, $query, $body, $keyed]) {
            $r = $rec[$i];
            Assert::same($method, $r->method, $sdk);
            Assert::same($path, $r->path, $sdk);
            Assert::same($query, $r->query, $sdk);
            Assert::same($body, $r->body === '' ? '' : (string) json_encode(json_decode($r->body)), $sdk);
            Assert::same($keyed, isset($r->headers->{'idempotency-key'}), $sdk . ' key');
            Assert::same(Meta::API_VERSION, $r->headers->{'clouduxe-version'}, $sdk);
        }
    },
];
