<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modèle pour les pièces remplacées lors d'un SAV réparation
 * Permet de suivre les pièces défectueuses et de déduire leur coût du CA du technicien
 */
class SavReplacedPart extends Model
{
    use HasFactory;

    protected $fillable = [
        'sav_ticket_id',
        'repair_id',
        'original_repair_part_id',
        'defective_product_id',
        'replacement_product_id',
        'technician_id',
        'quantity',
        'defective_part_cost',
        'replacement_part_cost',
        'reason',
        'ca_deducted',
        'deducted_at',
        'deducted_by',
    ];

    protected $casts = [
        'defective_part_cost' => 'decimal:2',
        'replacement_part_cost' => 'decimal:2',
        'ca_deducted' => 'boolean',
        'deducted_at' => 'datetime',
    ];

    // Relations
    public function savTicket(): BelongsTo
    {
        return $this->belongsTo(SavTicket::class);
    }

    public function repair(): BelongsTo
    {
        return $this->belongsTo(Repair::class);
    }

    public function defectiveProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'defective_product_id');
    }

    public function replacementProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'replacement_product_id');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function deductedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deducted_by');
    }

    /**
     * Scope: Déductions du jour pour un technicien
     */
    public function scopeForTechnicianToday($query, int $technicianId)
    {
        return $query->where('technician_id', $technicianId)
            ->where('ca_deducted', true)
            ->whereDate('deducted_at', today());
    }

    /**
     * Scope: Déductions du mois pour un technicien
     */
    public function scopeForTechnicianMonth($query, int $technicianId)
    {
        return $query->where('technician_id', $technicianId)
            ->where('ca_deducted', true)
            ->whereMonth('deducted_at', now()->month)
            ->whereYear('deducted_at', now()->year);
    }
}
