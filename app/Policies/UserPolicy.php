<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /**
     * Determine whether the administrator can view users.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('users.view');
    }

    /**
     * Determine whether the administrator can view a user.
     */
    public function view(User $user, User $targetUser): bool
    {
        return $user->can('users.view');
    }

    /**
     * Determine whether the administrator can create users.
     */
    public function create(User $user): bool
    {
        return $user->can('users.create');
    }

    /**
     * Determine whether the administrator can update a user.
     */
    public function update(User $user, User $targetUser): bool
    {
        return $user->can('users.update');
    }

    /**
     * Determine whether the administrator can delete a user.
     */
    public function delete(User $user, User $targetUser): bool
    {
        // Prevent deleting the currently authenticated administrator.
        if ($user->is($targetUser)) {
            return false;
        }

        return $user->can('users.delete');
    }
}
