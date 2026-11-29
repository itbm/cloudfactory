<?php

namespace App\Plans;

/**
 * A feature of a plan that is a number, for example the number of storage buckets of a
 * customer. 0 turns the feature off, unless the description of the limit says otherwise.
 */
abstract class PlanLimit extends PlanFeature
{
    abstract public function default(): int;

    /** "count", "bytes" or "per-second": the web panel shows the value in this unit. */
    public function unit(): string
    {
        return 'count';
    }

    /** The largest value that a plan can have. */
    public function max(): int
    {
        return 1000000;
    }

    public function kind(): string
    {
        return 'limit';
    }

    public function rules(): array
    {
        return ['integer', 'min:0', 'max:'.$this->max()];
    }

    public function cast(mixed $value): int
    {
        return (int) $value;
    }

    public function present(): array
    {
        return [...parent::present(), 'unit' => $this->unit(), 'max' => $this->max()];
    }
}
