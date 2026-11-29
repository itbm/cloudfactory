<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The customer can make DNS zones and change their records. */
class Dns extends PlanSwitch
{
    public function key(): string
    {
        return 'dns';
    }

    public function label(): string
    {
        return 'DNS hosting';
    }

    public function noun(): string
    {
        return 'DNS hosting';
    }

    public function description(): string
    {
        return 'The customer can make DNS zones and change their records.';
    }

    public function default(): bool
    {
        return true;
    }
}
