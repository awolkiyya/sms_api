<?php

namespace App\Providers;

use App\Models\User;

use App\Policies\UserPolicy;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        Schema::defaultStringLength(191);


        /*
        |--------------------------------------------------------------------------
        | Authorization Policies
        |--------------------------------------------------------------------------
        */

        Gate::policy(User::class, UserPolicy::class);

        /*
        |--------------------------------------------------------------------------
        | Login Rate Limiting
        |--------------------------------------------------------------------------
        */

        RateLimiter::for('login', function (Request $request) {

            $email = Str::lower(
                trim(
                    (string) $request->input('email')
                )
            );

            $ip = $request->ip();

            return [

                // Maximum 10 login requests per minute from one IP.
                Limit::perMinute(10)
                    ->by("login-ip:{$ip}"),

                // Maximum 5 login requests per minute for one account.
                Limit::perMinute(5)
                    ->by("login-account:{$email}"),
            ];
        });

        /*
        |--------------------------------------------------------------------------
        | Password Reset OTP Rate Limiting
        |--------------------------------------------------------------------------
        */

        RateLimiter::for('password-reset-otp', function (Request $request) {

            $phone = preg_replace(
                '/\D+/',
                '',
                (string) $request->input('phone_number')
            );

            $ip = $request->ip();

            return [

                // Maximum 5 OTP requests per minute from one IP.
                Limit::perMinute(5)
                    ->by("password-reset-otp-ip:{$ip}"),

                // Maximum 2 OTP requests per minute for one phone number.
                Limit::perMinute(2)
                    ->by("password-reset-otp-phone:{$phone}"),
            ];
        });

        /*
        |--------------------------------------------------------------------------
        | Password Reset OTP Verification Rate Limiting
        |--------------------------------------------------------------------------
        */

        RateLimiter::for('password-reset-verify', function (Request $request) {

            $phone = preg_replace(
                '/\D+/',
                '',
                (string) $request->input('phone_number')
            );

            $ip = $request->ip();

            return [

                // Maximum 10 verification attempts per minute from one IP.
                Limit::perMinute(10)
                    ->by("password-reset-verify-ip:{$ip}"),

                // Maximum 5 verification attempts per minute per phone number.
                Limit::perMinute(5)
                    ->by("password-reset-verify-phone:{$phone}"),
            ];
        });
    }
}
