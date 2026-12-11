<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $paths = glob(database_path('migrations/*password_reset*'));
        $paths[] = database_path('migrations/2014_10_12_000000_create_users_table.php');
        $paths[] = database_path('migrations/2019_12_14_000001_create_personal_access_tokens_table.php');
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true])->assertSuccessful();
        config([
            'app.url' => 'https://yulie.test',
            'services.resend.key' => 'test-key',
            'services.resend.from_email' => 'noreply@yulie.test',
        ]);
        Http::fake(['https://api.resend.com/emails' => Http::response(['id' => 'test-id'])]);
    }

    public function test_forgot_password_response_does_not_disclose_unknown_accounts(): void
    {
        $user = User::factory()->create();

        $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email])
            ->assertRedirect('/forgot-password')->assertSessionHasNoErrors();
        $status = session('status');
        $this->assertNotEmpty($status);

        $this->from('/forgot-password')->post('/forgot-password', ['email' => 'unknown@example.com'])
            ->assertRedirect('/forgot-password')->assertSessionHasNoErrors()->assertSessionHas('status', $status);
        Http::assertSentCount(1);
    }

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get('/forgot-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        $user = User::factory()->create();

        $url = $this->requestReset($user);
        $this->assertStringStartsWith('https://yulie.test/reset-password/', $url);
        Http::assertSent(fn ($request) => $request['to'] === [$user->email]
            && $request->hasHeader('Idempotency-Key')
            && str_contains($request['html'], 'Atur ulang password'));
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        $user = User::factory()->create();
        $this->get($this->requestReset($user))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        $user = User::factory()->create();
        $token = basename(parse_url($this->requestReset($user), PHP_URL_PATH));

        $data = [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ];

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email, 'token' => hash('sha256', $token)]);
        $this->post('/reset-password', $data)->assertSessionHasNoErrors()->assertRedirect(route('login'));
        $this->assertTrue(Hash::check($data['password'], $user->fresh()->password));
        $this->assertNotNull($user->fresh()->session_version);
        $this->post('/reset-password', $data)->assertSessionHasErrors('email');
    }

    public function test_expired_link_redirects_to_a_new_request(): void
    {
        $user = User::factory()->create();
        $url = $this->requestReset($user);
        DB::table('password_reset_tokens')->where('email', $user->email)->update(['created_at' => now()->subMinutes(30)]);

        $this->get($url)->assertRedirect(route('password.request'))->assertSessionHasErrors('email');
    }

    public function test_session_from_before_reset_is_rejected(): void
    {
        $user = User::factory()->create();
        $token = basename(parse_url($this->requestReset($user), PHP_URL_PATH));
        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('login'));

        $this->actingAs($user->fresh())->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function requestReset(User $user): string
    {
        $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        $request = Http::recorded()->last()[0];
        preg_match('~https://\S+~', $request['text'], $matches);

        return $matches[0];
    }
}
