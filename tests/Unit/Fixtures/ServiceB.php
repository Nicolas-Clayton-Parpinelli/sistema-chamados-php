<?php

declare(strict_types=1);

namespace Tests\Unit\Fixtures;

final class ServiceB
{
    public function __construct(public readonly ServiceA $dependency)
    {
    }
}
