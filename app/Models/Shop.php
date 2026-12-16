<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modèle pour les boutiques (multi-tenant)
 */
class Shop extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'activity',
        'code',
        'address',
        'phone',
        'email',
        'logo',
        'description',
        'is_active',
        'settings',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'settings' => 'array',
    ];

    // Relations
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function resellers(): HasMany
    {
        return $this->hasMany(Reseller::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function repairs(): HasMany
    {
        return $this->hasMany(Repair::class);
    }

    public function cashRegisters(): HasMany
    {
        return $this->hasMany(CashRegister::class);
    }

    public function savTickets(): HasMany
    {
        return $this->hasMany(SavTicket::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /**
     * Dépenses de cette boutique
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Statistiques de la boutique
     */
    public function getStats()
    {
        return [
            'users_count' => $this->users()->count(),
            'products_count' => $this->products()->count(),
            'sales_today' => $this->sales()->whereDate('created_at', today())->where('payment_status', '!=', 'cancelled')->count(),
            'revenue_today' => $this->sales()->whereDate('created_at', today())->where('payment_status', '!=', 'cancelled')->sum('total_amount'),
            'repairs_pending' => $this->repairs()->whereNotIn('status', ['delivered', 'cancelled'])->count(),
        ];
    }
}
