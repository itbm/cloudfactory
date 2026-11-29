<?php

namespace App\Plans;

use App\Models\Plan;
use Illuminate\Validation\ValidationException;

/**
 * The switches and limits of the plans: one class for each feature in app/Plans/Features,
 * sorted by key.
 */
final class PlanFeatures
{
    /** @var array<string, PlanFeature>|null */
    private static ?array $features = null;

    /** @return array<string, PlanFeature> */
    public static function all(): array
    {
        if (self::$features === null) {
            $classes = array_map(fn (string $file) => __NAMESPACE__.'\\Features\\'.basename($file, '.php'), glob(__DIR__.'/Features/*.php') ?: []);
            self::$features = self::byKey(array_map(fn (string $class) => new $class, $classes));
        }

        return self::$features;
    }

    /**
     * Replaces the features, for a test. Call it with null to find the classes again.
     *
     * @param  list<PlanFeature>|null  $features
     */
    public static function use(?array $features): void
    {
        self::$features = $features === null ? null : self::byKey($features);
    }

    public static function get(string $key): PlanFeature
    {
        return self::all()[$key] ?? throw new \LogicException("The plan feature \"{$key}\" does not exist.");
    }

    /** The validation rules of the "features" object of a request for a plan. */
    public static function rules(): array
    {
        // A request can give only the features that exist.
        $keys = array_keys(self::all());
        $rules = ['features' => ['sometimes', ...($keys ? ['array:'.implode(',', $keys)] : ['array', 'size:0'])]];
        foreach (self::all() as $key => $feature) {
            $rules["features.{$key}"] = $feature->rules();
        }

        return $rules;
    }

    /**
     * The values of the features in a valid request, merged with the values that the plan
     * has. A request can give only some features.
     *
     * @param  array<string, mixed>  $given
     * @param  array<string, mixed>  $current
     * @return array<string, bool|int>
     */
    public static function merge(array $given, array $current): array
    {
        $values = array_intersect_key($current, self::all());
        foreach ($given as $key => $value) {
            $values[$key] = self::get($key)->cast($value);
        }
        ksort($values);

        return $values;
    }

    /**
     * The value of each feature for a plan: the value of the plan, or the default.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, bool|int>
     */
    public static function values(?array $stored): array
    {
        $values = [];
        foreach (self::all() as $key => $feature) {
            $values[$key] = array_key_exists($key, $stored ?? []) ? $feature->cast($stored[$key]) : $feature->default();
        }

        return $values;
    }

    /** Refuses a request when the switch of the plan is off. */
    public static function require(?Plan $plan, string $key, string $message): void
    {
        if ($plan === null || ! $plan->allows($key)) {
            throw ValidationException::withMessages(['plan' => $message]);
        }
    }

    /**
     * @param  list<PlanFeature>  $features
     * @return array<string, PlanFeature>
     */
    private static function byKey(array $features): array
    {
        $byKey = [];
        foreach ($features as $feature) {
            $byKey[$feature->key()] = $feature;
        }
        ksort($byKey);

        return $byKey;
    }
}
