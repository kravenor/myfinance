<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Tetto generale delle API: largo per l'uso normale (le pagine fanno più chiamate in parallelo),
        // ferma i loop. Le rotte costose hanno un throttle proprio.
        // Le email riportano descrizioni importate dalla banca: niente link markdown o HTML costruiti da quel testo.
        Markdown::withSecuredEncoding();

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));

        // Have I Been Pwned riceve solo i primi 5 caratteri dello SHA-1 e, se non risponde, la password passa.
        // Fuori dalla produzione niente chiamate esterne (test e sviluppo).
        Password::defaults(fn () => $this->app->isProduction() ? Password::min(8)->uncompromised() : Password::min(8));

        // Gestione inviti. Il ruolo si assegna solo da console (`user:admin`).
        Gate::define('admin', fn (User $user): bool => $user->is_admin);

        // Il link di reset password punta alla rotta SPA del frontend.
        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            $base = rtrim((string) config('app.frontend_url'), '/');
            $email = method_exists($notifiable, 'getEmailForPasswordReset')
                ? $notifiable->getEmailForPasswordReset()
                : (string) $notifiable->getAttribute('email');

            return $base.'/reset-password?token='.$token.'&email='.urlencode($email);
        });
    }
}
