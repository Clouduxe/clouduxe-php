<?php

declare(strict_types=1);

namespace Clouduxe\Tests;

use Clouduxe\Internal\Clock;

/** A clock that never sleeps: sleep moves now on and is recorded; random is fixed. */
final class FakeClock implements Clock
{
    /** @var list<float> */
    public array $sleeps = [];

    public function __construct(public float $time = 1796375871.0, public float $randomValue = 0.5)
    {
    }

    public function now(): float
    {
        return $this->time;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->time += $seconds;
    }

    public function random(): float
    {
        return $this->randomValue;
    }
}
