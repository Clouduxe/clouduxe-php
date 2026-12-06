# Clouduxe PHP SDK

> **Status:** the Clouduxe API is live at `https://api.clouduxe.com`. This package is not on Packagist yet: until it is,
> install it from this repository as a path or VCS repository. Make a token in your dashboard under Account, API tokens.

The official PHP library for the Clouduxe API: order and manage your servers from your own code, or from the hosting
control panel you run for your customers.

- Typed models for every object, with constants for known values. Enums stay open: a value added to the API later
  arrives as its string, never as an error.
- An `Idempotency-Key` on every write that takes one, reused on that call's retries, so a retried write is safe.
- Automatic retries with backoff on rate limits, server and edge errors, timeouts and dropped connections.
- Auto-paging lists, `waitForAction`, and webhook signature verification.
- No dependencies beyond PHP's curl and json extensions. No telemetry: the only header the SDK adds is
  `User-Agent: clouduxe-php/<version>`.

PHP 8.2 or later, with ext-curl.

## Install

```bash
composer require clouduxe/clouduxe-php
```

## Quick start

Create an API token in your Clouduxe panel and put it in the `CLOUDUXE_API_KEY` environment variable. Never commit it.

```php
$cx = new \Clouduxe\Clouduxe(['apiKey' => getenv('CLOUDUXE_API_KEY'), 'version' => '2026-12-01']);
$action = $cx->services->power('c3a1f6d2-8b4e-4a9c-b7d5-2e1f0a3c6b8d', ['action' => 'restart']);
$done = $cx->waitForAction($action->id, ['timeout' => 120]);
foreach ($cx->services->list(['type' => 'vps', 'reference' => 'client-4471']) as $service) { echo $service->id; }
$event = $cx->webhooks->verify($rawBody, $_SERVER['HTTP_CLOUDUXE_SIGNATURE'] ?? null, getenv('CLOUDUXE_WEBHOOK_SECRET'));
```

With no `apiKey` the client reads `CLOUDUXE_API_KEY` itself. A `cxk_test_` token works the same way and `$cx->testMode`
is then true; objects carry `livemode`.

## Options

```php
$cx = new \Clouduxe\Clouduxe([
    'apiKey' => getenv('CLOUDUXE_API_KEY'),
    'version' => '2026-12-01',  // the API version to pin (Clouduxe-Version); default: this release's
    'timeout' => 30,            // seconds per attempt
    'maxRetries' => 3,
    'maxRetryAfter' => 60,      // a longer Retry-After throws RateLimitError at once
]);
$service = $cx->services->get('c3a1f6d2-8b4e-4a9c-b7d5-2e1f0a3c6b8d', ['timeout' => 10, 'maxRetries' => 0]);
```

Times are in seconds. The base URL is `https://api.clouduxe.com/v1`; another one must be https (plain http only for
localhost) and must not carry a user name or password.

## Models

Every answer is a model with its fields as read-only properties. Unknown fields are kept, and `json_encode($model)`
gives back the JSON the API sent.

```php
$action = $cx->actions->get('f5c8b2a1-6e3d-4c9f-b1a7-3d2e9c0f4b6a');
if ($action->status === \Clouduxe\Model\Action::STATUS_FAILED) {
    echo $action->failure->message;
}
echo $cx->services->get('c3a1f6d2-8b4e-4a9c-b7d5-2e1f0a3c6b8d')->metadata['team'];
```

## Errors

Every error is a `Clouduxe\Exception\ClouduxeException`, with one class per error type: `AuthenticationError`,
`PermissionError`, `InvalidRequestError`, `NotFoundError`, `ConflictError`, `PaymentError`, `IdempotencyError`,
`RateLimitError` and `ApiError`. `ConnectionError` means no answer arrived. Each carries `errorCode`, `param`,
`requestId`, `status`, `docUrl`, `retryAfter` (seconds) and, for a write, the `idempotencyKey` it was sent with.

```php
try {
    $order = $cx->orders->create($request);
} catch (\Clouduxe\Exception\PaymentError $e) {
    echo $e->errorCode;
} catch (\Clouduxe\Exception\ConnectionError $e) {
    $order = $cx->orders->create($request, ['idempotencyKey' => $e->idempotencyKey]);
}
```

When a write's outcome is unknown (a timeout, a dropped connection), call it again with the same `idempotencyKey`: the
API answers the first outcome and never repeats the write.

## Webhooks

Verify every delivery against the raw request body, exactly as received:

```php
$event = $cx->webhooks->verify(file_get_contents('php://input'), $_SERVER['HTTP_CLOUDUXE_SIGNATURE'] ?? null, getenv('CLOUDUXE_WEBHOOK_SECRET'));
if ($event->type === 'action.completed') {
    echo $event->data->object->status;
}
```

A delivery more than 300 seconds old or ahead, or whose signature does not match, throws
`Clouduxe\Exception\SignatureVerificationError`.

## Security notes

- The key is held out of `var_dump`, `print_r`, `serialize` and, on PHP 8.2 or later, out of stack trace arguments.
  `var_export` and reflection can still read a private property, so never pass the client to them.
- Proxies follow libcurl's environment variables (`https_proxy`, `no_proxy`).
- Each attempt has its own timeout; a web request's own time limit still applies around `waitForAction`.
