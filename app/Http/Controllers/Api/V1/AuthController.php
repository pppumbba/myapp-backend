<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\ResetPasswordLink;
use App\Notifications\SetPasswordLink;
use App\Support\Customers;
use App\Support\SessionValues;
use App\Support\SignUpLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    /** Starts the token in a Forgot password link, telling it from an administrator's link. */
    private const RESET_PREFIX = 'r.';

    /** POST /register/link {email}: emails a link that opens the rest of sign-up (SignUpLinks). */
    public function signUpLink(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
        ]);
        SignUpLinks::send($data['email']);

        return response()->json(['message' => __('We sent a link to :email.', ['email' => $data['email']])]);
    }

    /** POST /register {name, email, password, password_confirmation, email_proof}: email_proof from the emailed link. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'password' => ['required', 'confirmed', Password::defaults()],
            'email_proof' => ['required', 'string'],
        ]);
        if (SignUpLinks::emailOf($data['email_proof']) !== Str::lower($data['email'])) {
            throw ValidationException::withMessages(['email' => __('This sign-up link has run out. Ask for a new one.')]);
        }

        $user = User::startAccount([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
        ]);
        // The code came to their inbox, so the address is theirs.
        $user->forceFill(['email_verified_at' => now()])->save();

        return response()->json(Customers::signedIn($user), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => __('Invalid credentials.')], 401);
        }

        // Custom session values (e.g. sessionemployeeid) are worked out once per login, in the customer.
        return response()->json(Customers::signedIn($user));
    }

    /**
     * POST /forgot-password {email}: emails a link to choose a new password (ResetPasswordLink),
     * good for an hour, at most one a minute. The answer is the same whether or not an account
     * uses the email, so it can't be used to find out who has one.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        try {
            PasswordBroker::broker('users')->sendResetLink($data, function (User $user, string $token) {
                $user->notify(new ResetPasswordLink(SetPasswordLink::url(self::RESET_PREFIX.$token, $user->email)));
            });
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['message' => __('If an account uses that email, a link to reset its password is on its way.')]);
    }

    /**
     * POST /set-password {token, email, password, password_confirmation}: the link in a
     * set-password email (see PasswordLinks) or a reset email (forgotPassword). Sets the
     * password, then signs in like a login.
     */
    public function setPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $save = function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)]);
            // The link came to their inbox, so the address is theirs.
            $user->email_verified_at ??= now();
            $user->save();
        };
        // Both kinds of link keep their token in the same table; a reset link's token starts with
        // RESET_PREFIX, so each is checked against its own broker's time limit (an hour, a week).
        $isReset = str_starts_with($data['token'], self::RESET_PREFIX);
        $status = $isReset
            ? PasswordBroker::broker('users')->reset(['token' => substr($data['token'], strlen(self::RESET_PREFIX))] + $data, $save)
            : PasswordBroker::broker('invites')->reset($data, $save);
        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => $isReset
                ? __('This link has expired or was already used. Ask for a new one from Forgot password.')
                : __('This link has expired or was already used. Ask your administrator for a new one.')]);
        }

        return response()->json(Customers::signedIn(User::where('email', $data['email'])->firstOrFail()));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        SessionValues::forget($request->user());

        return response()->json(['message' => __('Logged out.')]);
    }
}
