<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Modèle pour les revendeurs
 * Peuvent acheter à crédit avec plafond défini par admin
 * Système de fidélité avec bonus en fin d'année civile
 */
class Reseller extends Model
{
    use HasFactory, SoftDeletes;

    // Le jeton ne doit pas finir dans les journaux d'activité (toArray()).
    protected $hidden = ['portal_token'];

    protected $fillable = [
        'company_name',
        'contact_name',
        'phone',
        'email',
        'address',
        'tax_number',
        'credit_limit',
        'current_debt',
        'total_purchases_year',
        'loyalty_points',
        'loyalty_bonus_rate',
        'loyalty_year_start',
        'notes',
        'is_active',
        'credit_allowed',
    ];

    protected $casts = [
        'credit_limit' => 'decimal:2',
        'current_debt' => 'decimal:2',
        'total_purchases_year' => 'decimal:2',
        'loyalty_points' => 'decimal:2',
        'loyalty_bonus_rate' => 'decimal:2',
        'loyalty_year_start' => 'date',
        'is_active' => 'boolean',
        'credit_allowed' => 'boolean',
    ];

    // Relations
    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function payments()
    {
        return $this->hasMany(ResellerPayment::class);
    }

    public function loyaltyBonuses()
    {
        return $this->hasMany(ResellerLoyaltyBonus::class);
    }

    // Accessors
    public function getAvailableCreditAttribute(): float
    {
        if (!$this->credit_allowed) {
            return 0;
        }
        return max(0, $this->credit_limit - $this->current_debt);
    }

    public function getCreditUsagePercentageAttribute(): float
    {
        if ($this->credit_limit <= 0) {
            return 0;
        }
        return min(100, ($this->current_debt / $this->credit_limit) * 100);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeWithDebt($query)
    {
        return $query->where('current_debt', '>', 0);
    }

    public function scopeCreditAllowed($query)
    {
        return $query->where('credit_allowed', true);
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('company_name', 'like', "%{$search}%")
              ->orWhere('contact_name', 'like', "%{$search}%")
              ->orWhere('phone', 'like', "%{$search}%");
        });
    }

    // Méthodes métier
    /**
     * Dette du reseller dans une boutique spécifique, calculée dynamiquement
     * à partir des ventes dont le montant restant est > 0.
     */
    public function getShopDebt(int $shopId): float
    {
        return (float) Sale::withoutGlobalScope('shop')
            ->where('reseller_id', $this->id)
            ->where('shop_id', $shopId)
            ->where('amount_due', '>', 0)
            ->sum('amount_due');
    }

    /**
     * Jeton du lien secret de l'espace revendeur, créé au premier besoin.
     */
    public function portalToken(): string
    {
        return $this->portal_token ?? $this->regeneratePortalToken();
    }

    /**
     * Nouveau jeton : l'ancien lien et les sessions ouvertes avec lui cessent de fonctionner.
     */
    public function regeneratePortalToken(): string
    {
        $this->forceFill(['portal_token' => Str::random(48)])->save();

        return $this->portal_token;
    }

    public function canPurchaseOnCredit(float $amount): bool
    {
        if (!$this->credit_allowed || !$this->is_active) {
            return false;
        }
        return $this->available_credit >= $amount;
    }

    public function addDebt(float $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->increment('current_debt', $amount);
    }

    public function reduceDebt(float $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        // CASE WHEN plutôt que GREATEST() : portable MySQL/SQLite (GREATEST n'existe
        // pas sous SQLite, utilisé par la suite de tests), tout en restant atomique
        // (calcul fait par la base sur la valeur courante, pas de race condition).
        DB::statement(
            'UPDATE resellers SET current_debt = CASE WHEN current_debt - ? < 0 THEN 0 ELSE current_debt - ? END WHERE id = ?',
            [$amount, $amount, $this->id]
        );
        $this->refresh();
    }

    /**
     * Alias de reduceDebt() — cohérence de nommage avec addDebt().
     * Utilisé dans SaleController lors d'annulations et modifications.
     */
    public function removeDebt(float $amount): void
    {
        $this->reduceDebt($amount);
    }

    /**
     * Inverser un achat (annulation de vente) : déduit du total annuel et des points.
     */
    public function removePurchase(float $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($amount): void {
            $currentYear = now()->year;
            if ($this->loyalty_year_start && $this->loyalty_year_start->year === $currentYear) {
                $decrement = min($amount, (float) $this->total_purchases_year);
                if ($decrement > 0) {
                    $this->decrement('total_purchases_year', $decrement);
                }
            }

            $pointsToRemove = min($amount / 10000, (float) $this->loyalty_points);
            if ($pointsToRemove > 0) {
                $this->decrement('loyalty_points', $pointsToRemove);
            }

            $this->refresh();
            $this->updateLoyaltyBonusRate();
        });
    }

    /**
     * Ajouter un achat au total annuel et calculer les points de fidélité
     */
    public function addPurchase(float $amount): void
    {
        DB::transaction(function () use ($amount): void {
            $currentYear = now()->year;
            if ($this->loyalty_year_start && $this->loyalty_year_start->year < $currentYear) {
                $this->update([
                    'total_purchases_year' => $amount,
                    'loyalty_year_start'   => now()->startOfYear(),
                ]);
            } else {
                $this->increment('total_purchases_year', $amount);
                if (!$this->loyalty_year_start) {
                    $this->update(['loyalty_year_start' => now()->startOfYear()]);
                }
            }

            $this->increment('loyalty_points', $amount / 10000);
            $this->refresh();
            $this->updateLoyaltyBonusRate();
        });
    }

    /**
     * Mettre à jour le taux de bonus de fidélité selon les paliers
     */
    public function updateLoyaltyBonusRate(): void
    {
        // Même barème que ResellerLoyaltyService::resolveTier() — seule source de vérité
        $rate = app(\App\Services\ResellerLoyaltyService::class)
            ->resolveTier((float) $this->total_purchases_year)['rate'];

        $this->update(['loyalty_bonus_rate' => $rate]);
    }

    /**
     * Calculer le bonus de fidélité potentiel
     */
    public function getExpectedBonusAttribute(): float
    {
        return $this->total_purchases_year * ($this->loyalty_bonus_rate / 100);
    }

    // Stats
    public function getTotalPurchasesAttribute(): float
    {
        return $this->sales()->where('payment_status', '!=', 'cancelled')->sum('total_amount');
    }

    public function getTotalPaymentsAttribute(): float
    {
        return $this->payments()->sum('amount');
    }

    /**
     * Obtenir le palier de fidélité actuel
     */
    public function getLoyaltyTierAttribute(): string
    {
        // Si les données de fidélité sont d'une année antérieure, on retombe sur Nouveau
        if ($this->loyalty_year_start && $this->loyalty_year_start->year < now()->year) {
            return 'Nouveau';
        }

        $total = (float) $this->total_purchases_year;

        // Mêmes paliers que ResellerLoyaltyService::resolveTier()
        return match(true) {
            $total >= 5000000 => 'Diamant',
            $total >= 2500000 => 'Platine',
            $total >= 1000000 => 'Or',
            $total >= 500000 => 'Argent',
            $total > 0 => 'Bronze',
            default => 'Nouveau',
        };
    }

    public function getLoyaltyTierColorAttribute(): string
    {
        return match($this->loyalty_tier) {
            'Diamant' => 'danger',
            'Platine' => 'primary',
            'Or' => 'warning',
            'Argent' => 'secondary',
            'Bronze' => 'dark',
            default => 'light',
        };
    }
}
