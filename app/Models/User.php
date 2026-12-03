<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasTenants
{
    use HasFactory, HasRoles, Notifiable;

    protected $fillable = ['name', 'name_en', 'signature_path', 'email', 'password', 'locale', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_slice'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime', 'password' => 'hashed', 'is_active' => 'boolean',
            'two_factor_secret' => 'encrypted', 'two_factor_recovery_codes' => 'encrypted:array', 'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    /** Checks an authenticator code (each code works once) or a recovery code (each one is burnt on use). */
    public function verifyTwoFactor(string $code): bool|string
    {
        if (! $this->hasTwoFactor()) {
            return false;
        }
        $slice = \App\Support\Security\Totp::verify($this->two_factor_secret, $code);
        if ($slice !== null) {
            if ($this->two_factor_last_slice !== null && $slice <= (int) $this->two_factor_last_slice) {
                return false; // replayed code
            }
            $this->forceFill(['two_factor_last_slice' => $slice])->saveQuietly();

            return true;
        }
        $code = strtoupper(trim($code));
        foreach ((array) $this->two_factor_recovery_codes as $i => $hash) {
            if ($code !== '' && password_verify($code, $hash)) {
                $codes = (array) $this->two_factor_recovery_codes;
                unset($codes[$i]);
                $this->forceFill(['two_factor_recovery_codes' => array_values($codes)])->saveQuietly();

                return 'recovery';
            }
        }

        return false;
    }

    /** @return string[] plain codes, shown to the user once; only their hashes are stored. */
    public function newRecoveryCodes(): array
    {
        $plain = collect(range(1, 8))->map(fn () => strtoupper(\Illuminate\Support\Str::random(5).'-'.\Illuminate\Support\Str::random(5)))->all();
        $this->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => password_hash($c, PASSWORD_DEFAULT), $plain)])->saveQuietly();

        return $plain;
    }

    public function disableTwoFactor(): void
    {
        $this->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_slice' => null])->saveQuietly();
    }

    public function companies(): BelongsToMany { return $this->belongsToMany(Company::class); }
    public function branches(): BelongsToMany { return $this->belongsToMany(Branch::class); }

    public function canAccessPanel(Panel $panel): bool { return (bool) ($this->is_active ?? true); }

    public function getTenants(Panel $panel): Collection { return $this->companies; }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->companies()->whereKey($tenant->getKey())->exists();
    }

    /** Branch IDs this user is restricted to within a company; empty = all branches. */
    public function allowedBranchIds(int $companyId): array
    {
        return $this->branches()->where('company_id', $companyId)->pluck('branches.id')->all();
    }

    public function canUseBranch(Branch $branch): bool
    {
        $ids = $this->allowedBranchIds($branch->company_id);

        return $ids === [] || in_array($branch->id, $ids, true);
    }

    /** Name for a document in this language: the English name on English documents when it is set. */
    public function displayName(?string $lang = null): string
    {
        return ($lang ?? app()->getLocale()) === 'en' && $this->name_en ? $this->name_en : $this->name;
    }
}
