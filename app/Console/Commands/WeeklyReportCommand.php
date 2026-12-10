<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\Shop;
use App\Services\NotificationService;
use App\Services\Reports\FinancialReportService;
use Illuminate\Console\Command;

/**
 * Génère un rapport hebdomadaire de CA par boutique
 * et le diffuse en notification interne aux admins de chaque boutique.
 */
class WeeklyReportCommand extends Command
{
    protected $signature = 'app:weekly-report
                            {--weeks=1 : Nombre de semaines à couvrir}';
    protected $description = 'Envoie un rapport hebdomadaire de CA aux admins (par boutique)';

    public function handle(FinancialReportService $financial, NotificationService $notifications): int
    {
        $weeks = (int) $this->option('weeks');
        $from  = now()->subWeeks($weeks)->startOfWeek()->format('Y-m-d');
        $to    = now()->subWeek()->endOfWeek()->format('Y-m-d'); // dimanche dernier : semaines complètes, sans le lundi en cours
        $fmt   = fn(float $v) => number_format($v, 0, ',', ' ');

        Shop::where('is_active', true)->each(function ($shop) use ($financial, $notifications, $from, $to, $fmt) {
            $shopAdmins = $notifications->shopAdmins($shop->id);

            if ($shopAdmins->isEmpty()) {
                return;
            }

            // Mêmes calculs que /reports/financial pour garantir la cohérence
            $sav = $financial->getSavImpact($from, $to, $shop->id);
            $revenue = $financial->getRevenue(
                $from, $to, $shop->id,
                $sav['savExchangeGains'], $sav['savRefunds'], $sav['savExchangeLosses']
            );
            $expensesData = $financial->getExpenses($from, $to, $shop->id);
            $margin = $financial->getMargin(
                $from, $to, $shop->id,
                $revenue['salesRevenue'], $revenue['repairsRevenue'],
                $sav['savTotalImpact'], $expensesData['totalExpenses']
            );

            $period  = \Carbon\Carbon::parse($from)->format('d/m') . ' – ' . \Carbon\Carbon::parse($to)->format('d/m/Y');
            $title   = "[{$shop->name}] Rapport semaine du {$period}";
            $message = implode(' | ', [
                "CA: {$fmt($revenue['totalRevenue'])} F",
                "Ventes: {$fmt($revenue['salesRevenue'])} F",
                "Répar.: {$fmt($revenue['repairsRevenue'])} F",
                "Dépenses: {$fmt($expensesData['totalExpenses'])} F",
                "Bénéfice net: {$fmt($margin['finalNetProfit'])} F",
            ]);

            foreach ($shopAdmins as $admin) {
                Notification::create([
                    'user_id'      => $admin->id,
                    'type'         => Notification::TYPE_SYSTEM,
                    'title'        => $title,
                    'message'      => $message,
                    'icon'         => 'bi-bar-chart-line',
                    'color'        => 'primary',
                    'link'         => route('admin.reports.index'),
                    'is_important' => false,
                    'play_sound'   => false,
                ]);
            }

            $this->info("{$shop->name}: {$title}");
            $this->line($message);
        });

        return Command::SUCCESS;
    }
}
