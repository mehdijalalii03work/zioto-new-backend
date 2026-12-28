<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\HasTenantScope;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Modules\Product\Models\Product;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'first_name', 'last_name', 'father_name', 'gender', 'birth_place', 'email', 'password', 'phone', 'phone_verified_at', 'national_code', 'labor_role', 'shahkar_verified', 'identity_verification_status', 'identity_verified_at', 'birth_date', 'api_token', 'api_token_hash', 'token_created_at', 'platform', 'service_message_channel'])]
#[Hidden(['password', 'remember_token', 'api_token', 'api_token_hash', 'token_created_at'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, HasTenantScope, Notifiable, SoftDeletes;

    protected $guard_name = 'web';

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isStaff();
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::Admin->value);
    }

    public function isStaff(): bool
    {
        return $this->hasRole(Role::staffValues());
    }

    public function isLastAdmin(): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        return User::query()
            ->withoutTenantScope()
            ->role(Role::Admin->value)
            ->count() === 1;
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'token_created_at' => 'datetime',
            'token_ttl_hours' => 'integer',
            'identity_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isIdentityVerified(): bool
    {
        return $this->identity_verification_status === 'verified';
    }

    public function isBirthDateMismatch(): bool
    {
        return $this->identity_verification_status === 'birth_date_mismatch';
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function defaultAddress(): HasOne
    {
        return $this->hasOne(UserAddress::class)->where('is_default', true);
    }

    public function wishlists(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'wishlists')->withTimestamps();
    }
}
