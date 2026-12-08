<?php

namespace App\Providers;

use App\Models\Profile;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        Model::preventLazyLoading(! $this->app->isProduction());

        Paginator::defaultView('pagination::si-bank');

        RateLimiter::for('credentials', function (Request $request): array {
            $text = fn (mixed $value): string => is_string($value) ? $value : '';
            $phone = $text($request->input('phone', $request->input('phone_number')));
            $account = Profile::whereIn('phone_number', Profile::getPhoneVariations($phone))->value('id')
                ?? Profile::normalizePhoneNumber($phone);
            if ($request->routeIs('balance.change-pin')) {
                $account = $text($request->input('resident_id'));
            } elseif ($request->route()->getActionMethod() === 'register' && is_string($token = $request->input('token')) && $token !== '') {
                $account = 'invitation:'.hash('sha256', $token);
            } elseif ($request->routeIs('admin.password.update') || in_array($request->route()->getActionMethod(), ['changePin', 'requestWithdrawal', 'authorizeWithdrawal', 'updateProfile', 'deactivate', 'anonymize', 'issueWithdrawalKey', 'donate', 'updatePayoutAccount', 'verifyPayoutAccount'], true)) {
                $account = (string) ($request->user()?->id ?? $request->session()->get('resident_id', ''));
            }

            return [
                Limit::perMinute(30)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('account:'.$account),
            ];
        });

        RateLimiter::for('registrations', fn (Request $request): Limit => $request->filled('token')
            ? Limit::none()
            : Limit::perHour(10)->by('registration:'.$request->ip()));

        RateLimiter::for('withdrawals', fn (Request $request): Limit => Limit::perMinute(10)->by('withdrawal:'.$request->user()->id));

        Gate::define('admin-only', function (Profile $user) {
            return $user->role === 'admin';
        });

        Gate::define('officer-only', fn (Profile $user): bool => $user->role === 'officer');
    }
}
