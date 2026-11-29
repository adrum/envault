<?php

namespace App\Console\Commands;

use Illuminate\Support\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes OAuth clients that MCP dynamic registration left behind.
 *
 * Every connection attempt (retries included) registers a fresh client that no
 * user owns. A client holding no live access token is one nobody is connected
 * through. Clients registered recently are kept, since one that has not
 * reached the token exchange yet has no token to find.
 */
class PruneOAuthClientsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'oauth:prune-clients
        {--days=7 : Only prune clients registered at least this many days ago}
        {--force : Actually delete. Without this the command only reports.}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete dynamically registered OAuth clients that hold no live tokens';

    public function handle(): int
    {
        $days = (int) $this->option('days');

        $stale = DB::table('oauth_clients')
            ->whereNull('owner_id')
            ->where('created_at', '<', Carbon::now()->subDays($days))
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('oauth_access_tokens')
                    ->whereColumn('oauth_access_tokens.client_id', 'oauth_clients.id')
                    ->where('oauth_access_tokens.revoked', false)
                    ->where(fn ($expiry) => $expiry
                        ->whereNull('oauth_access_tokens.expires_at')
                        ->orWhere('oauth_access_tokens.expires_at', '>', Carbon::now()));
            })
            ->get(['id', 'name', 'created_at']);

        if ($stale->isEmpty()) {
            $this->info("No OAuth clients older than {$days} day(s) are without a live token.");

            return self::SUCCESS;
        }

        $this->table(['Client', 'Name', 'Registered'], $stale->map(fn ($client) => [$client->id, $client->name, $client->created_at])->all());

        if (!$this->option('force')) {
            $this->comment("{$stale->count()} client(s) would be deleted. Re-run with --force.");

            return self::SUCCESS;
        }

        $ids = $stale->pluck('id')->all();

        // Refresh tokens hang off access tokens, so they go first.
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', DB::table('oauth_access_tokens')->whereIn('client_id', $ids)->select('id'))->delete();
        DB::table('oauth_access_tokens')->whereIn('client_id', $ids)->delete();
        DB::table('oauth_auth_codes')->whereIn('client_id', $ids)->delete();
        DB::table('oauth_clients')->whereIn('id', $ids)->delete();

        $this->info("Deleted {$stale->count()} client(s).");

        return self::SUCCESS;
    }
}
