<?php

namespace Tests\Feature\System;

use App\Filament\Admin\Pages\Auth\Login;
use App\Filament\Admin\Pages\TwoFactor;
use App\Filament\Admin\Resources\UserResource;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Company;
use App\Models\LoginLog;
use App\Models\User;
use App\Services\Accounting\CompanySetup;
use App\Support\Security\SafeFile;
use App\Support\Security\Totp;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Accounting\AccountingTestCase;

class SecurityTest extends AccountingTestCase
{
    public function test_security_headers_are_sent(): void
    {
        auth()->logout();
        $r = $this->get('/admin/login')->assertOk();
        $r->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringContainsString("frame-ancestors 'self'", $r->headers->get('Content-Security-Policy'));
        $this->assertTrue(config('session.encrypt'));
    }

    public function test_totp_matches_rfc_vectors_and_allows_one_step_of_drift(): void
    {
        // RFC 6238 test secret "12345678901234567890" in base32.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('005924', Totp::code($secret, intdiv(1234567890, 30)));
        $this->assertSame(intdiv(1234567890, 30), Totp::verify($secret, '005924', 1234567890));
        $this->assertNotNull(Totp::verify($secret, '005924', 1234567890 + 30));
        $this->assertNull(Totp::verify($secret, '005924', 1234567890 + 90));
        $this->assertSame(32, strlen(Totp::newSecret()));
    }

    private function enable2fa(User $u): string
    {
        $secret = Totp::newSecret();
        $u->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        return $secret;
    }

    public function test_two_factor_blocks_the_panel_until_the_code_is_entered(): void
    {
        $u = $this->accountant;
        $secret = $this->enable2fa($u);
        $url = \Filament\Pages\Dashboard::getUrl(['tenant' => $this->company]);

        $this->get($url)->assertRedirect(route('two-factor.challenge'));
        $this->get(route('locale.switch', 'en'))->assertRedirect(route('two-factor.challenge'));

        $this->post(route('two-factor.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertDatabaseHas('login_logs', ['user_id' => $u->id, 'event' => '2fa_failed']);

        $code = Totp::code($secret, intdiv(time(), 30));
        $this->post(route('two-factor.verify'), ['code' => $code])->assertRedirect();
        $this->assertSame($u->id, session(EnsureTwoFactorPassed::SESSION_KEY));
        $this->get($url)->assertOk();

        // The same code cannot be used twice.
        $this->assertFalse($u->fresh()->verifyTwoFactor($code));
    }

    public function test_recovery_codes_work_once(): void
    {
        $u = $this->accountant;
        $this->enable2fa($u);
        $codes = $u->newRecoveryCodes();
        $this->assertCount(8, $codes);
        $this->assertSame('recovery', $u->fresh()->verifyTwoFactor($codes[0]));
        $this->assertFalse($u->fresh()->verifyTwoFactor($codes[0]));
        $this->assertCount(7, $u->fresh()->two_factor_recovery_codes);
        // Stored secrets are encrypted at rest.
        $raw = \DB::table('users')->where('id', $u->id)->value('two_factor_secret');
        $this->assertStringNotContainsString($u->fresh()->two_factor_secret, $raw);
    }

    public function test_user_turns_on_two_factor_from_the_page(): void
    {
        Filament::setTenant($this->company);
        $page = Livewire::test(TwoFactor::class)->call('start');
        $secret = session('two_factor_pending_secret');
        $this->assertNotEmpty($secret);
        $this->assertStringContainsString('<svg', (new TwoFactor)->qrSvg());

        $page->set('code', '123')->call('confirm')->assertHasErrors('code');
        $page->set('code', Totp::code($secret, intdiv(time(), 30)))->call('confirm')->assertHasNoErrors();
        $this->assertTrue($this->accountant->fresh()->hasTwoFactor());
        $this->assertCount(8, $page->get('recoveryCodes'));

        $page->callAction('disable', ['current_password' => 'wrong-password'])->assertHasActionErrors(['current_password']);
        $page->callAction('disable', ['current_password' => 'password']);
        $this->assertFalse($this->accountant->fresh()->hasTwoFactor());
    }

    public function test_login_is_logged_and_an_account_is_paused_after_repeated_failures(): void
    {
        auth()->logout();
        $u = $this->entry;
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        for ($i = 0; $i < Login::MAX_PER_ACCOUNT; $i++) {
            RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
            Livewire::test(Login::class)->set('data.email', $u->email)->set('data.password', 'nope-'.$i)->call('authenticate')->assertHasErrors('data.email');
        }
        $this->assertSame(Login::MAX_PER_ACCOUNT, LoginLog::where('event', 'failed')->where('email', $u->email)->count());

        RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
        Livewire::test(Login::class)->set('data.email', $u->email)->set('data.password', 'password')->call('authenticate')->assertHasErrors('data.email');
        $this->assertGuest();
        $this->assertDatabaseHas('login_logs', ['user_id' => $u->id, 'event' => 'lockout']);

        RateLimiter::clear('login-account:'.sha1($u->email));
        RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
        Livewire::test(Login::class)->set('data.email', $u->email)->set('data.password', 'password')->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs($u);
        $this->assertDatabaseHas('login_logs', ['user_id' => $u->id, 'event' => 'login']);
    }

    public function test_weak_passwords_are_refused(): void
    {
        $this->assertTrue(validator(['p' => 'short1'], ['p' => \Illuminate\Validation\Rules\Password::default()])->fails());
        $this->assertTrue(validator(['p' => 'onlyletterslong'], ['p' => \Illuminate\Validation\Rules\Password::default()])->fails());
        $this->assertFalse(validator(['p' => 'Lettersand123'], ['p' => \Illuminate\Validation\Rules\Password::default()])->fails());
    }

    public function test_user_admin_cannot_grant_or_reach_another_company(): void
    {
        $other = app(CompanySetup::class)->create(['name_ar' => 'شركة أخرى', 'name_en' => 'Other Co', 'emirate' => 'AUH'], 'restaurant', database_path('data/chart-of-accounts.xlsx'), '2026-01-01', []);
        $admin = User::factory()->create();
        $admin->assignRole('system_admin');
        $admin->companies()->attach($this->company);
        $this->actingAs($admin);
        Filament::setTenant($this->company);

        $this->assertSame([$this->company->id], UserResource::myCompanyIds());
        // Trying to add the other company is dropped; links to companies outside the admin's reach are kept.
        $this->assertSame([$this->company->id, $other->id], UserResource::keepOutside([$other->id], [$this->company->id, $other->id], [$this->company->id]));
        $this->assertSame([$this->company->id], UserResource::keepOutside([], [$this->company->id, $other->id], [$this->company->id]));

        $shared = User::factory()->create();
        $shared->companies()->attach([$this->company->id, $other->id]);
        $this->assertFalse(UserResource::canEdit($shared));
        $this->assertTrue(UserResource::canEdit($this->entry));
    }

    public function test_uploaded_file_posing_as_image_is_downloaded_not_rendered(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('x/evil.png', '<html><script>alert(1)</script></html>');
        $r = SafeFile::serve($disk, 'x/evil.png', 'evil.png', true);
        $this->assertStringContainsString('attachment', $r->headers->get('Content-Disposition'));
        $this->assertStringContainsString('sandbox', $r->headers->get('Content-Security-Policy'));

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $disk->put('x/ok.png', $png);
        $r = SafeFile::serve($disk, 'x/ok.png', 'ok.png', true);
        $this->assertSame('image/png', $r->headers->get('Content-Type'));
        $this->assertStringNotContainsString('attachment', (string) $r->headers->get('Content-Disposition'));

        $this->assertSame('a b.pdf', SafeFile::name("a\r\n/ b.pdf"));
    }

    public function test_expired_session_leads_to_the_sign_in_page(): void
    {
        $this->get('/session/alive')->assertNoContent();
        auth()->logout();
        $this->get('/session/alive')->assertUnauthorized();
        $this->get('/admin/login')->assertOk()->assertSee('bbSessionExpiry', false);

        \Illuminate\Support\Facades\Route::post('/admin/expired-form', fn () => throw new \Illuminate\Session\TokenMismatchException);
        \Illuminate\Support\Facades\Route::post('/i/expired-form', fn () => throw new \Illuminate\Session\TokenMismatchException);
        $this->post('/admin/expired-form')->assertRedirect(route('filament.admin.auth.login'));
        $this->post('/admin/expired-form', [], ['X-Livewire' => '1'])->assertStatus(419);
        $this->post('/i/expired-form')->assertStatus(419);
    }

    public function test_an_account_open_on_another_device_cannot_sign_in_again(): void
    {
        config(['session.driver' => 'database']);
        auth()->logout();
        $u = $this->entry;
        $u->forceFill(['remember_token' => 'old-device-token'])->saveQuietly();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $sessions = \Illuminate\Support\Facades\DB::table('sessions');
        $sessions->insert(['id' => 'other-device', 'user_id' => $u->id, 'ip_address' => '10.0.0.9', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time() - 30]);
        $try = function (string $password = 'password') use ($u) {
            RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));

            return Livewire::test(Login::class)->set('data.email', $u->email)->set('data.password', $password)->call('authenticate');
        };

        // open elsewhere: refused, logged, and the wrong password still reads as a wrong password
        $try()->assertHasErrors('data.email')->assertSee(__('This account is already open on another device. Sign out there first, or wait :n minutes after closing it.', ['n' => 2]));
        $this->assertGuest();
        $this->assertDatabaseHas('login_logs', ['user_id' => $u->id, 'event' => 'concurrent']);
        $try('wrong')->assertHasErrors('data.email');
        $this->assertSame(1, LoginLog::where('event', 'concurrent')->count(), 'a wrong password is not reported as open elsewhere');

        // the other device went quiet (closed without signing out): allowed after the window, old "remember me" cookies stop working
        $sessions->where('id', 'other-device')->update(['last_activity' => time() - \App\Support\Security\SingleSession::WINDOW - 5]);
        $try()->assertHasNoErrors();
        $this->assertAuthenticatedAs($u);
        $this->assertNotSame('old-device-token', $u->fresh()->remember_token);

        // an administrator ends every session of the user
        $sessions->update(['last_activity' => time()]);
        $this->assertTrue(\App\Support\Security\SingleSession::hasSessions($u));
        \App\Support\Security\SingleSession::endAll($u);
        $this->assertFalse(\App\Support\Security\SingleSession::hasSessions($u));
    }
}
