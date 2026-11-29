<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The team of the own account of the user: the other users of the same customer, or the other
 * administrators of the provider. A manager adds members, changes their team roles and removes
 * them (docs/security.md#team-roles).
 *
 * Obey these rules:
 *
 * - A user cannot give a role with more scopes than its own token, and cannot change a member
 *   who has more scopes (the rule of CF-02 for tokens).
 * - Each account keeps at least one manager.
 * - A change to the administrators needs a sign-in session, the password and, when TOTP is on,
 *   a code (audit finding F09).
 * - A new role removes the sessions and the API tokens of the member, so the old scopes stop.
 */
class TeamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $this->members($user)->orderBy('name')->orderBy('id')->get()->map(fn (User $u) => self::present($u)),
            // The roles that a member of this account can have.
            'roles' => array_map(fn (TeamRole $r) => ['value' => $r->value, 'label' => $r->label(), 'description' => $r->description()], TeamRole::for($user->role)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        UserController::normalEmail($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'teamRole' => ['required', Rule::in(array_map(fn (TeamRole $r) => $r->value, TeamRole::for($user->role)))],
        ]);
        $role = TeamRole::from($data['teamRole']);
        $this->refuseWider($request, $role);
        $this->confirmForAdministrators($request);
        [$member, $password] = UserController::make($data['name'], $data['email'], $user->customer);
        $member->forceFill(['team_role' => $role])->save();
        Audit::record($request, $user->isAdministrator() ? 'Created administrator' : 'Added team member', "{$member->email} ({$role->label()})", $user->customer_id);

        return response()->json(self::present($member) + ['temporaryPassword' => $password], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $member = $this->find($user, $id);
        $data = $request->validate([
            'teamRole' => ['required', Rule::in(array_map(fn (TeamRole $r) => $r->value, TeamRole::for($user->role)))],
        ]);
        $role = TeamRole::from($data['teamRole']);
        abort_if($member->id === $user->id, 403, 'You cannot change your own team role. Ask a different manager.');
        $this->refuseWider($request, $member->team_role);
        $this->refuseWider($request, $role);
        $this->keepManager($user, $member, $role);
        $this->confirmForAdministrators($request);
        if ($member->team_role !== $role) {
            DB::transaction(function () use ($member, $role) {
                $member->forceFill(['team_role' => $role])->save();
                // The sessions and the tokens of the member have the scopes of the old role.
                $member->tokens()->delete();
            });
            Audit::record($request, $user->isAdministrator() ? 'Changed role of administrator' : 'Changed team role', "{$member->email} ({$role->label()})", $user->customer_id);
        }

        return response()->json(self::present($member->fresh()));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $member = $this->find($user, $id);
        abort_if($member->id === $user->id, 403, 'You cannot remove your own user.');
        $this->refuseWider($request, $member->team_role);
        $this->keepManager($user, $member, null);
        $this->confirmForAdministrators($request);
        DB::transaction(function () use ($member) {
            $member->tokens()->delete();
            $member->delete();
        });
        Audit::record($request, $user->isAdministrator() ? 'Deleted administrator' : 'Removed team member', $member->email, $user->customer_id);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    public static function present(User $u): array
    {
        return UserController::present($u);
    }

    /** The users of the account of the user. The users of plugins are not members. */
    private function members(User $user): Builder
    {
        return User::query()->whereNull('plugin_id')
            ->when($user->customer_id === null, fn (Builder $q) => $q->whereNull('customer_id'), fn (Builder $q) => $q->where('customer_id', $user->customer_id));
    }

    private function find(User $user, int $id): User
    {
        return $this->members($user)->findOrFail($id);
    }

    /** The scopes of the role must be scopes of the token of the request. */
    private function refuseWider(Request $request, TeamRole $role): void
    {
        $token = $request->user()->currentAccessToken();
        $wider = array_filter($role->scopes($request->user()->role), fn (string $scope) => ! AuthController::tokenHas($token, $scope));
        abort_if($wider !== [], 403, "Only a user with all the scopes of the role {$role->label()} can give or change it.");
    }

    /** Each account keeps at least one manager. */
    private function keepManager(User $user, User $member, ?TeamRole $role): void
    {
        if ($member->team_role !== TeamRole::Manager || $role === TeamRole::Manager) {
            return;
        }
        $others = $this->members($user)->where('id', '!=', $member->id)->where('team_role', TeamRole::Manager->value)->exists();
        abort_unless($others, 409, 'The account must keep at least one manager. Make a different member a manager first.');
    }

    /** Audit finding F09: a change to the administrators needs a sign-in session and the identity of the user. */
    private function confirmForAdministrators(Request $request): void
    {
        if ($request->user()->role !== Role::Administrator) {
            return;
        }
        abort_unless(AuthController::isSession($request), 403, 'Sign in to the panel to change administrators. An API token cannot change them.');
        AuthController::confirmIdentity($request);
    }
}
