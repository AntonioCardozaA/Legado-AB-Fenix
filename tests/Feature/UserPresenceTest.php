<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\UserPresence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserPresenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_login_and_logout_update_the_directory_without_changing_the_login_time_on_heartbeat(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->withRole(User::ROLE_ADMIN)->create();
        $employee = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $directory = route('admin.users.index', ['search' => $employee->email]);
        $status = route('admin.users.presence', ['ids' => [$employee->id]]);

        $this->getJson($status)->assertUnauthorized();
        $this->post(route('login'), ['email' => $employee->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
        $this->assertNull($employee->fresh()->ultimo_acceso);

        $login = $this->post(route('login'), ['email' => $employee->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $sessionCookie = config('session.cookie');
        $this->withCookie($sessionCookie, $login->getCookie($sessionCookie)->getValue());
        $loginAt = now()->toIso8601String();
        $this->assertSame($loginAt, $employee->fresh()->ultimo_acceso->toIso8601String());
        $this->getJson($status)->assertForbidden();

        $this->travel(30)->seconds();
        $this->post(route('presence.touch'), [], ['Accept' => 'application/json'])->assertNoContent();

        $this->actingAs($admin)->get($directory)
            ->assertOk()->assertSee('En línea')->assertSee('Último ingreso')->assertSee($loginAt);
        $this->getJson($status)->assertExactJson([
            'users' => [['id' => $employee->id, 'online' => true, 'last_login' => $loginAt]],
        ]);

        $this->actingAs($employee)->post(route('logout'))->assertRedirect('/');
        $this->actingAs($admin)->getJson($status)->assertExactJson([
            'users' => [['id' => $employee->id, 'online' => false, 'last_login' => $loginAt]],
        ]);
    }

    public function test_presence_expires_and_a_signed_out_session_cannot_revive_or_hide_another_session(): void
    {
        $employee = User::factory()->create();
        $presence = app(UserPresence::class);
        $presence->touch($employee, 'first-device');
        $presence->touch($employee, 'second-device');
        $presence->signOut($employee, 'first-device');

        $this->assertTrue((bool) $employee->newQuery()->withOnlineStatus()->find($employee->id)->is_online);

        $this->travel(UserPresence::ONLINE_SECONDS)->seconds();
        $presence->touch($employee, 'first-device');
        $this->assertFalse((bool) $employee->newQuery()->withOnlineStatus()->find($employee->id)->is_online);

        $presence->touch($employee, 'second-device');
        $this->assertTrue((bool) $employee->newQuery()->withOnlineStatus()->find($employee->id)->is_online);

        $employee->update(['activo' => false]);
        $employee->update(['activo' => true]);
        $this->assertFalse((bool) $employee->newQuery()->withOnlineStatus()->find($employee->id)->is_online);
    }

    public function test_polling_does_not_extend_a_session_or_use_a_remember_me_cookie_to_restore_it(): void
    {
        config(['session.driver' => 'database', 'session.lifetime' => 1]);
        $this->freezeSecond();
        $admin = User::factory()->withRole(User::ROLE_ADMIN)->create();
        $sessionCookie = config('session.cookie');
        $rememberCookie = Auth::guard('web')->getRecallerName();
        $login = $this->post(route('login'), [
            'email' => $admin->email,
            'password' => 'password',
            'remember' => true,
        ])->assertRedirect('/dashboard');
        $sessionId = $login->getCookie($sessionCookie)->getValue();
        $lastActivity = DB::table('sessions')->where('id', $sessionId)->value('last_activity');
        $this->assertNotNull($lastActivity);

        $this->withCookie($sessionCookie, $sessionId)
            ->withCookie($rememberCookie, $login->getCookie($rememberCookie)->getValue())
            ->withHeader('Accept', 'application/json');

        $this->travel(45)->seconds();
        $this->post(route('presence.touch'))->assertNoContent()->assertCookieMissing($sessionCookie);
        $status = route('admin.users.presence', ['ids' => [$admin->id]]);
        $this->get($status)->assertOk()->assertCookieMissing($sessionCookie)->assertCookieMissing('XSRF-TOKEN');
        $this->assertEquals($lastActivity, DB::table('sessions')->where('id', $sessionId)->value('last_activity'));

        $this->travel(16)->seconds();
        Auth::forgetGuards();
        app('session.store')->flush();
        $this->get($status)->assertUnauthorized()->assertCookieMissing($sessionCookie);
        $this->assertSame($lastActivity, $admin->fresh()->ultimo_acceso->timestamp);
    }
}
