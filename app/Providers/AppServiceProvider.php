<?php

namespace App\Providers;

use App\Contracts\SmsGatewayInterface;
use App\Models\User;
use App\Modules\Sms\Gateways\DaguSmsGateway;
use App\Modules\Sms\Gateways\SimulatedSmsGateway;
use App\Policies\UserPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
        |--------------------------------------------------------------------------
        | SMS Gateway Binding
        |--------------------------------------------------------------------------
        |
        | Select the SMS gateway using SMS_DRIVER in the environment.
        |
        | Supported drivers:
        | - dagu       : Sends actual SMS through Dagu.
        | - simulation : Simulates SMS gateway responses.
        |
        */

        $this->app->bind(
            SmsGatewayInterface::class,
            function ($app): SmsGatewayInterface {

                return match (config('sms.gateway.driver')) {

                    'dagu' => $app->make(DaguSmsGateway::class),

                    'simulation' => $app->make(
                        SimulatedSmsGateway::class
                    ),

                    default => throw new InvalidArgumentException(
                        'Unsupported SMS driver: '
                        . config('sms.gateway.driver')
                    ),

                };
            }
        );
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
