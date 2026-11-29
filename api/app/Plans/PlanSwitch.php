<?php

namespace App\Plans;

/** A feature of a plan that is on or off, for example the web terminal. */
abstract class PlanSwitch extends PlanFeature
{
    abstract public function default(): bool;

    /**
     * The words for the feature in a sentence, for example "the web terminal". The message of a
     * refusal uses them (PlanFeatures::requireFor).
     */
    public function noun(): string
    {
        return $this->label();
    }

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
