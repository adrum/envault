<?php

namespace App\Mcp\Support;

use App\Models\App;
use App\Models\User;
use App\Models\Variable;
use App\Models\Environment;
use App\Models\RotationRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Scopes every MCP lookup to what the signed-in person can see in the web
 * app, and shapes models into payloads that never contain secret values.
 *
 * With no user (the local stdio server, which only someone with shell access
 * to the server can run) reads see every app and writes are refused.
 */
class VaultAccess
{
    public function __construct(public readonly ?User $user) {}

    /**
     * @return Builder<App>
     */
    public function apps(): Builder
    {
        $query = App::query();

        if ($this->user !== null && !$this->user->isAdminOrOwner()) {
            $query->whereIn('apps.id', DB::table('app_collaborators')->where('user_id', $this->user->id)->select('app_id'));
        }

        return $query;
    }

    /**
     * @return Builder<Variable>
     */
    public function variables(): Builder
    {
        return Variable::query()
            ->where('key', '!=', '')
            ->whereIn('app_id', $this->apps()->select('apps.id'));
    }

    /**
     * @return Builder<RotationRequest>
     */
    public function openRotationRequests(): Builder
    {
        return RotationRequest::query()
            ->open()
            ->whereIn('app_id', $this->apps()->select('apps.id'));
    }

    /**
     * Find an app by numeric id or slug.
     */
    public function findApp(int|string|null $identifier): ?App
    {
        if (blank($identifier)) {
            return null;
        }

        return $this->apps()
            ->where(fn (Builder $query) => is_numeric($identifier)
                ? $query->whereKey((int) $identifier)->orWhere('slug', (string) $identifier)
                : $query->where('slug', (string) $identifier))
            ->first();
    }

    /**
     * Find one of an app's environments by numeric id or slug.
     */
    public function findEnvironment(App $app, int|string|null $identifier): ?Environment
    {
        if (blank($identifier)) {
            return null;
        }

        return $app->environments()
            ->where(fn (Builder $query) => is_numeric($identifier)
                ? $query->whereKey((int) $identifier)->orWhere('slug', (string) $identifier)
                : $query->where('slug', (string) $identifier))
            ->first();
    }

    /**
     * @param  Collection<int, Variable>|iterable<Variable>  $variables
     * @return list<array<string, mixed>>
     */
    public static function describeVariables(iterable $variables): array
    {
        $described = [];

        foreach ($variables as $variable) {
            $described[] = self::describeVariable($variable);
        }

        return $described;
    }

    /**
     * @return array<string, mixed>
     */
    public static function describeVariable(Variable $variable): array
    {
        return [
            'variable_id' => $variable->id,
            'key' => $variable->key,
            'app' => $variable->app ? ['id' => $variable->app->id, 'name' => $variable->app->name, 'slug' => $variable->app->slug] : null,
            'environment' => $variable->environment ? ['id' => $variable->environment->id, 'label' => $variable->environment->label, 'slug' => $variable->environment->slug] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function describeRotationRequest(RotationRequest $request): array
    {
        return [
            'rotation_request_id' => $request->id,
            'reason' => $request->reason,
            'source' => $request->source->value,
            'flagged_at' => $request->created_at?->toIso8601String(),
            'flagged_by' => $request->requester?->name,
        ];
    }
}
