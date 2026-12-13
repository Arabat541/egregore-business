<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SavTicket;
use Illuminate\Support\Collection;

final class CustomerService
{
    /** Au moins 8 chiffres, quels que soient les espaces, points ou tirets. */
    public const PHONE_RULE    = '/^(?:\D*\d){8,}\D*$/';
    public const PHONE_MESSAGE = 'Le téléphone doit contenir au moins 8 chiffres.';

    /** Chiffres seuls, sans l'indicatif +225 : « 07 08 09 10 11 » = « +225 0708091011 ». */
    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return strlen($digits) > 10 && str_starts_with($digits, '225') ? substr($digits, 3) : $digits;
    }

    /** Client dont le numéro est le même, une fois espaces, points, tirets et indicatif retirés. */
    public function findByPhone(string $phone): ?Customer
    {
        $digits = self::normalizePhone($phone);
        if (strlen($digits) < 8) {
            return null;
        }

        // Présélection en base sur les 8 derniers chiffres, comparaison exacte ensuite
        return Customer::whereRaw(
            "REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', ''), '+', '') LIKE ?",
            ['%' . substr($digits, -8)]
        )->get()->first(fn(Customer $c) => self::normalizePhone((string) $c->phone) === $digits);
    }

    /**
     * Les clients sont partagés entre boutiques : si le numéro de téléphone
     * existe déjà, on retourne le client existant plutôt que d'en créer un doublon.
     *
     * @return array{customer: Customer, created: bool}
     */
    public function findOrCreate(array $validated, ?int $registeredAtShopId = null): array
    {
        $existing = $this->findByPhone((string) $validated['phone']);
        if ($existing) {
            return ['customer' => $existing, 'created' => false];
        }

        $customer = Customer::create([...$validated, 'shop_id' => $registeredAtShopId]);

        ActivityLog::log('create', $customer, null, $customer->toArray(), "Création client: {$customer->full_name}");

        return ['customer' => $customer, 'created' => true];
    }

    public function update(Customer $customer, array $validated): Customer
    {
        $oldValues = $customer->toArray();
        $customer->update($validated);

        ActivityLog::log('update', $customer, $oldValues, $customer->toArray(), "Modification client: {$customer->full_name}");

        return $customer;
    }

    /**
     * Statistiques agrégées affichées sur la fiche client.
     *
     * @param  Collection<int,Sale>      $sales
     * @param  Collection<int,Repair>    $repairs
     * @param  Collection<int,SavTicket> $savTickets
     * @return array<string,mixed>
     */
    public function getStats(Collection $sales, Collection $repairs, Collection $savTickets, Collection $payments): array
    {
        $totalReceived = $payments->where('direction', 'income')->sum('amount')
            - $payments->where('direction', 'expense')->sum('amount');

        return [
            'total_sales'        => $sales->count(),
            'total_sales_amount' => $sales->where('payment_status', '!=', 'cancelled')->sum('total_amount'),
            'total_repairs'      => $repairs->count(),
            'active_repairs'     => $repairs->whereNotIn('status', ['delivered', 'cancelled'])->count(),
            'total_sav'          => $savTickets->count(),
            'open_sav'           => $savTickets->whereNotIn('status', ['resolved', 'closed'])->count(),
            'last_visit'         => collect([$sales->max('created_at'), $repairs->max('created_at')])->filter()->max(),
            'credit_outstanding' => $sales->where('payment_status', 'credit')->sum(fn($s) => $s->total_amount - $s->amount_paid),
            'total_received'     => $totalReceived,
        ];
    }

    /**
     * Construit l'historique réel des paiements du client à partir des transactions
     * de caisse liées à ses ventes, réparations (acomptes + soldes) et tickets SAV
     * (remboursements) — plus fiable que de re-dériver depuis les montants des ventes,
     * car un même dossier de réparation peut générer plusieurs encaissements distincts.
     *
     * @param  Collection<int,Sale>      $sales
     * @param  Collection<int,Repair>    $repairs
     * @param  Collection<int,SavTicket> $savTickets
     */
    public function buildPaymentHistory(Collection $sales, Collection $repairs, Collection $savTickets): Collection
    {
        $saleIds      = $sales->pluck('id');
        $repairIds    = $repairs->pluck('id');
        $savTicketIds = $savTickets->pluck('id');

        return CashTransaction::with(['transactionable', 'cashRegister.user', 'cashRegister.shop'])
            ->where(function ($q) use ($saleIds, $repairIds, $savTicketIds) {
                $q->where(fn($sq) => $sq->where('transactionable_type', Sale::class)->whereIn('transactionable_id', $saleIds))
                  ->orWhere(fn($sq) => $sq->where('transactionable_type', Repair::class)->whereIn('transactionable_id', $repairIds))
                  ->orWhere(fn($sq) => $sq->where('transactionable_type', SavTicket::class)->whereIn('transactionable_id', $savTicketIds));
            })
            ->orderByDesc('created_at')
            ->get()
            ->map(function (CashTransaction $tx) {
                $reference = match (true) {
                    $tx->transactionable instanceof Sale      => $tx->transactionable->invoice_number,
                    $tx->transactionable instanceof Repair    => $tx->transactionable->repair_number,
                    $tx->transactionable instanceof SavTicket => $tx->transactionable->ticket_number,
                    default => null,
                };

                return [
                    'date'                 => $tx->created_at,
                    'category_label'       => $tx->category_label,
                    'reference'            => $reference,
                    'description'          => $tx->description,
                    'amount'               => (float) $tx->amount,
                    'direction'            => $tx->type, // income|expense
                    'payment_method_label' => $tx->payment_method_label,
                    'cashier'              => $tx->cashRegister?->user?->name,
                    'shop'                 => $tx->cashRegister?->shop?->name,
                ];
            });
    }
}
