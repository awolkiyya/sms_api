<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Resources\AuthUserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SessionService
{
    /**
     * Get the authenticated web user.
     */
    public function webUser(Request $request): array
    {
        $user = $request->user('web');

        if (! $user) {
            return [
                'user' => null,
            ];
        }

        $this->loadUserRelations($user);

        return [
            'user' => new AuthUserResource($user),
        ];
    }

    /**
     * Get current session information.
     */
    public function sessionInfo(Request $request): array
    {
        $user = $request->user('web');

        if (! $user) {
            return [
                'authenticated' => false,
                'user' => null,
            ];
        }

        $this->loadUserRelations($user);

        return [
            'authenticated' => true,
            'user' => new AuthUserResource($user),
        ];
    }

    /**
     * Check whether the current web session is authenticated.
     */
    public function isAuthenticated(Request $request): bool
    {
        return Auth::guard('web')->check();
    }

    /**
     * Load relationships required by the authenticated user.
     */
    private function loadUserRelations($user): void
    {
        $user->loadMissing([
            'roles.permissions',
        ]);
    }
}
