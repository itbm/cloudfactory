<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The owners can restore their websites and mailboxes from the backups. Administrators and resellers can always restore. */
class SelfRestore extends PlanSwitch
{
    public function key(): string
    {
        return 'self_restore';
    }

    public function label(): string
    {
        return 'Restore by owners';
    }

    public function noun(): string
    {
        return 'restores by the owners';
    }

    public function description(): string
    {
        return 'The owners can restore their websites and mailboxes from the backups. Administrators and resellers can always restore.';
    }

    public function default(): bool
    {
        return true;
    }
}
