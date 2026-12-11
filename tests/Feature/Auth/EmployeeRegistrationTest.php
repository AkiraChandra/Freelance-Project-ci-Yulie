<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $paths = [];
        foreach (['*create_users_table.php', '*permission_tables.php', '*status_to_users_table.php', '*role_id_to_users_table.php', '*session_version_for_password_reset.php', '*employee_registration.php'] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern)));
        }
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true])->assertSuccessful();
        $this->withoutVite();
        config(['services.resend.key' => 'test', 'services.resend.from_email' => 'noreply@example.com']);
        Role::create(['name' => 'staff']);
    }

    public function test_registration_requires_email_verification_and_owner_approval(): void
    {
        $link = null;
        Http::fake(['https://api.resend.com/emails' => function ($request) use (&$link) {
            preg_match('~https?://\S+~', $request['text'], $matches);
            $link = $matches[0] ?? null;

            return Http::response(['id' => 'test']);
        }]);
        $credentials = ['email' => 'employee@example.com', 'password' => 'employee-password', 'role' => 'staff'];
        $this->post('/register', array_merge($credentials, [
            'name' => 'New Employee', 'password_confirmation' => 'employee-password',
            'status' => 'approved', 'role_id' => 999,
        ]))->assertRedirect('/login');
        $this->assertGuest();
        $employee = User::whereEmail($credentials['email'])->firstOrFail();
        $this->assertTrue($employee->hasRole('staff'));
        $ownerRole = Role::create(['name' => 'owner']);
        $owner = User::factory()->create(['role_id' => $ownerRole->id, 'status' => 'approved']);
        $owner->assignRole($ownerRole);
        foreach (['manager', 'accountant'] as $name) {
            $legacyRole = Role::create(['name' => $name]);
            $this->actingAs($owner)->from('/users/manage')
                ->post(route('users.assign-role', $employee), ['role_id' => $legacyRole->id])
                ->assertSessionHasErrors('role_id');
        }
        $accountingRole = Role::create(['name' => 'staff-accounting']);
        $this->post(route('users.assign-role', $employee), ['role_id' => $accountingRole->id])
            ->assertSessionHasNoErrors();
        $this->assertTrue($employee->fresh()->hasRole('staff-accounting'));
        $this->post(route('users.assign-role', $employee), ['role_id' => $employee->role_id])
            ->assertSessionHasNoErrors();
        $this->actingAs($owner)->get('/users/manage')->assertOk()->assertSee('Belum verifikasi email');
        $this->post(route('users.approve', $employee))->assertUnprocessable();
        $this->post('/logout');
        $this->from('/login')->post('/login', $credentials)->assertSessionHasErrors(['email' => 'Email Anda belum diverifikasi.']);
        $this->get($link.'&changed=1')->assertForbidden();
        $this->travel(61)->minutes();
        $this->get($link)->assertForbidden();
        $this->travelBack();
        $this->get($link)->assertRedirect('/login');
        $this->assertGuest();
        $this->from('/login')->post('/login', $credentials)->assertSessionHasErrors(['email' => 'Akun Anda menunggu persetujuan Owner.']);

        $this->actingAs($owner)->get('/users/manage')->assertOk()->assertSee('Menunggu persetujuan Owner');
        $this->post(route('users.approve', $employee))->assertRedirect();
        $this->post('/logout');
        $this->post('/login', $credentials)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($employee);
        $this->assertNotNull($employee->fresh()->last_login_at);
        $this->travel(2)->minutes();
        $this->get('/profile')->assertOk();
        $this->assertGreaterThan($employee->fresh()->last_login_at, $employee->fresh()->last_activity_at);
        $this->post(route('users.approve', $employee))->assertForbidden();
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $this->get('/register')->assertOk();
    }

    public function test_resend_rejects_an_unregistered_address_without_sending_email(): void
    {
        Http::fake();
        $form = route('registration.resend.form');

        $this->get('/login')->assertOk()->assertSee($form);
        $this->get($form)->assertOk()->assertSee('Kirim tautan verifikasi');
        $this->followingRedirects()->from($form)->post(route('registration.resend'), ['verification_email' => 'unknown@example.com'])
            ->assertOk()
            ->assertSee('Alamat email ini belum terdaftar.');

        Http::assertNothingSent();
    }

    public function test_approved_employee_must_reverify_after_changing_email(): void
    {
        $role = Role::findByName('staff');
        $employee = User::factory()->create([
            'role_id' => $role->id,
            'status' => 'approved',
        ]);
        $employee->forceFill(['self_registered' => true, 'approved_at' => now()])->save();
        $employee->assignRole($role);

        $email = 'updated@example.com';
        $this->actingAs($employee)->patch('/profile', ['name' => $employee->name, 'email' => $email])
            ->assertRedirect('/login');
        $this->assertGuest();
        $this->assertNull($employee->fresh()->email_verified_at);
        $this->assertNotNull($employee->fresh()->approved_at);
    }
}
