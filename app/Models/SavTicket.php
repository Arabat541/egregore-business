<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 'repair_warranty' ajouté par une migration en SQL brut, que l'analyse statique ne lit pas :
 * @property 'return'|'exchange'|'warranty'|'repair_warranty'|'complaint'|'refund'|'other' $type
 */
class SavTicket extends Model
{
    use HasFactory, SoftDeletes, BelongsToShop;

    protected $fillable = [
        'shop_id',
        'ticket_number',
        'customer_id',
        'sale_id',
        'repair_id',
        'product_id',
        'created_by',
        'assigned_to',
        'type',
        'product_name',
        'product_serial',
        'purchase_date',
        'issue_description',
        'customer_request',
        'status',
        'priority',
        'resolution_notes',
        'resolution_type',
        'refund_amount',
        'exchange_difference',
        'resolved_at',
        'closed_at',
        // Champs de retour en stock
        'stock_returned',
        'stock_returned_at',
        'stock_returned_by',
        'quantity_returned',
        'return_notes',
    ];

    protected $casts = [
        'purchase_date' => 'date',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
        'refund_amount' => 'decimal:2',
        'exchange_difference' => 'decimal:2',
        'stock_returned' => 'boolean',
        'stock_returned_at' => 'datetime',
    ];

    // Générer un numéro de ticket unique par boutique
    /**
     * Numéro unique toutes boutiques confondues (l'index unique est global et le
     * numéro ne contient pas la boutique) : ni scope boutique, ni filtre par
     * boutique, et les tickets supprimés (soft delete) comptent.
     */
    public static function generateTicketNumber(): string
    {
        $prefix = 'SAV' . now()->format('ymd');

        $maxNumber = self::withoutGlobalScope('shop')
            ->withTrashed()
            ->where('ticket_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->max('ticket_number');

        $sequence = 1;
        if ($maxNumber && preg_match('/(\d{4})$/', $maxNumber, $m)) {
            $sequence = ((int) $m[1]) + 1;
        }

        return $prefix . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Client du ticket : fiche client, sinon revendeur de la vente, sinon client de la réparation.
     * La plupart des tickets viennent d'une vente revendeur, sans fiche client.
     *
     * @return array{name: string, phone: ?string, reseller: bool}|null
     */
    public function client(): ?array
    {
        if ($this->customer) {
            return ['name' => $this->customer->full_name, 'phone' => $this->customer->phone, 'reseller' => false];
        }
        if ($reseller = $this->sale?->reseller) {
            return ['name' => $reseller->company_name, 'phone' => $reseller->phone, 'reseller' => true];
        }
        if ($customer = $this->repair?->customer) {
            return ['name' => $customer->full_name, 'phone' => $customer->phone, 'reseller' => false];
        }

        return null;
    }

    // Relations
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function repair(): BelongsTo
    {
        return $this->belongsTo(Repair::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function cashTransactions(): MorphMany
    {
        return $this->morphMany(CashTransaction::class, 'transactionable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function stockReturnedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stock_returned_by');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(SavTicketComment::class)->orderBy('created_at', 'desc');
    }

    // Accesseurs
    public function getTypeNameAttribute(): string
    {
        return match($this->type) {
            'return' => 'Retour',
            'exchange' => 'Échange',
            'warranty' => 'Garantie Produit',
            'repair_warranty' => 'Garantie Réparation',
            'complaint' => 'Réclamation',
            'refund' => 'Remboursement',
            'other' => 'Autre',
            default => $this->type,
        };
    }

    public function getStatusNameAttribute(): string
    {
        return match($this->status) {
            'open' => 'Ouvert',
            'in_progress' => 'En cours',
            'waiting_customer' => 'Attente client',
            'waiting_parts' => 'Attente pièces',
            'resolved' => 'Résolu',
            'closed' => 'Fermé',
            'rejected' => 'Rejeté',
            default => $this->status,
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'open' => 'primary',
            'in_progress' => 'info',
            'waiting_customer' => 'warning',
            'waiting_parts' => 'secondary',
            'resolved' => 'success',
            'closed' => 'dark',
            'rejected' => 'danger',
            default => 'secondary',
        };
    }

    public function getPriorityNameAttribute(): string
    {
        return match($this->priority) {
            'low' => 'Basse',
            'medium' => 'Moyenne',
            'high' => 'Haute',
            'urgent' => 'Urgente',
            default => $this->priority,
        };
    }

    public function getPriorityColorAttribute(): string
    {
        return match($this->priority) {
            'low' => 'secondary',
            'medium' => 'info',
            'high' => 'warning',
            'urgent' => 'danger',
            default => 'secondary',
        };
    }

    // Scopes
    public function scopeOpen($query)
    {
        return $query->whereIn('status', ['open', 'in_progress', 'waiting_customer', 'waiting_parts']);
    }

    public function scopeClosed($query)
    {
        return $query->whereIn('status', ['resolved', 'closed', 'rejected']);
    }

    public function scopeUrgent($query)
    {
        return $query->where('priority', 'urgent');
    }
}
