<?php

declare(strict_types=1);

namespace Clouduxe\Tests;

use Clouduxe\HttpRequest;
use Clouduxe\HttpResponse;
use Clouduxe\Transport;
use Clouduxe\TransportFailure;

/** A transport that answers from a script and records every request. No network. */
final class FakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @param \Closure(HttpRequest, int): (HttpResponse|TransportFailure) $reply n counts from 1 */
    public function __construct(private readonly \Closure $reply)
    {
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $r = ($this->reply)($request, count($this->requests));
        if ($r instanceof TransportFailure) {
            throw $r;
        }
        return $r;
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, mixed $data, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, array_change_key_case($headers, CASE_LOWER) + ['content-type' => 'application/json'], (string) json_encode($data, JSON_UNESCAPED_SLASHES));
    }

    /** An error envelope answer. */
    public static function error(int $status, string $type, string $code, array $headers = []): HttpResponse
    {
        return self::json($status, ['error' => ['type' => $type, 'code' => $code, 'message' => 'm ' . $code, 'param' => null, 'requestId' => 'req_' . $code, 'docUrl' => 'https://docs.clouduxe.com/api/errors#' . $code]], $headers);
    }

    /** Answers $first for the first n requests, then $then. */
    public static function sequence(array $answers): self
    {
        return new self(static function (HttpRequest $r, int $n) use ($answers): HttpResponse|TransportFailure {
            return $answers[min($n, count($answers)) - 1];
        });
    }
}
