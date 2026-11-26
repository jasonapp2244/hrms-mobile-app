<?php

namespace App\Services;

use App\Models\Company;
use App\Models\SignupRequest;
use App\Models\User;
use App\Notifications\SignupCode;
use App\Support\Timezones;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Self-service company sign-up, shared by the app and the web panel.
 *
 * Two steps. `start` checks the form and mails a code; nothing is created.
 * `confirm` checks the code and only then creates the company — as
 * `pending_payment`, so the owner can sign in and reach the pay screen and
 * nothing else until Stripe confirms the first payment.
 */
class Signup
{
    public const CODE_MINUTES = 15;
    public const MAX_ATTEMPTS = 5;

    public function __construct(private CompanyProvisioner $provisioner) {}

    public function rules(): array
    {
        return [
            'company_name' => 'required|string|max:255',
            'name'         => 'required|string|max:255',
            'email'        => 'required|email:rfc|max:255',
            'password'     => ['required', 'string', Password::min(10)],
            'timezone'     => ['required', 'string', fn ($a, $v, $fail) => Timezones::isUs($v) || $fail(__('validation.in', ['attribute' => 'timezone']))],
        ];
    }

    /** Validate the form, mail a code. Returns the request token the confirm step needs. */
    public function start(array $input): SignupRequest
    {
        $data = Validator::make($input, $this->rules())->validate();
        $email = Str::lower(trim($data['email']));

        if (User::where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => __('api.signup_email_taken')]);
        }

        // One live request per address: a second "send code" replaces the first.
        SignupRequest::where('email', $email)->delete();

        $code = (string) random_int(100000, 999999);

        $request = SignupRequest::create([
            'token'      => (string) Str::uuid(),
            'email'      => $email,
            'payload'    => [
                'company_name' => $data['company_name'],
                'name'         => $data['name'],
                'password'     => Hash::make($data['password']),
                'timezone'     => $data['timezone'],
            ],
            'code_hash'  => Hash::make($code),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES),
        ]);

        Notification::route('mail', $email)->notify(new SignupCode(
            $code, $data['name'], $data['company_name'], self::CODE_MINUTES,
        ));

        return $request;
    }

    /** Check the code and create the company. Returns the owner, ready to sign in. */
    public function confirm(string $token, string $code): User
    {
        $request = SignupRequest::where('token', $token)->first();
        $fail = fn () => throw ValidationException::withMessages(['code' => __('api.signup_code_invalid')]);

        if (! $request || $request->expires_at->isPast() || $request->attempts >= self::MAX_ATTEMPTS) {
            $fail();
        }

        if (! Hash::check(preg_replace('/\D/', '', $code), $request->code_hash)) {
            $request->increment('attempts');
            $fail();
        }

        // The address may have been taken since the code was sent.
        if (User::where('email', $request->email)->exists()) {
            $request->delete();

            throw ValidationException::withMessages(['email' => __('api.signup_email_taken')]);
        }

        $p = $request->payload;

        $owner = $this->provisioner->create(
            ['name' => $p['company_name'], 'timezone' => $p['timezone'], 'email' => $request->email],
            ['name' => $p['name'], 'email' => $request->email, 'password' => $p['password'], 'hashed' => true],
            Company::STATUS_PENDING,
        );

        $request->delete();

        // The KEMP owner hears about every new sign-up.
        app(BillingNotifier::class)->signedUp($owner->company);

        return $owner;
    }
}
