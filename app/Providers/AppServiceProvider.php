<?php

namespace App\Providers;

use App\Models\App;
use App\Models\User;
use App\Models\Variable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use App\Support\McpTokenScope;
use Laravel\Passport\Passport;
use App\Support\CliEnvironment;
use Laravel\Mcp\Server\Registrar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Event;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Database\Eloquent\Relations\Relation;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureSecureUrls();
        $this->configureMorphMap();
        $this->configureGates();
        $this->configureRateLimiting();
        $this->configureMcpOAuth();

        Date::setToStringFormat(DATE_ATOM);

        Model::preventLazyLoading(!$this->app->environment('production'));

        Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
            $event->extendSocialite('laravelpassport', \SocialiteProviders\LaravelPassport\Provider::class);
        });
    }

    protected function configureSecureUrls()
    {
        // Determine if HTTPS should be enforced
        $enforceHttps = ($this->app->environment(['production', 'staging', 'development']) || strpos(config('app.url'), 'https') === 0)
            && !$this->app->runningUnitTests();

        // Force HTTPS for all generated URLs
        if ($enforceHttps) {
            URL::forceHttps();
            URL::useOrigin(config('app.url'));

            // Ensure proper server variable is set
            $this->app['request']->server->set('HTTPS', 'on');
            // Set up global middleware for security headers
            config('secure-headers.hsts.enable', true);
            config('secure-headers.csp.upgrade-insecure-requests', true);
        }
    }

    /**
     * Configure the morph map for polymorphic relationships.
     */
    protected function configureMorphMap(): void
    {
        Relation::enforceMorphMap([
            'app' => App::class,
            'user' => User::class,
            'variable' => Variable::class,
        ]);
    }

    /**
     * Configure authorization gates.
     */
    protected function configureGates(): void
    {
        Gate::define('administrate', function (User $user): bool {
            return $user->isAdminOrOwner();
        });
    }

    /**
     * Configure API rate limiting.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->id ?: $request->ip()));
    }

    /**
     * Configure the Passport OAuth server that MCP clients (Claude Code,
     * Claude Desktop, claude.ai) authenticate against.
     *
     * A grant reaches every app its user can see; the consent screen says so.
     */
    protected function configureMcpOAuth(): void
    {
        Passport::tokensExpireIn(CarbonImmutable::now()->addDays(30));
        Passport::refreshTokensExpireIn(CarbonImmutable::now()->addDays(60));

        // laravel/mcp only knows `mcp:use`; it stays as an alias for read + write
        // (see App\Support\McpTokenScope).
        Passport::tokensCan([
            Registrar::OAUTH_SCOPE => 'Look up apps and flag secrets for rotation',
            McpTokenScope::READ => 'Look up apps, variable keys and rotation flags',
            McpTokenScope::WRITE => 'Flag secrets for rotation',
            CliEnvironment::SCOPE => 'Read the variable values of every app you can see, to sync them to this computer',
            CliEnvironment::PROPOSE_SCOPE => 'Propose changes to variables, which someone approves in Envault before they apply',
            CliEnvironment::WRITE_SCOPE => 'Create environments and variables, and save new values, in apps you can edit',
        ]);

        // Passport ships no consent screen; without one /oauth/authorize fails at
        // the exact step where the person approves.
        Passport::authorizationView(function (array $parameters) {
            $requestedScopeIds = collect($parameters['scopes'])->map(fn ($scope): string => $scope->id);

            return inertia('auth/oauth-authorize', [
                'client' => ['name' => $parameters['client']->name],
                'scopes' => collect($parameters['scopes'])
                    ->map(fn ($scope): array => ['id' => $scope->id, 'description' => $scope->description])
                    ->values()
                    ->all(),
                'canReduceToReadOnly' => $requestedScopeIds->intersect([Registrar::OAUTH_SCOPE, McpTokenScope::WRITE])->isNotEmpty()
                    && $requestedScopeIds->intersect(CliEnvironment::SCOPES)->isEmpty(),
                'readsValues' => $requestedScopeIds->intersect(CliEnvironment::SCOPES)->isNotEmpty(),
                'valuesRefused' => $requestedScopeIds->intersect(CliEnvironment::SCOPES)->isNotEmpty()
                    && !CliEnvironment::mayReadValues($parameters['client']->getKey()),
                'action' => '/oauth/authorize',
                'userCode' => null,
                'canAllowWrites' => false,
                'authToken' => $parameters['authToken'],
                'csrfToken' => csrf_token(),
            ])->toResponse(request());
        });

        // The device flow, which `envault login` uses: the person types (or
        // follows a link with) the code the CLI shows, then approves it here.
        Passport::deviceUserCodeView(fn (array $parameters) => inertia('auth/oauth-device', [
            'userCode' => old('user_code', $parameters['request']->query('user_code')),
            'status' => session('status'),
        ])->toResponse(request()));

        Passport::deviceAuthorizationView(function (array $parameters) {
            $readsValues = collect($parameters['scopes'])->contains(fn ($scope): bool => in_array($scope->id, CliEnvironment::SCOPES, true));

            return inertia('auth/oauth-authorize', [
                'client' => ['name' => $parameters['client']->name],
                // Write access is offered as a choice (read only, propose, or
                // change directly), not listed as granted.
                'canAllowWrites' => collect($parameters['scopes'])->contains(fn ($scope): bool => in_array($scope->id, [CliEnvironment::WRITE_SCOPE, CliEnvironment::PROPOSE_SCOPE], true)),
                'scopes' => collect($parameters['scopes'])
                    ->reject(fn ($scope): bool => in_array($scope->id, [CliEnvironment::WRITE_SCOPE, CliEnvironment::PROPOSE_SCOPE], true))
                    ->map(fn ($scope): array => ['id' => $scope->id, 'description' => $scope->description])
                    ->values()
                    ->all(),
                'canReduceToReadOnly' => false,
                'readsValues' => $readsValues,
                'valuesRefused' => $readsValues && !CliEnvironment::mayReadValues($parameters['client']->getKey()),
                'action' => '/oauth/device/authorize',
                'userCode' => $parameters['request']->query('user_code'),
                'authToken' => $parameters['authToken'],
                'csrfToken' => csrf_token(),
            ])->toResponse(request());
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
