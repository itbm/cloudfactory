<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The panel can install WordPress on a website, and gives the WordPress tools. */
class WordPress extends PlanSwitch
{
    public function key(): string
    {
        return 'wordpress';
    }

    public function label(): string
    {
        return 'WordPress';
    }

    public function noun(): string
    {
        return 'WordPress';
    }

    public function description(): string
    {
        return 'The panel can install WordPress on a website, and gives the WordPress tools.';
    }

    public function default(): bool
    {
        return true;
    }
}
