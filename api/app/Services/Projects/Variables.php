<?php

namespace App\Services\Projects;

use App\Models\Website;
use App\Validation\InputRules;
use Illuminate\Validation\ValidationException;

/**
 * The environment variables of a website container (docs/projects.md). A website gets the
 * shared variables of its project, then the variables of its environment, then its own
 * variables. A later value replaces an earlier value with the same name. AgentClient adds the
 * result to each job with the website, so the jobs never keep the values.
 */
class Variables
{
    /**
     * Merges the variables in this order: the project, the environment, the website.
     *
     * @param  array<string, string>  $project
     * @param  array<string, string>  $environment
     * @param  array<string, string>  $own
     * @return array<string, string>
     */
    public static function merge(array $project, array $environment, array $own): array
    {
        // The names of the variables start with a letter or "_", so they stay strings here.
        $all = array_merge($project, $environment, $own);
        ksort($all);

        return $all;
    }

    /**
     * The variables that the website gets from its project and its environment.
     *
     * @return array<string, string>
     */
    public static function inherited(Website $website): array
    {
        $environment = $website->projectEnvironment;
        if (! $environment) {
            return [];
        }

        return self::merge($environment->project->variables(), $environment->variables(), []);
    }

    /**
     * All variables of the website container.
     *
     * @return array<string, string>
     */
    public static function forWebsite(Website $website): array
    {
        $environment = $website->projectEnvironment;

        return self::merge($environment?->project->variables() ?? [], $environment?->variables() ?? [], $website->variables());
    }

    /**
     * The agent refuses a website with more than MAX_ENVIRONMENT_VARIABLES variables. The panel
     * checks the total after each change: of the website, of its environment and of its project.
     *
     * @param  array<string, string>  $merged
     *
     * @throws ValidationException
     */
    public static function checkCount(Website $website, array $merged, string $field = 'variables'): void
    {
        $max = InputRules::MAX_ENVIRONMENT_VARIABLES;
        if (count($merged) > $max) {
            throw ValidationException::withMessages([$field => "The website {$website->name} would have ".count($merged)." environment variables with the variables of its project. A website can have {$max}. Remove some variables first."]);
        }
    }

    /**
     * Applies a change of variables: sets each name with a value, and removes each name with
     * the value null.
     *
     * @param  array<string, string>  $current
     * @param  array<string, string|null>  $changes
     * @return array<string, string>
     */
    public static function change(array $current, array $changes): array
    {
        foreach ($changes as $name => $value) {
            if ($value === null) {
                unset($current[$name]);
            } else {
                $current[(string) $name] = $value;
            }
        }
        ksort($current);

        return $current;
    }
}
