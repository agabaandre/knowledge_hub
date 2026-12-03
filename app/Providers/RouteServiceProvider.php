<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware(['api', 'installed', 'prerequisites'])
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware(['web'])
                ->namespace($this->namespace)
                ->group(base_path('routes/install.php'));

            Route::middleware(['web', 'installed', 'prerequisites'])
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });
        
        // Rate limiting for web routes (more lenient for SEO bots)
        RateLimiter::for('web', function (Request $request) {
            $userAgent = strtolower($request->header('User-Agent', ''));
            
            // Check if it's a legitimate search engine bot
            $allowedBots = ['googlebot', 'bingbot', 'slurp', 'duckduckbot', 'baiduspider', 'yandexbot'];
            $isSEO = false;
            foreach ($allowedBots as $bot) {
                if (strpos($userAgent, $bot) !== false) {
                    $isSEO = true;
                    break;
                }
            }
            
            // More lenient rate limit for SEO bots
            if ($isSEO) {
                return Limit::perMinute(300)->by($request->ip());
            }
            
            // Standard rate limit for regular users
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('oauth', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Credential endpoints (login, register, social-login, forgot-password,
        // refresh): 30/min per IP — offices behind one NAT share this bucket,
        // so it must fit a building full of staff while still stopping bursts —
        // plus a strict 5/min per target email against credential stuffing.
        RateLimiter::for('auth', function (Request $request) {
            $limits = [Limit::perMinute(30)->by('auth-ip:'.$request->ip())];

            // The strict per-email limit protects EXISTING accounts (login,
            // password reset). Registration keeps only the per-IP cap: a
            // visitor correcting form errors shouldn't hit a 429 page that
            // throws away everything they typed.
            $isRegistration = $request->is('registration') || $request->is('api/register');
            $email = strtolower(trim((string) $request->input('email', '')));
            if ($email !== '' && ! $isRegistration) {
                $limits[] = Limit::perMinute(5)->by('auth-email:'.sha1($email));
            }

            return $limits;
        });
    }
}
