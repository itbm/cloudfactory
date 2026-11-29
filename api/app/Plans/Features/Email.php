<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The customer can make mail domains, mailboxes and aliases. */
class Email extends PlanSwitch
{
    public function key(): string
    {
        return 'email';
    }

    public function label(): string
    {
        return 'Email';
    }

    public function noun(): string
    {
        return 'email';
    }

    public function description(): string
    {
        return 'The customer can make mail domains, mailboxes and aliases.';
    }

    public function default(): bool
    {
        return true;
    }
}
