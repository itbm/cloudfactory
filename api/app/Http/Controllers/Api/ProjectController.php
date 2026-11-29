<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\Website;
use App\Services\Audit;
use App\Services\Projects\Projects;
use App\Services\Projects\Variables;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Projects (docs/projects.md). A project of a customer groups websites and database servers in
 * environments, for example "production", "staging" and "preview". The project and each
 * environment have shared environment variables. A website gets the variables of its project,
 * then of its environment, then its own. The API gives the names of the variables, never the
 * values.
 */
class ProjectController extends Controller
{
    use Concerns;

    public function __construct(private Projects $projects) {}

    /** The projects of the customers that the user can see. */
    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return Project::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    private function find(Request $request, string $id): Project
    {
        return $this->visible($request)->with('customer')->findOrFail($id);
    }

    private function findEnvironment(Request $request, string $id): ProjectEnvironment
    {
        $environment = ProjectEnvironment::with('project.customer')->findOrFail($id);
        // The same check as for the project: a user sees only the projects of its customers.
        abort_unless($request->user()->canSeeCustomer($environment->project->customer_id), 404, 'The environment does not exist.');

        return $environment;
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['customerId' => ['nullable', 'string']]);
        $projects = $this->visible($request)
            ->when($request->query('customerId'), fn ($q, $id) => $q->where('customer_id', $id))
            ->with(['environments.websites', 'environments.databaseServers'])
            ->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $projects->map(fn (Project $p) => Projects::present($p))->values()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(Projects::present($this->find($request, $id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u'],
            'description' => ['sometimes', 'nullable', 'string', 'max:200'],
            'customerId' => ['nullable', 'string'],
            // The names of the environments. With none, the project has the environment "production".
            'environments' => ['sometimes', 'array', 'min:1', 'max:'.Project::MAX_ENVIRONMENTS],
            'environments.*' => ['string', 'distinct', 'regex:'.ProjectEnvironment::NAME],
        ], ['name.regex' => 'Enter the name on one line.', 'environments.*.regex' => self::NAME_MESSAGE]);
        $user = $request->user();
        $customerId = $data['customerId'] ?? $user->customer_id;
        if (! $customerId || ! $user->canSeeCustomer($customerId)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $customer = Customer::findOrFail($customerId);
        if (Project::where(['customer_id' => $customer->id, 'name' => $data['name']])->exists()) {
            throw ValidationException::withMessages(['name' => 'This customer has a project with this name.']);
        }
        $project = DB::transaction(function () use ($data, $customer) {
            $project = Project::create(['customer_id' => $customer->id, 'name' => $data['name'], 'description' => $data['description'] ?? '']);
            foreach ($data['environments'] ?? Project::DEFAULT_ENVIRONMENTS as $name) {
                $project->environments()->create(['name' => $name]);
            }

            return $project;
        });
        Audit::record($request, 'Created project', $project->name, $customer->id);

        return response()->json(Projects::present($project->fresh()), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u', Rule::unique('projects')->where('customer_id', $project->customer_id)->ignore($project->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:200'],
        ], ['name.regex' => 'Enter the name on one line.', 'name.unique' => 'This customer has a project with this name.']);
        if (array_key_exists('description', $data)) {
            $data['description'] = (string) $data['description'];
        }
        $project->update($data);
        Audit::record($request, 'Changed project', $project->name, $project->customer_id);

        return response()->json(Projects::present($project->fresh()));
    }

    /**
     * Removes the project and its environments. The websites and the database servers stay:
     * they are then in no project. A website that loses shared variables gets a new container.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $jobs = DB::transaction(function () use ($project) {
            $changes = Projects::changes($project, $project->environments, [], array_fill_keys($project->environments->pluck('id')->all(), []));
            Projects::refuseMoving($changes);
            Projects::refuseSuspended($project->customer, $changes);
            $this->leave($project->environments->pluck('id')->all());
            $project->delete();

            return $this->projects->apply(self::refreshed($changes), 'Apply environment variables');
        });
        Audit::record($request, 'Removed project', $project->name, $project->customer_id);

        return response()->json(['jobs' => JobResource::collection($jobs)]);
    }

    /**
     * Sets and removes the shared variables of the project. A value of null removes the variable.
     * Each website of the project whose variables change gets a new container, with no stop.
     */
    public function environment(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $new = Variables::change($project->variables(), self::variables($request));
        if ($new === $project->variables()) {
            return response()->json(['project' => Projects::present($project), 'jobs' => []]);
        }
        $jobs = DB::transaction(function () use ($project, $new) {
            $changes = Projects::changes($project, $project->environments, $new);
            Projects::checkCounts($changes);
            Projects::refuseMoving($changes);
            Projects::refuseSuspended($project->customer, $changes);
            $project->update(['environment' => $new ?: null]);

            return $this->projects->apply($changes, 'Apply project variables');
        });
        Audit::record($request, 'Changed project variables', $project->name.': '.implode(', ', array_keys($request->input('variables'))), $project->customer_id);

        return response()->json(['project' => Projects::present($project->fresh()), 'jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    public function storeEnvironment(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $data = $request->validate(['name' => ['required', 'string', 'regex:'.ProjectEnvironment::NAME]], ['name.regex' => self::NAME_MESSAGE]);
        if ($project->environments()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'The project has an environment with this name.']);
        }
        if ($project->environments()->count() >= Project::MAX_ENVIRONMENTS) {
            throw ValidationException::withMessages(['name' => 'A project can have '.Project::MAX_ENVIRONMENTS.' environments.']);
        }
        $project->environments()->create(['name' => $data['name']]);
        Audit::record($request, 'Added project environment', "{$project->name}: {$data['name']}", $project->customer_id);

        return response()->json(Projects::present($project->fresh()), 201);
    }

    public function updateEnvironment(Request $request, string $id): JsonResponse
    {
        $environment = $this->findEnvironment($request, $id);
        $data = $request->validate(['name' => ['required', 'string', 'regex:'.ProjectEnvironment::NAME,
            Rule::unique('project_environments')->where('project_id', $environment->project_id)->ignore($environment->id)]],
            ['name.regex' => self::NAME_MESSAGE, 'name.unique' => 'The project has an environment with this name.']);
        $old = $environment->name;
        $environment->update(['name' => $data['name']]);
        Audit::record($request, 'Renamed project environment', "{$environment->project->name}: {$old} → {$data['name']}", $environment->project->customer_id);

        return response()->json(Projects::present($environment->project->fresh()));
    }

    /**
     * Removes an environment. Its websites and database servers stay: they are then in no
     * project. A project keeps at least one environment.
     */
    public function destroyEnvironment(Request $request, string $id): JsonResponse
    {
        $environment = $this->findEnvironment($request, $id);
        $project = $environment->project;
        if ($project->environments()->count() <= 1) {
            throw ValidationException::withMessages(['environment' => 'A project has at least one environment. Remove the project instead.']);
        }
        $jobs = DB::transaction(function () use ($environment, $project) {
            $changes = Projects::changes($project, collect([$environment]), [], [$environment->id => []]);
            Projects::refuseMoving($changes);
            Projects::refuseSuspended($project->customer, $changes);
            $this->leave([$environment->id]);
            $environment->delete();

            return $this->projects->apply(self::refreshed($changes), 'Apply environment variables');
        });
        Audit::record($request, 'Removed project environment', "{$project->name}: {$environment->name}", $project->customer_id);

        return response()->json(['project' => Projects::present($project->fresh()), 'jobs' => JobResource::collection($jobs)]);
    }

    /** Sets and removes the shared variables of an environment, as environment() does for a project. */
    public function environmentVariables(Request $request, string $id): JsonResponse
    {
        $environment = $this->findEnvironment($request, $id);
        $project = $environment->project;
        $new = Variables::change($environment->variables(), self::variables($request));
        if ($new === $environment->variables()) {
            return response()->json(['project' => Projects::present($project), 'jobs' => []]);
        }
        $jobs = DB::transaction(function () use ($environment, $project, $new) {
            $changes = Projects::changes($project, collect([$environment]), $project->variables(), [$environment->id => $new]);
            Projects::checkCounts($changes);
            Projects::refuseMoving($changes);
            Projects::refuseSuspended($project->customer, $changes);
            $environment->update(['environment' => $new ?: null]);

            return $this->projects->apply($changes, 'Apply project variables');
        });
        Audit::record($request, 'Changed project variables', "{$project->name} ({$environment->name}): ".implode(', ', array_keys($request->input('variables'))), $project->customer_id);

        return response()->json(['project' => Projects::present($project->fresh()), 'jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    /**
     * Puts a website in an environment of a project of its customer, or takes it out of its
     * project (null). When the variables of the website change, it gets a new container.
     */
    public function website(Request $request, string $websiteId): JsonResponse
    {
        // A member with a list of websites cannot see the projects. In a project, its website
        // would get the shared variables of the project, and the member could read them.
        abort_if((bool) $request->user()->limited_websites, 403, 'Your access is limited to some websites of the account. Ask a manager of the account to change the project of a website.');
        $website = $this->findWebsite($request, $websiteId);
        $environment = $this->targetEnvironment($request, $website->customer_id);
        if ($environment?->id === $website->project_environment_id) {
            return response()->json(['website' => new WebsiteResource($website), 'job' => null]);
        }
        $before = Variables::forWebsite($website);
        $after = Variables::merge($environment?->project->variables() ?? [], $environment?->variables() ?? [], $website->variables());
        Variables::checkCount($website, $after, 'environmentId');
        $changes = [[$website, $before, $after]];
        Projects::refuseSuspended($website->customer, $changes);
        WebsiteController::refuseFailed($website);
        $job = DB::transaction(function () use ($website, $environment, $changes) {
            $website->update(['project_environment_id' => $environment?->id]);

            return $this->projects->apply(self::refreshed($changes), 'Apply environment variables')[0] ?? null;
        });
        Audit::record($request, $environment ? 'Added website to project' : 'Removed website from project',
            $website->name.($environment ? ": {$environment->project->name} ({$environment->name})" : ''), $website->customer_id);

        return response()->json(['website' => new WebsiteResource($website->fresh(['image', 'domains', 'server'])), 'job' => $job ? new JobResource($job) : null], $job ? 202 : 200);
    }

    /** Puts a database server in an environment of a project of its customer, or takes it out (null). */
    public function databaseServer(Request $request, string $id): JsonResponse
    {
        $ids = $request->user()->visibleCustomerIds();
        $server = DatabaseServer::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids))->findOrFail($id);
        $environment = $this->targetEnvironment($request, $server->customer_id);
        // The column is not fillable: only this route changes it.
        $server->forceFill(['project_environment_id' => $environment?->id])->save();
        Audit::record($request, $environment ? 'Added database server to project' : 'Removed database server from project',
            $server->name.($environment ? ": {$environment->project->name} ({$environment->name})" : ''), $server->customer_id);

        return response()->json(DatabaseServerController::present($server->fresh(['plan'])->loadCount('databases')));
    }

    private const NAME_MESSAGE = 'Use 1 to 40 lower-case letters, digits and hyphens. Start with a letter, and end with a letter or a digit.';

    /**
     * The validated changes of the variables: a value of null removes the variable.
     *
     * @return array<string, string|null>
     */
    private static function variables(Request $request): array
    {
        $data = $request->validate([
            'variables' => ['present', 'array', 'max:'.InputRules::MAX_ENVIRONMENT_VARIABLES],
            'variables.*' => ['nullable', 'string', Input::rule('envValue')],
        ]);
        foreach (array_keys($data['variables']) as $name) {
            if (! Input::valid('envName', (string) $name)) {
                throw ValidationException::withMessages(["variables.{$name}" => InputRules::MESSAGES['envName']]);
            }
        }

        return $data['variables'];
    }

    /** The environment of the request ("environmentId"), in a project of the customer, or null. */
    private function targetEnvironment(Request $request, string $customerId): ?ProjectEnvironment
    {
        $data = $request->validate(['environmentId' => ['present', 'nullable', 'string']]);
        if ($data['environmentId'] === null) {
            return null;
        }
        $environment = ProjectEnvironment::with('project')->find($data['environmentId']);
        if (! $environment || $environment->project->customer_id !== $customerId) {
            throw ValidationException::withMessages(['environmentId' => 'Select an environment of a project of the same customer.']);
        }

        return $environment;
    }

    /**
     * The websites and the database servers of the environments leave the project.
     *
     * @param  list<string>  $environmentIds
     */
    private function leave(array $environmentIds): void
    {
        // The foreign keys also do this. The update makes it the same on each database engine.
        Website::whereIn('project_environment_id', $environmentIds)->update(['project_environment_id' => null]);
        DatabaseServer::whereIn('project_environment_id', $environmentIds)->update(['project_environment_id' => null]);
    }

    /**
     * The websites of the changes, read again: the jobs must have the current state.
     *
     * @param  list<array{0: Website, 1: array, 2: array}>  $changes
     * @return list<array{0: Website, 1: array, 2: array}>
     */
    private static function refreshed(array $changes): array
    {
        return array_map(fn (array $row) => [$row[0]->fresh(['image', 'domains', 'server']), $row[1], $row[2]], $changes);
    }
}
