<?php

declare(strict_types=1);

// Auto-paging (spec 6.1 and 12): a list call answers its first Page at once; foreach walks every item, following
// nextCursor while hasMore, short and empty pages included. hasMore with no nextCursor, or with the cursor just sent
// (P11.19 review N1; the start cursor counts), throws ApiError rather than loop. A list without a cursor is one page.

use Clouduxe\Exception\ApiError;
use Clouduxe\HttpRequest;
use Clouduxe\HttpResponse;
use Clouduxe\Model\Plan;
use Clouduxe\Model\Service;
use Clouduxe\Model\ServiceList;
use Clouduxe\Page;
use Clouduxe\Tests\Assert;
use Clouduxe\Tests\FakeTransport;
use Clouduxe\Tests\Support;

$service = static function (string $id): \stdClass {
    $s = Support::copy(Support::examples()->responses->{'services.get'}->value);
    $s->id = $id;
    return $s;
};
$page = static fn (array $data, bool $hasMore, ?string $next): HttpResponse => FakeTransport::json(200, ['object' => 'list', 'data' => $data, 'hasMore' => $hasMore, 'nextCursor' => $next]);
$queries = static fn (FakeTransport $t): array => array_map(static fn (HttpRequest $r): string => (string) parse_url($r->url, PHP_URL_QUERY), $t->requests);

return [
    'the first page at once; foreach follows nextCursor through a short and an empty page, keeping the filters' => static function () use ($service, $page, $queries): void {
        $t = FakeTransport::sequence([$page([$service('a'), $service('b')], true, 'c1'), $page([], true, 'c2'), $page([$service('c')], false, null)]);
        $p = Support::client($t)->services->list(['type' => 'vps']);
        Assert::same(1, count($t->requests));
        Assert::true($p instanceof Page && $p->response instanceof ServiceList, 'a Page over a ServiceList');
        Assert::same(['a', 'b'], array_map(static fn (Service $s): string => $s->id, $p->data));
        Assert::same(true, $p->hasMore);
        Assert::same('c1', $p->nextCursor);
        $ids = [];
        foreach ($p as $s) {
            Assert::true($s instanceof Service, 'items are Services');
            $ids[] = $s->id;
        }
        Assert::same(['a', 'b', 'c'], $ids);
        Assert::same(['type=vps', 'cursor=c1&type=vps', 'cursor=c2&type=vps'], $queries($t));
    },

    'hasMore true with no nextCursor throws ApiError' => static function () use ($service, $page): void {
        $t = FakeTransport::sequence([$page([$service('a')], true, null)]);
        $p = Support::client($t)->services->list();
        Assert::throws(static function () use ($p): void { foreach ($p as $s) { } }, ApiError::class, '/no nextCursor/');
    },

    'a repeated cursor throws ApiError, the start cursor included' => static function () use ($service, $page): void {
        $t = FakeTransport::sequence([$page([$service('a')], true, 'c1'), $page([$service('b')], true, 'c1')]);
        $p = Support::client($t)->services->list();
        Assert::throws(static function () use ($p): void { foreach ($p as $s) { } }, ApiError::class, '/the cursor it was sent/');
        Assert::same(2, count($t->requests));
        $t = FakeTransport::sequence([$page([$service('a')], true, 'c0')]);
        $p = Support::client($t)->services->list(['cursor' => 'c0']);
        Assert::throws(static function () use ($p): void { foreach ($p as $s) { } }, ApiError::class, '/the cursor it was sent/');
        Assert::same(1, count($t->requests));
    },

    'a list that takes no cursor is one page, even if it says hasMore' => static function () use ($page): void {
        $plan = Support::examples()->responses->{'plans.get'}->value;
        $t = FakeTransport::sequence([$page([$plan, $plan], true, 'x')]);
        $items = iterator_to_array(Support::client($t)->plans->list(), false);
        Assert::same(2, count($items));
        Assert::true($items[0] instanceof Plan, 'Plans');
        Assert::same(1, count($t->requests));
    },

    'a page error surfaces at the call, not at the loop' => static function (): void {
        $t = new FakeTransport(static fn (): HttpResponse => FakeTransport::error(403, 'permission_error', 'scope_missing'));
        Assert::throws(static fn () => Support::client($t)->services->list(), \Clouduxe\Exception\PermissionError::class);
    },
];
