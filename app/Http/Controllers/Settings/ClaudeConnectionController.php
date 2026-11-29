<?php

namespace App\Http\Controllers\Settings;

use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class ClaudeConnectionController extends Controller
{
    /**
     * How to connect Claude to the Envault MCP server, and the connections
     * this person has already approved.
     */
    public function index(Request $request): Response
    {
        $connections = Passport::token()->newQuery()
            ->where('user_id', $request->user()->id)
            ->where('revoked', false)
            ->where('expires_at', '>', Carbon::now())
            ->with('client:id,name')
            ->get()
            ->groupBy('client_id')
            ->map(fn ($tokens, $clientId) => [
                'client_id' => $clientId,
                'name' => $tokens->first()->client->name ?? 'Unknown client',
                'scopes' => $tokens->pluck('scopes')->flatten()->unique()->values()->all(),
                'connected_at' => $tokens->min('created_at')?->toIso8601String(),
                'last_refreshed_at' => $tokens->max('created_at')?->toIso8601String(),
            ])
            ->values();

        return Inertia::render('settings/claude', [
            'mcpUrl' => route('mcp.server'),
            'connections' => $connections,
        ]);
    }

    /**
     * Revoke every access and refresh token this person holds for one client.
     * Passport checks `revoked` on every request, so this takes effect at once.
     */
    public function destroy(Request $request, string $clientId): RedirectResponse
    {
        $tokenIds = Passport::token()->newQuery()
            ->where('user_id', $request->user()->id)
            ->where('client_id', $clientId)
            ->pluck('id');

        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
        Passport::token()->newQuery()->whereKey($tokenIds)->update(['revoked' => true]);

        toastSuccess('Connection revoked.');

        return back();
    }
}
