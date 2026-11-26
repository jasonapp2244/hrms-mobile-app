<?php

namespace Tests\Feature\Saas;

use App\Models\Company;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\SignupRequest;
use App\Models\User;
use App\Notifications\SignupCode;
use Illuminate\Support\Facades\Notification;

/**
 * Self-service sign-up with no free trial: confirm the email, and the company
 * exists pending payment — its owner can reach billing and nothing else.
 */
class SignupTest extends SaasTestCase
{
    private function form(array $overrides = []): array
    {
        return array_merge([
            'company_name' => 'Northwind Cleaning', 'name' => 'Olivia Carter',
            'email' => 'olivia.carter@example.com', 'password' => 'a-long-password',
            'timezone' => 'America/Chicago',
        ], $overrides);
    }

    /** Start a sign-up through the API and return [token, code]. */
    private function startViaApi(array $overrides = []): array
    {
        Notification::fake();

        $token = $this->postJson('/api/v1/signup', $this->form($overrides))
            ->assertCreated()->json('signup_token');

        $code = null;
        Notification::assertSentOnDemand(SignupCode::class, function (SignupCode $n) use (&$code) {
            $code = $n->code;

            return true;
        });

        return [$token, $code];
    }

    public function test_starting_creates_nothing_but_the_pending_request(): void
    {
        $this->startViaApi();

        $this->assertFalse(Company::where('name', 'Northwind Cleaning')->exists());
        $this->assertFalse(User::where('email', 'olivia.carter@example.com')->exists());
        $this->assertSame(1, SignupRequest::count());
    }

    public function test_the_right_code_creates_a_company_pending_payment_and_signs_the_owner_in(): void
    {
        [$token, $code] = $this->startViaApi();

        $res = $this->postJson('/api/v1/signup/confirm', [
            'signup_token' => $token, 'code' => $code, 'device_name' => 'Olivia phone',
        ])->assertOk()->assertJsonStructure(['token', 'user' => ['company' => ['status']]]);

        $res->assertJsonPath('user.company.status', Company::STATUS_PENDING)
            ->assertJsonPath('user.can.manage_billing', true);

        $company = Company::where('name', 'Northwind Cleaning')->firstOrFail();
        $owner = User::where('email', 'olivia.carter@example.com')->firstOrFail();

        $this->assertSame(Company::STATUS_PENDING, $company->status);
        $this->assertSame($owner->id, $company->owner_user_id);
        $this->assertTrue($owner->hasRole('admin'));
        $this->assertSame('America/Chicago', $company->timezone);

        // The starter rows a new customer needs before the first clock-in.
        $this->assertTrue(Office::where('company_id', $company->id)->exists());
        $this->assertSame(2, LeaveType::where('company_id', $company->id)->count());

        $this->assertSame(0, SignupRequest::count());

        // The new token reaches billing and nothing else until it pays.
        $bearer = ['Authorization' => 'Bearer ' . $res->json('token')];
        $this->getJson('/api/v1/billing', $bearer)->assertOk();
        $this->getJson('/api/v1/attendance/today', $bearer)->assertStatus(403)->assertJson(['error' => 'company_inactive', 'can_pay' => true]);
    }

    public function test_a_wrong_code_is_refused_and_counts_against_the_request(): void
    {
        [$token] = $this->startViaApi();

        $this->postJson('/api/v1/signup/confirm', [
            'signup_token' => $token, 'code' => '000000', 'device_name' => 'x',
        ])->assertStatus(422);

        $this->assertSame(1, SignupRequest::first()->attempts);
        $this->assertFalse(Company::where('name', 'Northwind Cleaning')->exists());
    }

    public function test_too_many_wrong_codes_burn_the_request(): void
    {
        [$token, $code] = $this->startViaApi();
        SignupRequest::first()->update(['attempts' => 5]);

        $this->postJson('/api/v1/signup/confirm', [
            'signup_token' => $token, 'code' => $code, 'device_name' => 'x',
        ])->assertStatus(422);
    }

    public function test_an_expired_code_is_refused(): void
    {
        [$token, $code] = $this->startViaApi();
        SignupRequest::first()->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/signup/confirm', [
            'signup_token' => $token, 'code' => $code, 'device_name' => 'x',
        ])->assertStatus(422);
    }

    public function test_an_email_that_already_has_an_account_is_told_to_sign_in(): void
    {
        $existing = $this->company();

        $this->postJson('/api/v1/signup', $this->form(['email' => $existing['admin']->email]))
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', __('api.signup_email_taken'));
    }

    public function test_a_non_us_timezone_is_refused(): void
    {
        $this->postJson('/api/v1/signup', $this->form(['timezone' => 'Asia/Tokyo']))
            ->assertStatus(422)->assertJsonValidationErrors('timezone');
    }

    public function test_the_web_sign_up_lands_the_owner_on_billing(): void
    {
        Notification::fake();

        $this->get(route('signup'))->assertOk()->assertSee('Create company account');

        $this->post(route('signup.start'), $this->form())->assertRedirect();
        $pending = SignupRequest::firstOrFail();

        $code = null;
        Notification::assertSentOnDemand(SignupCode::class, function (SignupCode $n) use (&$code) {
            $code = $n->code;

            return true;
        });

        $this->get(route('signup.verify', ['token' => $pending->token]))->assertOk()->assertSee($pending->email);

        $this->post(route('signup.confirm'), ['token' => $pending->token, 'code' => $code])
            ->assertRedirect(route('billing.show'));

        $this->assertAuthenticated();
        $this->get(route('dashboard'))->assertRedirect(route('billing.show'));
        $this->get(route('billing.show'))->assertOk()->assertSee('almost ready');
    }

    public function test_the_open_web_panel_link_signs_the_admin_in_once(): void
    {
        $c = $this->company();

        $url = $this->actingAs($c['admin'], 'sanctum')
            ->postJson('/api/v1/auth/panel-link')->assertOk()->json('url');

        // A fresh browser: nobody signed in on the web guard.
        $this->app['auth']->forgetGuards();

        $this->get($url)->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($c['admin'], 'web');

        auth('web')->logout();
        $this->get($url)->assertForbidden();
    }

    public function test_staff_cannot_ask_for_a_panel_link(): void
    {
        $c = $this->company();

        $this->actingAs($c['staff'], 'sanctum')->postJson('/api/v1/auth/panel-link')->assertForbidden();
    }
}
