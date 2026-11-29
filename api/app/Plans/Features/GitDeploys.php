<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** A website can deploy from a Git repository, with a preview website for each pull request. */
class GitDeploys extends PlanSwitch
{
    public function key(): string
    {
        return 'git_deploys';
    }

    public function label(): string
    {
        return 'Git deploys';
    }

    public function noun(): string
    {
        return 'Git deploys';
    }

    public function description(): string
    {
        return 'A website can deploy from a Git repository, with a preview website for each pull request.';
    }

    public function default(): bool
    {
        return true;
    }
}
