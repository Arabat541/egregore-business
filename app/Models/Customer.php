<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modèle pour les clients particuliers
 * Paiement comptant obligatoire
 *
 * Pas de scope boutique (BelongsToShop) : les clients sont un répertoire
 * partagé entre toutes les boutiques (dédup par téléphone, historique
 * ventes/réparations consultable quelle que soit la boutique d'origine).
 * `shop_id` n'est qu'une métadonnée informative (boutique de 1ère inscription).
 */
class Customer extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'shop_id',
        'first_name',
        'last_name',
        'phone',
        'email',
        'address',
        'notes',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    // Nom affiché, aussi dans les réponses JSON (création rapide depuis la réparation).
    protected $appends = ['full_name'];

    // Relations
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function repairs(): HasMany
    {
        return $this->hasMany(Repair::class);
    }

    public function savTickets(): HasMany
    {
        return $this->hasMany(SavTicket::class);
    }

    // Accessors
    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('first_name', 'like', "%{$search}%")
              ->orWhere('last_name', 'like', "%{$search}%")
              ->orWhere('phone', 'like', "%{$search}%")
              ->orWhere('email', 'like', "%{$search}%");

            // Téléphone tapé avec espaces, points, tirets ou +225 : on compare les chiffres seuls.
            $digits = preg_replace('/\D/', '', (string) $search);
            if (strlen($digits) >= 4) {
                $q->orWhereRaw(
                    "REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', ''), '+', '') LIKE ?",
                    ['%' . $digits . '%']
                );
            }
        });
    }

    // Stats
    public function getTotalPurchasesAttribute(): float
    {
        return $this->sales()->where('payment_status', '!=', 'cancelled')->sum('total_amount');
    }

    public function getTotalRepairsAttribute(): int
    {
        return $this->repairs()->count();
    }

}
