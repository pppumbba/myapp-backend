<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomerUser;
use App\Models\Role;
use App\Models\User;
use App\Support\Access;
use App\Support\Customers;
use App\Support\CustomerSchema;
use App\Support\DbDialect;
use App\Support\PasswordLinks;
use App\Support\RoleLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Admins see every user, add people, and decide which roles each has. */
class UserController extends Controller
{
    /**
     * POST /users {name, email, role_ids}: adds a person to this customer with these roles and
     * emails them a link to set their password. Someone already here is refused. Someone with an
     * account elsewhere joins in the single edition; in the many-customer one they get an invite
     * code instead, so nobody is put in a customer without saying yes.
     *
     * @return JsonResponse 201 {user, email_sent, link: the set-password link when the email failed}
     */
    public function store(Request $request): JsonResponse
    {
        $admin = $request->user();
        Access::requireAdmin($admin);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);
        $customer = CustomerSchema::current() ?? Customers::only();
        abort_unless($customer, 409, __('Pick a customer.'));
        $email = Str::lower(trim($data['email']));

        $user = User::where('email', $email)->first();
        if ($user && $user->isIn($customer)) {
            throw ValidationException::withMessages(['email' => __(':email already has access here.', ['email' => $email])]);
        }
        if ($user && ! Customers::single()) {
            throw ValidationException::withMessages(['email' => __('This person already has an account. Give them an invite code instead.')]);
        }
        // A password nobody knows until they set theirs from the email.
        $user ??= User::startAccount(['name' => trim($data['name']), 'email' => $email, 'password' => Str::random(40)]);
        CustomerUser::create(['customer_id' => $customer->id, 'user_id' => $user->id, 'joined_at' => now()]);

        $roleIds = array_values(array_unique(array_map('intval', $data['role_ids'] ?? [])));
        $user->roles()->sync($roleIds);
        $user->forgetRoles();
        foreach ($roleIds as $roleId) {
            RoleLog::users($roleId, [$user->id], [], $admin);
        }

        return response()->json([
            'user' => $user->load('roles:id,code,name')->only(['id', 'name', 'email', 'avatar', 'created_at', 'roles']),
            ...PasswordLinks::send($user, $admin),
        ], 201);
    }

    /**
     * POST /users/{user}/password-link: emails someone here a new link to set their password (a
     * lost or run-out one; the old link stops working).
     *
     * @return JsonResponse {email_sent, link: the set-password link when the email failed}
     */
    public function passwordLink(Request $request, User $user): JsonResponse
    {
        Access::requireAdmin($request->user());
        $customer = CustomerSchema::current() ?? Customers::only();
        abort_unless($customer && $user->isIn($customer), 404);

        return response()->json(PasswordLinks::send($user, $request->user()));
    }

    /** GET /users?search=: everyone, with their roles. */
    public function index(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $search = trim((string) $request->query('search', ''));

        return response()->json(User::inCurrentCustomer()->with('roles:id,code,name')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', DbDialect::like(), "%{$search}%")->orWhere('email', DbDialect::like(), "%{$search}%")))
            ->orderBy('name')
            ->paginate(50, ['id', 'name', 'email', 'avatar', 'created_at']));
    }

    /**
     * PUT /users/{user}/roles {role_ids}: replaces the user's roles. The last admin can't lose
     * the admin role, so there is always someone who can hand out roles.
     */
    public function roles(Request $request, User $user): JsonResponse
    {
        Access::requireAdmin($request->user());
        $data = $request->validate([
            'role_ids' => ['present', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);

        $admin = Role::where('code', Role::ADMIN)->first();
        $losesAdmin = $admin && $user->isAdmin() && ! in_array($admin->id, array_map('intval', $data['role_ids']), true);
        abort_if($losesAdmin && $admin->userIds()->count() <= 1, 422, 'There has to be at least one administrator.');

        $changes = $user->roles()->sync($data['role_ids']);
        $user->forgetRoles();
        foreach ($changes['attached'] as $roleId) {
            RoleLog::users((int) $roleId, [$user->id], [], $request->user());
        }
        foreach ($changes['detached'] as $roleId) {
            RoleLog::users((int) $roleId, [], [$user->id], $request->user());
        }

        return response()->json($user->load('roles:id,code,name')->only(['id', 'name', 'email', 'roles']));
    }
}
