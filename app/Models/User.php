<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'is_active',
        'last_login_at',
        'shop_id',
        // Champs de sécurité (requis par SecurityService)
        'failed_login_attempts',
        'locked_until',
        'force_password_change',
        'last_login_ip',
        'password_changed_at',
        // 2FA Google Authenticator (TOTP)
        'two_factor_enabled',
        'two_factor_secret',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at'  => 'datetime',
            'password'           => 'hashed',
            'is_active'          => 'boolean',
            'last_login_at'      => 'datetime',
            'two_factor_enabled' => 'boolean',
        ];
    }

    // ── 2FA Google Authenticator (TOTP, RFC 6238) ────────────────────────

    /** Vérifie le code TOTP soumis via Google Authenticator. */
    public function verifyTwoFactorCode(string $code): bool
    {
        if (!$this->two_factor_secret || !$this->two_factor_enabled) {
            return false;
        }

        return app(\App\Services\TotpService::class)->verify($this->two_factor_secret, $code);
    }

    // Relations
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function cashRegisters(): HasMany
    {
        return $this->hasMany(CashRegister::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeTechnicians($query)
    {
        return $query->role('technicien');
    }

    public function scopeCashiers($query)
    {
        return $query->role('caissiere');
    }

    // Helpers
    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    public function getFullNameAttribute(): string
    {
        return $this->name;
    }

    /**
     * Nom de la boutique de l'utilisateur
     */
    public function getShopNameAttribute(): string
    {
        return $this->shop?->name ?? 'Toutes boutiques';
    }

    /**
     * Scope pour filtrer par boutique
     */
    public function scopeForShop($query, $shopId)
    {
        return $query->where('shop_id', $shopId);
    }


    /**
     * Tables où un employé laisse une trace. Un compte qui en a ne se supprime pas :
     * les écrans d'historique affichent son nom (on le désactive à la place).
     */
    public const HISTORY_COLUMNS = [
        ['sales', 'user_id'], ['repairs', 'created_by'], ['repairs', 'technician_id'],
        ['cash_registers', 'user_id'], ['cash_transactions', 'user_id'], ['reseller_payments', 'user_id'],
        ['sav_tickets', 'created_by'], ['sav_tickets', 'assigned_to'], ['sav_ticket_comments', 'user_id'],
        ['sav_replaced_parts', 'technician_id'], ['stock_movements', 'user_id'], ['expenses', 'user_id'],
        ['inventories', 'user_id'], ['stock_transfers', 'user_id'], ['pending_sales', 'user_id'],
        ['supplier_orders', 'user_id'], ['product_returns', 'user_id'],
    ];

    /** Parmi ces comptes, ceux qui ont un historique (une requête par table). */
    public static function idsWithHistory(iterable $ids): array
    {
        $remaining = collect($ids)->map(fn($id) => (int) $id)->unique();
        $found = [];
        foreach (self::HISTORY_COLUMNS as [$table, $column]) {
            if ($remaining->isEmpty()) {
                break;
            }
            $hit = \Illuminate\Support\Facades\DB::table($table)->whereIn($column, $remaining)
                ->distinct()->pluck($column)->map(fn($id) => (int) $id);
            $found = array_merge($found, $hit->all());
            $remaining = $remaining->diff($hit);
        }

        return $found;
    }

    public function hasHistory(): bool
    {
        return self::idsWithHistory([$this->id]) !== [];
    }
}
