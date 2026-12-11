<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthService
{
    /**
     * Authenticate the system administrator using Laravel sessions.
     *
     * @param array{
     *     email: string,
     *     password: string
     * } $credentials
     */
    public function login(array $credentials): User
    {
        $authenticated = Auth::guard('web')->validate([
            'email' => $credentials['email'],
            'password' => $credentials['password'],
        ]);

        if (! $authenticated) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $user = User::query()
            ->where('email', $credentials['email'])
            ->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->hasRole('SYSTEM_ADMIN', 'api')) {
            throw new AuthenticationException(
                'You are not authorized to access this application.'
            );
        }

        /*
         * This is the important step:
         * authenticate the user on the web session guard.
         */
        Auth::guard('web')->login($user);

        return $user;
    }

    /**
     * Get the authenticated administrator.
     */
    public function me(User $user): User
    {
        return $user->load([
            'roles.permissions',
        ]);
    }

    /**
     * Change the authenticated administrator's password.
     *
     * The User model's hashed cast handles password hashing.
     *
     * @param array{
     *     password: string
     * } $data
     */
    public function changePassword(User $user, array $data): void
    {
        $user->password = $data['password'];
        $user->save();

        // Revoke all existing Sanctum tokens.
        $user->tokens()->delete();
    }
}
