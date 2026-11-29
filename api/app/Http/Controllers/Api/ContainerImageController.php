<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Enums\UpdatePolicy;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Customer;
use App\Models\Image;
use App\Models\User;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\ContainerImages;
use App\Services\JobDispatcher;
use App\Services\Registry\ContainerRegistry;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The container images of the customers (docs/container-images.md). A customer adds an image
 * from a registry, and the panel pins the digest of its tag. The websites of the customer can
 * then run the image. The API never gives the password of the registry.
 */
class ContainerImageController extends Controller
{
    public function __construct(private JobDispatcher $jobs, private ContainerRegistry $registry) {}

    /** The images of the customers that the user sees. */
    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return Image::query()->whereNotNull('customer_id')->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['customerId' => ['nullable', 'string']]);
        $images = $this->visible($request)->with('customer')->withCount('websites')
            ->when($request->query('customerId'), fn ($q, $id) => $q->where('customer_id', $id))
            ->orderBy('name')->orderBy('id')->get();

        return response()->json([
            'data' => $images->map(fn (Image $i) => self::present($i)),
            // The page shows the form only when the plan permits new images.
            'canAdd' => self::canAdd($request->user()),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(self::present($this->visible($request)->with('customer')->withCount('websites')->findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customerId' => ['nullable', 'string'],
            'name' => ['required', 'string', 'max:100'],
            // The reference starts with the host name of a registry, as for an image of an
            // administrator (ImageController).
            'reference' => ['required', 'string', Input::rule('imageReference')],
            'tag' => ['required', 'string', Input::rule('imageTag')],
            ...self::runRules(),
            ...self::loginRules(),
        ]);
        $user = $request->user();
        $customerId = $data['customerId'] ?? $user->customer_id;
        if (! $customerId || ! $user->canSeeCustomer($customerId)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $customer = Customer::with('plan')->findOrFail($customerId);
        self::refuseSuspended($customer);
        if (! $user->isAdministrator()) {
            PlanFeatures::require($customer->plan, ContainerImages::FEATURE, 'The plan of the customer does not include own container images.');
        }
        if (Image::where('customer_id', $customer->id)->count() >= ContainerImages::MAX_PER_CUSTOMER) {
            throw ValidationException::withMessages(['name' => 'A customer can have '.ContainerImages::MAX_PER_CUSTOMER.' container images. Remove an image first.']);
        }
        $login = self::login($data, null);
        $digest = $this->digest($data['reference'], $data['tag'], $login);
        $image = Image::create([
            'name' => $data['name'],
            'family' => 'custom',
            'custom' => true,
            'customer_id' => $customer->id,
            'reference' => $data['reference'],
            'tag' => $data['tag'],
            'digest' => $digest,
            // The customer updates the image. The panel does not look for new versions.
            'policy' => UpdatePolicy::Manual,
            'checked_at' => now(),
            'container_port' => $data['containerPort'] ?? 8080,
            'command' => ($data['command'] ?? []) ?: null,
            'registry_username' => $login['username'] ?? null,
            'registry_password' => $login['password'] ?? null,
        ]);
        Audit::record($request, 'Added container image', "{$image->reference}:{$image->tag}", $customer->id);

        return response()->json(self::present($image->load('customer')->loadCount('websites')), 201);
    }

    /**
     * Changes an image. A request with the tag (also the same tag) or a new sign-in gets the
     * digest from the registry again. A new digest, port or start command goes to each website
     * of the image (ContainerImages::roll).
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $image = $this->visible($request)->with('customer')->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'tag' => ['sometimes', 'string', Input::rule('imageTag')],
            ...self::runRules(),
            ...self::loginRules(),
        ]);
        self::refuseSuspended($image->customer);
        $changes = [];
        if (isset($data['name'])) {
            $changes['name'] = $data['name'];
        }
        $newLogin = array_key_exists('registryUsername', $data) || isset($data['registryPassword']);
        if (isset($data['tag']) || $newLogin) {
            $login = self::login($data, $image);
            $changes += [
                'tag' => $data['tag'] ?? $image->tag,
                'digest' => $this->digest($image->reference, $data['tag'] ?? $image->tag, $login),
                'checked_at' => now(),
                'registry_username' => $login['username'] ?? null,
                'registry_password' => $login['password'] ?? null,
            ];
        }
        if (isset($data['containerPort'])) {
            $changes['container_port'] = $data['containerPort'];
        }
        if (array_key_exists('command', $data)) {
            $changes['command'] = ($data['command'] ?? []) ?: null;
        }
        $old = ['digest' => $image->digest, 'port' => $image->container_port, 'command' => $image->command ?? []];
        $image->update($changes);
        $rolled = $image->digest !== $old['digest'] || $image->container_port !== $old['port'] || ($image->command ?? []) !== $old['command'];
        $jobs = $rolled ? ContainerImages::roll($image, $old['digest'], $this->jobs) : [];
        Audit::record($request, 'Changed container image', $image->name.($image->digest !== $old['digest'] ? ": {$image->tag}" : ''), $image->customer_id);

        return response()->json([
            'image' => self::present($image->fresh('customer')->loadCount('websites')),
            'jobs' => JobResource::collection($jobs),
        ], $jobs ? 202 : 200);
    }

    public function destroy(Request $request, string $id): Response
    {
        $image = $this->visible($request)->findOrFail($id);
        abort_if(Website::where('image_id', $image->id)->exists(), 409, 'A website uses this image. Change the runtime of the website first.');
        // A website that used the image before cannot go back to it.
        Website::where('previous_image_id', $image->id)->update(['previous_image_id' => null, 'previous_image_tag' => null]);
        $image->delete();
        Audit::record($request, 'Removed container image', $image->name, $image->customer_id);

        return response()->noContent();
    }

    /** True when the user can add an image: an administrator, a reseller, or a plan with the switch. */
    private static function canAdd(User $user): bool
    {
        return $user->isAdministrator() || $user->role === Role::Reseller
            || (bool) $user->customer?->plan?->allows(ContainerImages::FEATURE);
    }

    private static function refuseSuspended(?Customer $customer): void
    {
        abort_if($customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');
    }

    /** The HTTP port and the start command of the image. The agent checks the same limits. */
    private static function runRules(): array
    {
        return [
            'containerPort' => ['sometimes', 'integer', 'between:1,65535'],
            'command' => ['sometimes', 'nullable', 'array', 'max:'.InputRules::MAX_COMMAND_ARGUMENTS],
            'command.*' => ['string', Input::rule('commandArgument')],
        ];
    }

    /** The sign-in to a private registry. An empty user name removes the sign-in. */
    private static function loginRules(): array
    {
        return [
            'registryUsername' => ['sometimes', 'nullable', 'string', Input::rule('registryUser')],
            'registryPassword' => ['sometimes', 'string', Input::rule('registryPassword')],
        ];
    }

    /**
     * The sign-in of a request, with the sign-in that the image has. A new user name needs a
     * password. The password of the image stays when the request gives no new password.
     *
     * @return array{username: string, password: string}|null
     */
    private static function login(array $data, ?Image $image): ?array
    {
        $username = array_key_exists('registryUsername', $data) ? $data['registryUsername'] : $image?->registry_username;
        if ($username === null || $username === '') {
            if (isset($data['registryPassword'])) {
                throw ValidationException::withMessages(['registryUsername' => 'Enter the user name for the password.']);
            }

            return null;
        }
        $password = $data['registryPassword'] ?? ($username === $image?->registry_username ? $image?->registry_password : null);
        if ($password === null || $password === '') {
            throw ValidationException::withMessages(['registryPassword' => 'Enter the password or the token of the registry.']);
        }

        return ['username' => $username, 'password' => $password];
    }

    /** The digest of the tag in the registry, or a validation error with the reason. */
    private function digest(string $reference, string $tag, ?array $login): string
    {
        try {
            return $this->registry->digest($reference, $tag, $login);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages([str_contains($e->getMessage(), 'sign-in') ? 'registryPassword' : 'reference' => $e->getMessage()]);
        }
    }

    public static function present(Image $i): array
    {
        return [
            'id' => $i->id,
            'customerId' => $i->customer_id,
            'customerName' => $i->customer?->name,
            'name' => $i->name,
            'reference' => $i->reference,
            'tag' => $i->tag,
            'digest' => $i->digest,
            'containerPort' => $i->container_port ?? 8080,
            'command' => $i->command ?? [],
            // The API never gives the password.
            'registryUsername' => $i->registry_username,
            'checkedAt' => $i->checked_at?->toIso8601String(),
            'websites' => $i->websites_count ?? $i->websites()->count(),
        ];
    }
}
