<?php

namespace App\Http\Controllers\Api;

use App\Services\Signup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * "Create company account" in the app, and the app's one-time hop into the
 * web panel. Extends AuthController for its sign-in response, so a confirmed
 * sign-up answers exactly like a login: a token and the `/auth/me` user.
 */
class SignupController extends AuthController
{
    /** Step 1: the form. Mails a code; creates nothing. */
    public function start(Request $request, Signup $signup): JsonResponse
    {
        $pending = $signup->start($request->only(['company_name', 'name', 'email', 'password', 'timezone']));

        return $this->ok([
            'signup_token' => $pending->token,
            'expires_in'   => Signup::CODE_MINUTES * 60,
            'message'      => __('api.signup_code_sent'),
        ], 201);
    }

    /**
     * Step 2: the code. Creates the company (pending payment) and signs the
     * owner in on this phone. Until Stripe confirms the first payment, that
     * token reaches `/auth/me`, sign-out and billing — nothing else.
     */
    public function confirm(Request $request, Signup $signup): JsonResponse
    {
        $data = $request->validate([
            'signup_token' => 'required|uuid',
            'code'         => 'required|string|max:12',
            'device_name'  => 'required|string|max:100',
            'device_id'    => 'nullable|string|max:100',
            'platform'     => 'nullable|string|max:20',
        ]);

        $owner = $signup->confirm($data['signup_token'], $data['code']);

        return $this->signIn($owner, $data['device_name']);
    }

    /**
     * "Open web panel" — a link that signs this admin into the browser once.
     *
     * Signed, two minutes, single use (the nonce is pulled from the cache on
     * first use), and only for the company's billing admins: it is a password
     * substitute and is kept as narrow as one.
     */
    public function panelLink(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user->can('manage-billing'), 403);

        $nonce = Str::random(40);
        Cache::put("panel-link:{$nonce}", $user->id, now()->addMinutes(2));

        return $this->ok([
            'url' => URL::temporarySignedRoute('panel.enter', now()->addMinutes(2), ['nonce' => $nonce]),
        ]);
    }
}
