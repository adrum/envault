<?php

namespace App\Policies;

use App\Models\App;
use App\Models\User;

class AppPolicy
{
    public function create(User $user): bool
    {
        return $user->isAdminOrOwner();
    }

    public function view(User $user, App $app): bool
    {
        return $user->isAdminOrOwner() || $user->isAppCollaborator($app);
    }

    public function viewAll(User $user): bool
    {
        return $user->isAdminOrOwner();
    }

    public function update(User $user, App $app): bool
    {
        return $user->isAdminOrOwner();
    }

    public function delete(User $user, App $app): bool
    {
        return $user->isAdminOrOwner();
    }

    public function forceDelete(User $user, App $app): bool
    {
        return $user->isOwner();
    }

    public function restore(User $user, App $app): bool
    {
        return $user->isAdminOrOwner();
    }

    public function createVariable(User $user, App $app): bool
    {
        return $user->isAdminOrOwner() || $user->isAppAdmin($app);
    }

    /**
     * Anyone who can see an app may flag its variables for rotation.
     */
    public function flagRotation(User $user, App $app): bool
    {
        return $this->view($user, $app);
    }

    /**
     * Dismissing a flag needs the same rights as editing variables, so a
     * real leak cannot be waved away by a read-only collaborator.
     */
    public function dismissRotation(User $user, App $app): bool
    {
        return $this->createVariable($user, $app);
    }
}
