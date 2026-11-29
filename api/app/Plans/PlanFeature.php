<?php

namespace App\Plans;

/**
 * A switch or a limit of a plan, for example "the owners can open a web terminal" or "the
 * number of storage buckets". The plan keeps the value in the column "features".
 *
 * Each feature is one class in app/Plans/Features. The panel finds the classes there
 * (PlanFeatures), so a new feature adds one file and the check that uses it. The API and the
 * plans form of the web panel show each feature with no code of their own
 * (docs/development.md#plan-features).
 */
abstract class PlanFeature
{
    /** The name of the feature in the API and in the column "features", for example "terminal". */
    abstract public function key(): string;

    /** The name in the plans form, for example "Web terminal". */
    abstract public function label(): string;

    /** One sentence that tells what the feature permits. */
    abstract public function description(): string;

    /** The value of a plan that does not set the feature. */
    abstract public function default(): bool|int;

    /** "switch" for a feature that is on or off, "limit" for a number. */
    abstract public function kind(): string;

    /** The validation rules of the value in a request. */
    abstract public function rules(): array;

    /** The value as the panel keeps it, from a valid value of a request. */
    abstract public function cast(mixed $value): bool|int;

    /** @return array<string, mixed> The feature in the API (GET /v1/plan-features). */
    public function present(): array
    {
        return [
            'key' => $this->key(),
            'kind' => $this->kind(),
            'label' => $this->label(),
            'description' => $this->description(),
            'default' => $this->default(),
        ];
    }
}
