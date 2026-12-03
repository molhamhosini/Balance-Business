<?php

namespace App\Filament\Admin\Pages;

use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\LoginLog;
use App\Support\Security\Totp;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Each user turns on two-step verification for their own account (authenticator app + recovery codes). */
class TwoFactor extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-shield-check';
    protected static bool $shouldRegisterNavigation = false;
    protected static string $view = 'filament.pages.two-factor';
    protected static ?string $slug = 'two-factor';

    private const PENDING = 'two_factor_pending_secret';

    public string $code = '';

    /** Shown once, right after they are made. */
    public array $recoveryCodes = [];

    public function getTitle(): string { return __('Two-step verification'); }

    public function enabled(): bool { return auth()->user()->hasTwoFactor(); }

    public function pendingSecret(): ?string { return session(self::PENDING); }

    public function qrSvg(): string
    {
        $secret = $this->pendingSecret();
        if (! $secret) {
            return '';
        }
        $uri = Totp::uri($secret, auth()->user()->email, __('Business Balance').' ('.request()->getHost().')');
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(200, 1),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
        );

        return (new \BaconQrCode\Writer($renderer))->writeString($uri);
    }

    public function start(): void
    {
        abort_if($this->enabled(), 403);
        session([self::PENDING => Totp::newSecret()]);
        $this->code = '';
    }

    public function cancelSetup(): void
    {
        session()->forget(self::PENDING);
        $this->code = '';
    }

    public function confirm(): void
    {
        $secret = $this->pendingSecret();
        abort_unless($secret && ! $this->enabled(), 403);
        $this->validate(['code' => 'required|string|max:10']);
        $slice = Totp::verify($secret, $this->code);
        if ($slice === null) {
            $this->addError('code', __('The code is not correct.'));

            return;
        }
        $user = auth()->user();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_slice' => $slice])->saveQuietly();
        $this->recoveryCodes = $user->newRecoveryCodes();
        session()->forget(self::PENDING);
        session([EnsureTwoFactorPassed::SESSION_KEY => $user->getKey()]);
        LoginLog::record('2fa_enabled', $user);
        $this->code = '';
        Notification::make()->success()->title(__('Two-step verification is on.'))->send();
    }

    protected function passwordField(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('current_password')->label(__('Your password'))->password()->required()->currentPassword();
    }

    public function disableAction(): Action
    {
        return Action::make('disable')->label(__('Turn off'))->color('danger')->icon('heroicon-o-lock-open')
            ->requiresConfirmation()->modalDescription(__('Your account will be protected by the password only.'))
            ->form([$this->passwordField()])
            ->visible(fn () => $this->enabled())
            ->action(function () {
                $user = auth()->user();
                $user->disableTwoFactor();
                LoginLog::record('2fa_disabled', $user);
                $this->recoveryCodes = [];
                Notification::make()->warning()->title(__('Two-step verification is off.'))->send();
            });
    }

    public function regenerateAction(): Action
    {
        return Action::make('regenerate')->label(__('New recovery codes'))->color('gray')->icon('heroicon-o-arrow-path')
            ->modalDescription(__('The old recovery codes stop working.'))
            ->form([$this->passwordField()])
            ->visible(fn () => $this->enabled())
            ->action(fn () => $this->recoveryCodes = auth()->user()->newRecoveryCodes());
    }
}
