<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use App\Services\MHService;
use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\Gate;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
        $this->app->singleton(MHService::class, function ($app) {
            return new MHService();
        });

    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        // Roles: admin (everything), emisor (emit + clients/items), lectura (read only).
        Gate::define('admin', fn ($user) => $user->role === 'admin');
        Gate::define('emitir', fn ($user) => in_array($user->role, ['admin', 'emisor'], true));
        // A quote's public link: viewing vs answering, counted per IP and link (unnamed throttles share one counter per IP).
        RateLimiter::for('cotizacion-ver', fn (Request $r) => Limit::perMinute(30)->by('ver|'.$r->ip().'|'.$r->route('token')));
        RateLimiter::for('cotizacion-responder', fn (Request $r) => Limit::perMinute(5)->by('resp|'.$r->ip().'|'.$r->route('token')));
        // Per email+IP, plus a per-email cap so rotating IPs can't brute-force one account.
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by(strtolower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute(10)->by(strtolower((string) $r->input('email'))),
        ]);
        
    }
}
