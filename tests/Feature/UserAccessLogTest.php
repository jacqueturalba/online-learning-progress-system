<?php

use App\Models\User;
use App\Services\UserAccessLogRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function accessLogAccount(string $role, string $email): User
{
    return User::create(['name' => ucfirst(str_replace('_', ' ', $role)).' Account', 'email' => $email, 'password' => Hash::make('StrongPass123!'), 'role' => $role]);
}

it('records successful login and logout events for every supported role with request details', function () {
    foreach (['student', 'member', 'admin', 'super_admin'] as $role) {
        $user = accessLogAccount($role, $role.'-access@example.test');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/120.0 Windows NT 10.0'])
            ->postJson('/login', ['email' => $user->email, 'password' => 'StrongPass123!'])->assertOk();
        $this->assertDatabaseHas('user_access_logs', [
            'user_id' => $user->id, 'user_name' => $user->name, 'user_role' => $role,
            'event_type' => 'login', 'ip_address' => '203.0.113.8', 'user_agent' => 'Mozilla/5.0 Chrome/120.0 Windows NT 10.0',
        ]);
        $this->postJson('/logout')->assertOk();
        $this->assertDatabaseHas('user_access_logs', ['user_id' => $user->id, 'event_type' => 'logout']);
    }
});

it('records failed sign-ins by attempted identifier without associating a user or storing credentials', function () {
    $user = accessLogAccount('student', 'known-failed@example.test');
    $this->withHeaders(['User-Agent' => 'Test Browser'])
        ->postJson('/login', ['email' => $user->email, 'password' => 'never-store-this-password'])->assertUnprocessable();

    $row = DB::table('user_access_logs')->where('event_type', 'failed_login')->first();
    expect($row)->not->toBeNull();
    expect($row->user_id)->toBeNull();
    expect($row->user_name)->toBeNull();
    expect($row->user_role)->toBeNull();
    expect($row->attempted_identifier)->toBe($user->email);
    expect($row->user_agent)->toBe('Test Browser');
    expect(json_encode($row))->not->toContain('never-store-this-password');
});

it('records the authenticated session created during account registration as a login', function () {
    $this->postJson('/register', [
        'name' => 'New Student', 'email' => 'new-access-student@example.test', 'password' => 'StrongPass123!',
        'password_confirmation' => 'StrongPass123!', 'country' => 'Philippines', 'address' => 'Manila',
        'phone_country_code' => '+63', 'phone_number' => '9123456789', 'who_invited' => 'N/A',
    ])->assertCreated();

    $this->assertDatabaseHas('user_access_logs', ['user_id' => User::where('email', 'new-access-student@example.test')->value('id'), 'event_type' => 'login']);
});

it('allows only admins to read filtered and paginated access history with admin scope limits', function () {
    $this->withoutVite();
    $admin = accessLogAccount('admin', 'access-admin@example.test');
    $superAdmin = accessLogAccount('super_admin', 'access-super@example.test');
    $member = accessLogAccount('member', 'access-member@example.test');
    $student = accessLogAccount('student', 'access-student@example.test');
    $when = now()->subDay();
    foreach ([
        [$member, 'login', $when], [$student, 'failed_login', $when->copy()->addHour()], [$superAdmin, 'login', $when->copy()->addHours(2)],
    ] as [$user, $event, $occurredAt]) {
        DB::table('user_access_logs')->insert([
            'user_id' => $event === 'failed_login' ? null : $user->id, 'user_name' => $event === 'failed_login' ? null : $user->name,
            'user_role' => $event === 'failed_login' ? null : $user->role, 'user_email' => $event === 'failed_login' ? null : $user->email,
            'attempted_identifier' => $event === 'failed_login' ? $user->email : null, 'event_type' => $event,
            'ip_address' => '192.0.2.2', 'user_agent' => 'Firefox Linux', 'occurred_at' => $occurredAt,
        ]);
    }
    DB::table('user_access_logs')->insert(['attempted_identifier' => 'unknown-account@example.test', 'event_type' => 'failed_login', 'occurred_at' => $when->copy()->addHours(3)]);

    $this->actingAs($admin)->getJson('/api/admin/access-logs?search=access-member&role=member&event=login&date_from='.$when->toDateString().'&date_to='.$when->toDateString())->assertOk()
        ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.user_id', $member->id);
    $this->actingAs($admin)->getJson('/api/admin/access-logs?per_page=25')->assertOk()
        ->assertJsonPath('pagination.total', 2)->assertJsonMissing(['user_id' => $superAdmin->id]);
    $this->actingAs($superAdmin)->getJson('/api/admin/access-logs?per_page=25')->assertOk()
        ->assertJsonPath('pagination.total', 4);
    $this->actingAs($member)->getJson('/api/admin/access-logs')->assertForbidden();
    $this->actingAs($student)->getJson('/api/admin/access-logs')->assertForbidden();
    $this->actingAs($admin)->get('/admin/access-log')->assertOk();
    $this->actingAs($superAdmin)->get('/admin/access-log')->assertOk();
    $this->actingAs($member)->get('/admin/access-log')->assertForbidden();
    $this->actingAs($student)->get('/admin/access-log')->assertForbidden();
});

it('paginates access history on the server in newest-first order', function () {
    $admin = accessLogAccount('admin', 'paged-access-admin@example.test');
    $base = now()->subMinutes(30);
    for ($i = 0; $i < 27; $i++) {
        DB::table('user_access_logs')->insert([
            'user_name' => 'Student '.$i, 'user_role' => 'student', 'user_email' => "student{$i}@example.test",
            'event_type' => 'login', 'occurred_at' => $base->copy()->addMinutes($i),
        ]);
    }

    $this->actingAs($admin)->getJson('/api/admin/access-logs?page=2&per_page=25')->assertOk()
        ->assertJsonPath('pagination.current_page', 2)->assertJsonPath('pagination.last_page', 2)
        ->assertJsonPath('pagination.total', 27)->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.user_name', 'Student 1');
});

it('does not fail authentication if writing the access log throws', function () {
    $user = accessLogAccount('student', 'log-failure@example.test');
    $recorder = Mockery::mock(UserAccessLogRecorder::class);
    $recorder->shouldReceive('record')->once()->andThrow(new RuntimeException('log storage unavailable'));
    $this->app->instance(UserAccessLogRecorder::class, $recorder);

    $this->postJson('/login', ['email' => $user->email, 'password' => 'StrongPass123!'])->assertOk();
    $this->assertAuthenticatedAs($user);
});
