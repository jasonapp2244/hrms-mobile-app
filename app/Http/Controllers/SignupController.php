<?php

namespace App\Http\Controllers;

use App\Models\SignupRequest;
use App\Models\User;
use App\Services\Signup;
use App\Support\Timezones;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * "Create company account" on the web panel's sign-in page, and the landing
 * end of the app's one-time "Open web panel" link.
 */
class SignupController extends Controller
{
    public function show()
    {
        return view('auth.signup', ['timezones' => Timezones::grouped()]);
    }

    public function start(Request $request, Signup $signup)
    {
        $pending = $signup->start($request->only(['company_name', 'name', 'email', 'password', 'timezone']));

        return redirect()->route('signup.verify', ['token' => $pending->token])
            ->with('status', __('api.signup_code_sent'));
    }

    public function showVerify(Request $request)
    {
        $pending = SignupRequest::where('token', $request->query('token'))->first();

        abort_unless($pending, 404);

        return view('auth.signup-verify', ['token' => $pending->token, 'email' => $pending->email]);
    }

    public function verify(Request $request, Signup $signup)
    {
        $data = $request->validate([
            'token' => 'required|uuid',
            'code'  => 'required|string|max:12',
        ]);

        $owner = $signup->confirm($data['token'], $data['code']);

        Auth::guard('web')->login($owner);
        $request->session()->regenerate();

        return redirect()->route('billing.show');
    }

    /** The app's "Open web panel" link lands here. See Api\SignupController::panelLink. */
    public function enter(Request $request)
    {
        $userId = Cache::pull('panel-link:' . $request->query('nonce'));
        $user = $userId ? User::find($userId) : null;

        abort_unless($user && $user->is_active !== false, 403, 'This link has expired. Open the web panel from the app again.');

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }
}
