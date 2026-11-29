<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The users can open a shell and run commands in the container of a website. */
class Terminal extends PlanSwitch
{
    public function key(): string
    {
        return 'terminal';
    }

    public function label(): string
    {
        return 'Web terminal and commands';
    }

    public function noun(): string
    {
        return 'the web terminal and commands';
    }

    public function description(): string
    {
        return 'The users can open a shell and run commands in the container of a website.';
    }

    public function default(): bool
    {
        return true;
    }
}
