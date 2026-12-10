<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\CashRegisterClosedException;
use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Modèle pour la gestion de la caisse
 */
class CashRegister extends Model
{
    use HasFactory, BelongsToShop;

    protected $fillable = [
        'shop_id',
        'user_id',
        'date',
        'opening_balance',
        'closing_balance',
        'expected_balance',
        'difference',
        'status',
        'opened_at',
        'closed_at',
        'opening_notes',
        'closing_notes',
    ];

    protected $casts = [
        'date' => 'date',
        'opening_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'expected_balance' => 'decimal:2',
        'difference' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    // Relations
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function transactions()
    {
        return $this->hasMany(CashTransaction::class);
    }

    // Accessors
    public function getIsOpenAttribute(): bool
    {
        return $this->status === 'open';
    }

    public function getIsClosedAttribute(): bool
    {
        return $this->status === 'closed';
    }

    public function getTotalIncomeAttribute(): float
    {
        // Utilise la collection si eager loaded, sinon requête DB
        if ($this->relationLoaded('transactions')) {
            return (float) $this->transactions->where('type', 'income')->sum('amount');
        }
        return (float) $this->transactions()->where('type', 'income')->sum('amount');
    }

    public function getTotalExpenseAttribute(): float
    {
        // Utilise la collection si eager loaded, sinon requête DB
        if ($this->relationLoaded('transactions')) {
            return (float) $this->transactions->where('type', 'expense')->sum('amount');
        }
        return (float) $this->transactions()->where('type', 'expense')->sum('amount');
    }

    public function getCashIncomeAttribute(): float
    {
        if ($this->relationLoaded('transactions')) {
            return (float) $this->transactions
                ->where('type', 'income')
                ->where('payment_method', 'cash')
                ->sum('amount');
        }
        return (float) $this->transactions()
            ->where('type', 'income')
            ->where('payment_method', 'cash')
            ->sum('amount');
    }

    public function getMobileMoneyIncomeAttribute(): float
    {
        if ($this->relationLoaded('transactions')) {
            return (float) $this->transactions
                ->where('type', 'income')
                ->where('payment_method', 'mobile_money')
                ->sum('amount');
        }
        return (float) $this->transactions()
            ->where('type', 'income')
            ->where('payment_method', 'mobile_money')
            ->sum('amount');
    }

    public function getCardIncomeAttribute(): float
    {
        if ($this->relationLoaded('transactions')) {
            return (float) $this->transactions
                ->where('type', 'income')
                ->where('payment_method', 'card')
                ->sum('amount');
        }
        return (float) $this->transactions()
            ->where('type', 'income')
            ->where('payment_method', 'card')
            ->sum('amount');
    }

    public function getCashExpenseAttribute(): float
    {
        if ($this->relationLoaded('transactions')) {
            return (float) $this->transactions
                ->where('type', 'expense')
                ->where('payment_method', 'cash')
                ->sum('amount');
        }
        return (float) $this->transactions()
            ->where('type', 'expense')
            ->where('payment_method', 'cash')
            ->sum('amount');
    }

    public function getCalculatedBalanceAttribute(): float
    {
        return (float) $this->opening_balance + $this->total_income - $this->total_expense;
    }

    /**
     * Solde net (entrées − sorties) par moyen de paiement, pour le détail de clôture.
     *
     * @return array<string, float>  ex. ['Espèces' => 5000.0, 'Mobile Money' => 20000.0]
     */
    public function netByPaymentMethod(): array
    {
        $this->loadMissing('transactions');

        return $this->transactions
            ->groupBy(fn (CashTransaction $t) => $t->payment_method_label)
            ->map(fn ($txs) => (float) $txs->where('type', 'income')->sum('amount')
                - (float) $txs->where('type', 'expense')->sum('amount'))
            ->all();
    }

    // Scopes
    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }

    public function scopeClosed($query)
    {
        return $query->where('status', 'closed');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeToday($query)
    {
        return $query->whereDate('date', today());
    }

    // Méthodes métier

    /**
     * Ces méthodes utilisent withoutGlobalScope('shop') car elles filtrent
     * déjà par user_id — ajouter shop_id est redondant et échoue si la colonne
     * n'existe pas encore (migration en attente sur le serveur de production).
     */
    public static function getOpenRegisterForUser(int $userId): ?self
    {
        return self::withoutGlobalScope('shop')
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->first();
    }

    public static function existsForUserAndDate(int $userId, $date = null): bool
    {
        return self::withoutGlobalScope('shop')
            ->where('user_id', $userId)
            ->whereDate('date', $date ?? today())
            ->exists();
    }

    public static function getTodayRegisterForUser(int $userId, ?int $shopId = null): ?self
    {
        return self::withoutGlobalScope('shop')
            ->where('user_id', $userId)
            ->when($shopId, fn($q) => $q->where('shop_id', $shopId))
            ->whereDate('date', today())
            ->first();
    }

    public static function openRegister(User $user, float $openingBalance, ?string $notes = null): self
    {
        // Vérifier si une caisse existe déjà pour aujourd'hui (filtré par boutique)
        $existingRegister = self::getTodayRegisterForUser($user->id, $user->shop_id);
        
        if ($existingRegister) {
            // Si elle est fermée, on ne peut pas en ouvrir une nouvelle
            if ($existingRegister->is_closed) {
                throw new \App\Exceptions\CashRegister\AlreadyClosedTodayException();
            }
            // Si elle est ouverte, on la retourne simplement
            return $existingRegister;
        }

        return self::create([
            'shop_id'         => $user->shop_id,
            'user_id'         => $user->id,
            'date'            => today(),
            'opening_balance' => $openingBalance,
            'status'          => 'open',
            'opened_at'       => now(),
            'opening_notes'   => $notes,
        ]);
    }

    public function close(float $closingBalance, ?string $notes = null): void
    {
        // Règle de la boutique : en fin de journée, la caisse = fond d'ouverture
        // + espèces + Mobile Money (+ carte), entrées moins sorties. C'est le même
        // « solde attendu » que sur la fiche caisse, les PDF et le tableau de bord.
        // Verrou + relecture : une seconde clôture (caissière et admin en même temps)
        // est refusée, et une écriture en cours attend la fin du calcul (voir addTransaction).
        DB::transaction(function () use ($closingBalance, $notes): void {
            self::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();
            if ($this->status !== 'open') {
                throw new CashRegisterClosedException('Cette caisse est déjà clôturée.');
            }

            $expectedBalance = $this->calculated_balance;
            $difference = $closingBalance - $expectedBalance;

            $this->update([
                'closing_balance' => $closingBalance,
                'expected_balance' => $expectedBalance,
                'difference' => $difference,
                'status' => 'closed',
                'closed_at' => now(),
                'closing_notes' => $notes,
            ]);
        });
    }

    /**
     * @param  ?int  $userId  Qui a effectué l'opération. Par défaut le titulaire de la
     *                        caisse — à préciser explicitement quand un admin agit pour
     *                        le compte d'une caissière (cash-in/out, dépense) afin que
     *                        la traçabilité reflète le véritable auteur de l'action.
     */
    public function addTransaction(string $type, string $category, float $amount, string $paymentMethod, $transactionable = null, ?string $description = null, ?int $userId = null): CashTransaction
    {
        // Relue sous verrou : une caisse clôturée entre-temps ne reçoit plus rien,
        // sinon l'écriture manquerait à son solde attendu. Transaction propre : hors
        // transaction (entrée / sortie manuelle), MySQL relâcherait le verrou aussitôt.
        return DB::transaction(function () use ($type, $category, $amount, $paymentMethod, $transactionable, $description, $userId): CashTransaction {
            $status = self::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->value('status');
            if ($status !== 'open') {
                throw new CashRegisterClosedException('Cette caisse vient d\'être clôturée. Ouvrez une caisse pour enregistrer l\'opération.');
            }

            return $this->transactions()->create([
                'user_id' => $userId ?? $this->user_id,
                'type' => $type,
                'category' => $category,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'transactionable_type' => $transactionable ? get_class($transactionable) : null,
                'transactionable_id' => $transactionable?->id,
                'description' => $description,
            ]);
        });
    }
}
