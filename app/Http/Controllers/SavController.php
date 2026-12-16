<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\HasHttpStatus;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SavTicket;
use App\Models\SavTicketComment;
use App\Models\Shop;
use App\Models\User;
use App\Services\SavService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SavController extends Controller
{
    public function __construct(
        private readonly SavService $savService,
    ) {}

    /**
     * Liste des tickets SAV
     * Admin voit toutes les boutiques, autres voient leur boutique
     */
    /**
     * Tickets selon les filtres de la liste (écran et PDF). L'admin voit toutes les boutiques,
     * la caissière seulement la sienne (le filtre boutique est ignoré pour elle).
     *
     * @return \Illuminate\Database\Eloquent\Builder<SavTicket>
     */
    private function filteredTickets(Request $request, bool $isAdmin)
    {
        $shopId = $request->input('shop_id');

        if ($isAdmin) {
            $query = SavTicket::withoutGlobalScope('shop');
            if ($shopId) {
                $query->where('shop_id', $shopId);
            }
        } else {
            $query = SavTicket::query();
        }

        // Filtres
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->priority);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('ticket_number', 'like', "%{$search}%")
                  ->orWhere('issue_description', 'like', "%{$search}%")
                  ->orWhereHas('customer', fn($cq) => $cq->search($search))
                  ->orWhereHas('sale', fn($sq) => $sq->withoutGlobalScopes()->whereHas('reseller', fn($rq) => $rq->search($search)))
                  ->orWhereHas('repair', fn($rq) => $rq->withoutGlobalScopes()->whereHas('customer', fn($cq) => $cq->withoutGlobalScopes()->search($search)));
            });
        }

        return $query;
    }

    public function index(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $isAdmin = $user->hasRole('admin');
        $shopId = $request->input('shop_id');

        $query = $this->filteredTickets($request, $isAdmin)
            ->with(array_merge(['customer', 'sale.reseller', 'repair.customer', 'product', 'creator', 'assignedUser'], $isAdmin ? ['shop'] : []));

        // Statistiques (avec filtre boutique pour admin)
        $statsQuery = $isAdmin ? SavTicket::withoutGlobalScope('shop') : SavTicket::query();
        if ($isAdmin && $shopId) {
            $statsQuery->where('shop_id', $shopId);
        }
        
        $stats = [
            'total' => (clone $statsQuery)->count(),
            'open' => (clone $statsQuery)->open()->count(),
            'urgent' => (clone $statsQuery)->open()->urgent()->count(),
            'resolved_today' => (clone $statsQuery)->whereDate('resolved_at', today())->count(),
        ];
        
        $shops = $isAdmin ? Shop::active()->orderBy('name')->get() : collect();

        $tickets = $query->latest()->paginate(20)->withQueryString();

        return view('sav.index', compact('tickets', 'stats', 'shops'));
    }

    /** Liste des tickets SAV en PDF, selon les filtres de la liste. */
    public function listPdf(Request $request)
    {
        /** @var \App\Models\User $user */
        $user    = Auth::user();
        $isAdmin = $user->hasRole('admin');

        $query      = $this->filteredTickets($request, $isAdmin);
        $totalCount = (clone $query)->count();
        $tickets    = $query->with(['customer', 'sale.reseller', 'repair.customer', 'product', 'assignedUser', 'shop'])
            ->latest()->limit(500)->get();

        $shopId = $isAdmin ? $request->input('shop_id') : $user->shop_id;
        $shop   = $shopId ? Shop::find($shopId) : null;
        $sample = new SavTicket();
        $label  = function (string $field, string $accessor) use ($request, $sample) {
            if (! $request->filled($field)) {
                return null;
            }
            $sample->setAttribute($field, $request->input($field));

            return $sample->getAttribute($accessor);
        };

        $filterLabels = array_values(array_filter([
            $shop ? 'Boutique : ' . $shop->name : 'Toutes boutiques',
            ($s = $label('status', 'status_name')) ? 'Statut : ' . $s : null,
            ($t = $label('type', 'type_name')) ? 'Type : ' . $t : null,
            ($p = $label('priority', 'priority_name')) ? 'Priorité : ' . $p : null,
            $request->filled('search') ? 'Recherche : « ' . $request->search . ' »' : null,
        ]));
        $showShop = $shop === null;
        $dateFrom = $request->date_from;
        $dateTo   = $request->date_to;

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('sav.list-pdf', compact('tickets', 'totalCount', 'filterLabels', 'showShop', 'dateFrom', 'dateTo'))
            ->setPaper('a4', 'landscape')
            ->download('sav-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Formulaire de création
     */
    public function create(Request $request)
    {
        $customers = Customer::orderBy('first_name')->get();
        $products = Product::where('is_active', true)->orderBy('name')->get();
        $shopId = auth()->user()->shop_id;
        $users = User::whereHas('roles', function($q) {
            $q->whereIn('name', ['admin', 'caissiere']);
        })->where(function($q) use ($shopId) {
            $q->whereHas('roles', fn($r) => $r->where('name', 'admin'))
              ->orWhere('shop_id', $shopId);
        })->get();
        
        // Pré-remplir si vente spécifiée
        $sale = null;
        if ($request->filled('sale_id')) {
            $sale = Sale::with(['customer', 'items.product'])->find($request->sale_id);
        }

        // Pré-remplir si réparation spécifiée
        $repair = null;
        if ($request->filled('repair_id')) {
            $repair = Repair::with(['customer'])->find($request->repair_id);
        }

        return view('sav.create', compact('customers', 'products', 'users', 'sale', 'repair'));
    }

    /**
     * Enregistrer un nouveau ticket
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'sale_id' => 'nullable|exists:sales,id',
            'repair_id' => 'nullable|exists:repairs,id',
            'product_id' => 'nullable|exists:products,id',
            'type' => 'required|in:return,exchange,warranty,repair_warranty,complaint,refund,other',
            'product_name' => 'nullable|string|max:255',
            'product_serial' => 'nullable|string|max:255',
            'purchase_date' => 'nullable|date',
            'issue_description' => 'required|string',
            'customer_request' => 'nullable|string',
            'priority' => 'required|in:low,medium,high,urgent',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        // HasHttpStatus (cross-boutique, doublon, garantie expirée) est géré par
        // le handler global : back()->withInput()->with('error', ...) automatique.
        $this->savService->validateTicketCreation($validated, auth()->user()->shop_id);

        $ticket = $this->savService->createTicket($validated, Auth::id());

        return redirect()->route('sav.show', $ticket)
            ->with('success', "Ticket SAV {$ticket->ticket_number} créé avec succès.");
    }

    /**
     * Afficher un ticket
     */
    public function show(SavTicket $sav)
    {
        $sav->load(['customer', 'sale.reseller', 'sale.items.product', 'repair.customer', 'product', 'creator', 'assignedUser', 'comments.user']);
        
        $shopId = auth()->user()->shop_id;
        $users = User::whereHas('roles', function($q) {
            $q->whereIn('name', ['admin', 'caissiere']);
        })->where(function($q) use ($shopId) {
            $q->whereHas('roles', fn($r) => $r->where('name', 'admin'))
              ->orWhere('shop_id', $shopId);
        })->get();

        return view('sav.show', compact('sav', 'users'));
    }

    /**
     * Mettre à jour le statut
     */
    public function updateStatus(Request $request, SavTicket $sav)
    {
        $validated = $request->validate([
            'status' => 'required|in:open,in_progress,waiting_customer,waiting_parts,resolved,closed,rejected',
            // Pas d'« exchanged » : il ne sortait aucun produit du stock. Un échange = retour SAV + nouvelle vente.
            'resolution_type' => 'nullable|required_if:status,resolved,closed|in:repaired,refunded,rejected,no_action,other',
            'resolution_notes' => 'nullable|string',
        ]);

        $this->savService->updateTicketStatus($sav, $validated, Auth::id());

        return back()->with('success', 'Statut mis à jour avec succès.');
    }

    /**
     * Assigner un ticket
     */
    public function assign(Request $request, SavTicket $sav)
    {
        $validated = $request->validate([
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        $assignedTo = isset($validated['assigned_to']) ? (int) $validated['assigned_to'] : null;
        $this->savService->assignTicket($sav, $assignedTo, Auth::id());

        return back()->with('success', 'Ticket assigné avec succès.');
    }

    /**
     * Ajouter un commentaire
     */
    public function addComment(Request $request, SavTicket $sav)
    {
        $validated = $request->validate([
            'comment' => 'required|string',
            'is_internal' => 'boolean',
        ]);

        $validated['sav_ticket_id'] = $sav->id;
        $validated['user_id'] = Auth::id();
        $validated['is_internal'] = $request->has('is_internal');

        SavTicketComment::create($validated);

        return back()->with('success', 'Commentaire ajouté.');
    }

    /**
     * Recherche rapide de vente pour SAV
     */
    public function searchSale(Request $request)
    {
        // Même règle que l'écran (2 caractères minimum) : vide ou trop court = aucun résultat.
        $search = trim((string) $request->input('q', ''));
        if (mb_strlen($search) < 2) {
            return response()->json([]);
        }

        // Extraire le numéro de facture depuis un QR code (URL de suivi ou scan direct)
        if (str_contains($search, '/track/sale/')) {
            $search = last(explode('/', rtrim($search, '/')));
        } elseif (str_contains($search, '/track/recu/')) {
            // Nouveau QR code : jeton secret → numéro de facture
            $token  = last(explode('/', rtrim($search, '/')));
            $search = Sale::where('public_token', $token)->value('invoice_number') ?? $token;
        }

        $sales = Sale::with(['customer', 'reseller', 'items.product'])
            ->where(function($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', function($q2) use ($search) {
                      $q2->where('phone', 'like', "%{$search}%");
                  });
            })
            ->limit(10)
            ->get()
            ->map(function($sale) {
                $warranty = $this->savService->calculateSaleWarranty($sale);

                return [
                    'id' => $sale->id,
                    'invoice_number' => $sale->invoice_number,
                    'total_amount' => $sale->total_amount,
                    'created_at' => $sale->created_at,
                    'completed_at' => $sale->completed_at,
                    'warranty_valid' => $warranty['valid'],
                    'warranty_expiry' => $warranty['expiry']->format('d/m/Y'),
                    'warranty_days_remaining' => $warranty['days_remaining'],
                    'client_name' => $sale->client_name,
                    'customer' => $sale->customer ? [
                        'id'        => $sale->customer->id,
                        'full_name' => trim($sale->customer->full_name) ?: ($sale->customer->phone ?? 'Client'),
                        'phone'     => $sale->customer->phone,
                    ] : null,
                    'items' => $sale->items->map(fn($item) => [
                        'product_id' => $item->product_id,
                        'product_name' => $item->product->name ?? 'Produit',
                        'quantity' => $item->quantity,
                    ]),
                ];
            });

        return response()->json($sales);
    }

    /**
     * Recherche rapide de réparation pour SAV
     */
    public function searchRepair(Request $request)
    {
        // Même règle que l'écran (2 caractères minimum) : vide ou trop court = aucun résultat.
        $search = trim((string) $request->input('q', ''));
        if (mb_strlen($search) < 2) {
            return response()->json([]);
        }

        // Extraire le numéro depuis un QR code scané
        // Format URL tracking : https://.../track/repair/REP-0001
        if (str_contains($search, '/track/repair/')) {
            $search = last(explode('/', rtrim($search, '/')));
        } elseif (str_contains($search, '/track/reparation/')) {
            // Nouveau QR code : jeton secret → numéro de réparation
            $token  = last(explode('/', rtrim($search, '/')));
            $search = Repair::where('public_token', $token)->value('repair_number') ?? $token;
        }
        // Format autocollant : "N°: REP-0001\nClient: ..." (avec \n littéral ou espace)
        if (preg_match('/N[°o]\s*:\s*([A-Z0-9\-]+)/i', $search, $m)) {
            $search = $m[1];
        }

        $repairs = Repair::with(['customer'])
            ->whereIn('status', ['delivered', 'repaired', 'ready_for_pickup']) // Réparations terminées ou livrées
            ->where(function($query) use ($search) {
                $query->where('repair_number', 'like', "%{$search}%")
                      ->orWhere('device_imei', 'like', "%{$search}%")
                      ->orWhereHas('customer', function($q) use ($search) {
                          $q->where('phone', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%");
                      });
            })
            ->orderBy('updated_at', 'desc')
            ->limit(10)
            ->get()
            ->map(function($repair) {
                $warranty = $this->savService->calculateRepairWarranty($repair);

                return [
                    'id' => $repair->id,
                    'repair_number' => $repair->repair_number,
                    'device_brand' => $repair->device_brand,
                    'device_model' => $repair->device_model,
                    'status' => $repair->status,
                    'status_label' => $repair->status_label,
                    'delivered_at' => $repair->delivered_at,
                    'repaired_at' => $repair->repaired_at,
                    'warranty_valid' => $warranty['valid'],
                    'warranty_expiry' => $warranty['expiry']?->format('d/m/Y'),
                    'warranty_days_remaining' => $warranty['days_remaining'],
                    'customer' => $repair->customer ? [
                        'name'  => trim($repair->customer->full_name ?? '') ?: ($repair->customer->phone ?? 'Client'),
                        'phone' => $repair->customer->phone,
                    ] : null,
                ];
            });

        return response()->json($repairs);
    }

    /**
     * Tableau de bord SAV
     */
    public function dashboard()
    {
        // Calcul en PHP plutôt que TIMESTAMPDIFF() (MySQL uniquement, absent de
        // SQLite utilisé par la suite de tests) : portable sur les deux moteurs.
        $resolvedTickets = SavTicket::whereNotNull('resolved_at')->get(['created_at', 'resolved_at']);
        $avgResolutionTime = $resolvedTickets->isNotEmpty()
            ? $resolvedTickets->avg(fn($t) => $t->created_at->diffInHours($t->resolved_at))
            : null;

        $stats = [
            'total_open' => SavTicket::open()->count(),
            'urgent' => SavTicket::open()->where('priority', 'urgent')->count(),
            'high' => SavTicket::open()->where('priority', 'high')->count(),
            'waiting_customer' => SavTicket::where('status', 'waiting_customer')->count(),
            'resolved_this_month' => SavTicket::whereMonth('resolved_at', now()->month)->count(),
            'avg_resolution_time' => $avgResolutionTime,
        ];

        // Tickets par type
        $byType = SavTicket::selectRaw('type, COUNT(*) as count')
            ->groupBy('type')
            ->get();

        // Tickets ouverts récents
        $recentOpen = SavTicket::open()
            ->with(['customer', 'assignedUser'])
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END")
            ->latest()
            ->limit(10)
            ->get();

        // Tickets non assignés
        $unassigned = SavTicket::open()
            ->whereNull('assigned_to')
            ->count();

        return view('sav.dashboard', compact('stats', 'byType', 'recentOpen', 'unassigned'));
    }

    /**
     * Formulaire de retour en stock
     */
    public function stockReturnForm(SavTicket $ticket)
    {
        $ticket->load(['customer', 'product']);

        // Mêmes règles que le serveur : articles du dossier, moins ceux déjà revenus.
        $invoiceQuantities = array_filter($this->savService->returnableQuantities($ticket)); // product_id => quantité max
        $products          = Product::whereIn('id', array_keys($invoiceQuantities))->get();

        return view('sav.stock-return', compact('ticket', 'products', 'invoiceQuantities'));
    }

    /**
     * Effectuer le retour en stock
     */
    public function processStockReturn(Request $request, SavTicket $ticket)
    {
        $validated = $request->validate([
            'products'              => 'required|array|min:1',
            'products.*.product_id' => 'required|exists:products,id',
            'products.*.quantity'   => 'required|integer|min:1',
            'products.*.condition'  => 'required|in:new,good,damaged,defective',
            'refund_damaged'        => 'boolean',
            'refund_method'         => 'nullable|in:cash,mobile_money,card',
            'return_notes'          => 'nullable|string|max:1000',
        ]);

        try {
            $result = $this->savService->processStockReturn($ticket, $validated, Auth::id());

            $message = "Retour en stock effectué avec succès. {$result['total_returned']} article(s) remis en stock.";
            if ($result['cash_refund'] > 0) {
                $message .= " Remboursement de " . number_format($result['cash_refund'], 0, ',', ' ') . " F sorti de la caisse.";
            } elseif ($result['total_refund'] > 0) {
                $message .= " Montant payé déjà rendu : aucun remboursement.";
            }
            $message .= ' Ticket passé en « Résolu ».';


            return redirect()->route('sav.show', $ticket)->with('success', $message);

        } catch (HasHttpStatus $e) {
            throw $e; // message + code HTTP gérés par le handler global (bootstrap/app.php)
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'Erreur lors du retour en stock'));
        }
    }

    /**
     * Annuler un retour en stock
     */
    public function cancelStockReturn(SavTicket $ticket)
    {
        try {
            $refundAmount = (float) ($ticket->refund_amount ?? 0);
            $this->savService->cancelStockReturn($ticket, Auth::id());

            $message = 'Le retour en stock a été annulé.';
            if ($refundAmount > 0) {
                $message .= " Le remboursement de " . number_format($refundAmount, 0, ',', ' ') . " F a été annulé.";
            }

            return back()->with('success', $message);

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'sav.annulation'));
        }
    }

    /**
     * Formulaire de remplacement de pièce pour SAV réparation
     */
    public function replacePartForm(SavTicket $ticket)
    {
        if (!$ticket->repair_id) {
            return back()->with('error', 'Ce ticket SAV n\'est pas lié à une réparation.');
        }

        $ticket->load(['repair.parts.product.category', 'repair.technician']);
        
        // Pièces de rechange disponibles
        $spareParts = Product::with('category')
            ->where('is_active', true)
            ->where('quantity_in_stock', '>', 0)
            ->orderBy('name')
            ->get();

        return view('sav.replace-part', compact('ticket', 'spareParts'));
    }

    /**
     * Traiter le remplacement de pièce défectueuse
     * Déduit le coût de la pièce défectueuse du CA du technicien
     */
    public function processReplacePart(Request $request, SavTicket $ticket)
    {
        if (!$ticket->repair_id) {
            return back()->with('error', 'Ce ticket SAV n\'est pas lié à une réparation.');
        }

        $validated = $request->validate([
            'original_repair_part_id' => 'required|exists:repair_parts,id',
            'replacement_product_id' => 'required|exists:products,id',
            'quantity' => 'required|integer|min:1',
            'reason' => 'nullable|string|max:500',
        ]);

        $ticket->load(['repair.technician', 'repair.parts']);

        // Vérifier que la pièce originale appartient à cette réparation
        $originalPart = $ticket->repair->parts()->find($validated['original_repair_part_id']);
        if (!$originalPart) {
            return back()->with('error', 'Cette pièce ne fait pas partie de la réparation.');
        }

        try {
            $replacedPart = $this->savService->processReplacePart($ticket, $validated, Auth::id());
            $cost = number_format((float) $replacedPart->defective_part_cost, 0, ',', ' ');

            return redirect()->route('sav.show', $ticket)
                ->with('success', "Pièce remplacée avec succès. {$cost} F déduits du CA du technicien.");

        } catch (HasHttpStatus $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $this->handleException($e, 'Erreur lors du remplacement'));
        }
    }
}
