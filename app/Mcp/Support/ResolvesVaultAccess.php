<?php

namespace App\Mcp\Support;

use App\Models\User;
use Laravel\Mcp\Request;

trait ResolvesVaultAccess
{
    protected function access(Request $request): VaultAccess
    {
        $user = $request->user();

        return new VaultAccess($user instanceof User ? $user : null);
    }
}
