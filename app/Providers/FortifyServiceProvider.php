<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Concerns\PasswordValidationRules;
use App\Http\Responses\PasswordResetLinkRequestedResponse;
use App\Models\User;
use App\Support\RateLimitClient;
use App\Support\RequestText;
use App\Support\StaffTwoFactor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    use PasswordValidationRules;

    /** Route name => its limiter, for the guest forms Fortify leaves without one. */
    private const array GUEST_FORM_LIMITS = [
        'register.store' => 'register',
        'password.email' => 'password-reset-link',
        'password.update' => 'password-reset',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The reset-link form answers alike whether or not the e-mail has an account.
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, PasswordResetLinkRequestedResponse::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, PasswordResetLinkRequestedResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureStaffTwoFactor();
    }

    /**
     * A code passed on the storefront two-factor challenge also satisfies
     * /cpanel (EnsureStaffHasTwoFactor). Confirming a new factor does not: it
     * proves the new secret, not the one the account already held.
     */
    private function configureStaffTwoFactor(): void
    {
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, static function (ValidTwoFactorAuthenticationCodeProvided $event): void {
            if ($event->user instanceof User) {
                StaffTwoFactor::markPassed($event->user);
            }
        });
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::authenticateUsing(static function (Request $request): ?User {
            $email = User::normalizeEmail(RequestText::of($request, Fortify::username()));
            $user = $email !== '' ? User::findByEmail($email) : null;

            // An anonymized account belongs to no one: it fails like a wrong
            // password, even while also suspended.
            if (! $user instanceof User || $user->isAnonymized() || ! Hash::check(RequestText::of($request, 'password'), (string) $user->password)) {
                return null;
            }

            if ($user->isSuspended()) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('Akunmu dinonaktifkan sementara.'),
                ]);
            }

            return $user;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'canRegister' => Features::enabled(Features::registration()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(function (Request $request) {
            $emailInput = $request->query('email');
            $email = is_string($emailInput) ? $emailInput : '';
            $token = $request->route('token');
            $user = $email !== '' && is_string($token) ? User::findByEmail($email) : null;
            $policyUser = $user && Password::tokenExists($user, $token) ? $user : null;

            return Inertia::render('auth/reset-password', [
                'email' => $email,
                'token' => is_string($token) ? $token : '',
                'passwordRules' => $this->newPasswordRule($policyUser)->toPasswordRulesString(),
            ]);
        });

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/register', [
            'passwordRules' => $this->newPasswordRule()->toPasswordRulesString(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by($request->session()->get('login.id')));

        // Local/testing needs headroom for browser E2E (multiple login journeys).
        $busyHost = app()->environment(['local', 'testing']);

        RateLimiter::for('login', static function (Request $request) use ($busyHost): array {
            $throttleKey = Str::transliterate(Str::lower(RequestText::of($request, Fortify::username())).'|'.RateLimitClient::key($request));
            $email = User::normalizeEmail(RequestText::of($request, Fortify::username()));
            $buckets = [Limit::perMinute($busyHost ? 60 : 5)->by($throttleKey)];

            // The account has its own budget, as in mobile-login: guesses spread
            // over many clients still count.
            if ($email !== '') {
                $buckets[] = Limit::perMinute($busyHost ? 60 : 10)->by('email:'.$email);
            }

            return $buckets;
        });

        // Counted per client, plus a ceiling for all guests behind one address
        // (RateLimitClient). On a busy host the ceiling never bites before the
        // client's own limit.
        $guestForm = static fn (Request $request, int $times, int $perAddress): array => RateLimitClient::limits(
            $request,
            Limit::perMinute($busyHost ? 60 : $times),
            $busyHost ? PHP_INT_MAX : $perAddress,
        );

        RateLimiter::for('register', static fn (Request $request): array => $guestForm($request, 10, 60));
        RateLimiter::for('password-reset', static fn (Request $request): array => $guestForm($request, 10, 60));
        RateLimiter::for('password-reset-link', static fn (Request $request): array => [
            ...$guestForm($request, 20, 60),
            // On the address, not the client: a new session buys no more mails to one inbox.
            Limit::perMinute($busyHost ? 60 : 5)->by(Str::lower(RequestText::of($request, 'email')).'|'.$request->ip()),
        ]);

        $this->throttleGuestAuthRoutes();
    }

    /**
     * Throttle the guest registration and password reset endpoints, which
     * Fortify leaves unthrottled by default. Fortify names its routes after it
     * added them, so they are found by name only once the names are read again;
     * cached routes were written with the throttle on them.
     */
    private function throttleGuestAuthRoutes(): void
    {
        $this->app->booted(function (): void {
            if ($this->app->routesAreCached()) {
                return;
            }

            $routes = Route::getRoutes();
            $routes->refreshNameLookups();

            foreach (self::GUEST_FORM_LIMITS as $name => $limiter) {
                $routes->getByName($name)?->middleware('throttle:'.$limiter);
            }
        });
    }
}
