<?php

declare(strict_types=1);

namespace App\Tests\Load;

enum Phase: string
{
    case Seed = 'seed';
    case Main = 'main';
    case Close = 'close';
    case Copies = 'copies';
    case Control = 'control';
    case Repeat = 'repeat';

    public function measured(): bool
    {
        return match ($this) {
            self::Main, self::Close, self::Copies => true,
            self::Seed, self::Control, self::Repeat => false,
        };
    }

    public function replayOnly(): bool
    {
        return $this === self::Copies || $this === self::Repeat;
    }
}
