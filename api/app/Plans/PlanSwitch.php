<?php

namespace App\Plans;

/** A feature of a plan that is on or off, for example the web terminal. */
abstract class PlanSwitch extends PlanFeature
{
    abstract public function default(): bool;

    public function kind(): string
    {
        return 'switch';
    }

    public function rules(): array
    {
        return ['boolean'];
    }

    public function cast(mixed $value): bool
    {
        return (bool) $value;
    }
}
