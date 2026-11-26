<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Sign-in for the platform owner's panel: password, then a mandatory second
 * factor.
 *
 * The password step does not sign anybody in. It parks the admin's id in the
 * session and moves to the code step; only a correct code calls
 * Auth::guard('platform')->login(). An admin with no authenticator yet is
 * shown the enrolment QR on the code step and confirms it with their first
 * code — so there is no window where a platform session exists on a password
 * alone.
 */
class AuthController extends Controller
{
    private const PENDING = 'platform.pending_id';

    public function showLogin()
    {
        return view('platform.auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $key = 'platform-login|' . strtolower($data['email']) . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many attempts. Try again in ' . RateLimiter::availableIn($key) . ' seconds.',
            ]);
        }

        $admin = PlatformAdmin::where('email', $data['email'])->first();

        if (! $admin || ! password_verify($data['password'], $admin->password)) {
            RateLimiter::hit($key, 300);

            throw ValidationException::withMessages(['email' => 'These credentials do not match.']);
        }

        RateLimiter::clear($key);
        $request->session()->put(self::PENDING, $admin->id);

        return redirect()->route('platform.two-factor');
    }

    public function showTwoFactor(Request $request)
    {
        $admin = $this->pending($request);

        return view('platform.auth.two-factor', [
            'admin'  => $admin,
            'enroll' => ! $admin->hasTwoFactor(),
            'uri'    => $admin->hasTwoFactor()
                ? null
                : Totp::provisioningUri(config('app.name') . ' Platform', $admin->email, $admin->two_factor_secret),
            'secret' => $admin->hasTwoFactor() ? null : $admin->two_factor_secret,
        ]);
    }

    public function verifyTwoFactor(Request $request)
    {
        $admin = $this->pending($request);
        $code = preg_replace('/\D/', '', (string) $request->input('code'));

        $key = 'platform-2fa|' . $admin->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Too many attempts. Sign in again in a few minutes.']);
        }

        if (strlen($code) !== 6 || ! Totp::verify($admin->two_factor_secret, $code)) {
            RateLimiter::hit($key, 300);

            throw ValidationException::withMessages(['code' => 'That code is not right. Check the time on your phone and try again.']);
        }

        RateLimiter::clear($key);

        if (! $admin->hasTwoFactor()) {
            $admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        }

        $request->session()->forget(self::PENDING);
        Auth::guard('platform')->login($admin);
        $request->session()->regenerate();
        $admin->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('platform.companies.index'));
    }

    public function logout(Request $request)
    {
        Auth::guard('platform')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('platform.login');
    }

    private function pending(Request $request): PlatformAdmin
    {
        $admin = PlatformAdmin::find($request->session()->get(self::PENDING));

        abort_unless($admin, 403, 'Sign in with your password first.');

        // Not enrolled and no secret yet — including one reset (emp:platform-admin)
        // while this page was open. Issue a fresh one so both the QR page and the
        // code check always have a secret to work with.
        if (! $admin->hasTwoFactor() && ! $admin->two_factor_secret) {
            $admin->forceFill(['two_factor_secret' => Totp::generateSecret()])->save();
        }

        return $admin;
    }
}
