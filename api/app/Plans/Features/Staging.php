<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The users can make a staging copy of a website. */
class Staging extends PlanSwitch
{
    public function key(): string
    {
        return 'staging';
    }

    public function label(): string
    {
        return 'Staging copies';
    }

    public function noun(): string
    {
        return 'staging copies';
    }

    public function description(): string
    {
        return 'The users can make a staging copy of a website.';
    }

    public function default(): bool
    {
        return true;
    }
}
