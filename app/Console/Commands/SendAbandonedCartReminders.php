<?php

namespace App\Console\Commands;

use App\Models\CatalogCart;
use App\Models\Company;
use App\Services\AbandonedCarts;
use App\Support\Delivery;
use Illuminate\Console\Command;

/**
 * Carrinho abandonado: lembrete automático pelo WhatsApp da loja (lojas Pro que ligaram em Vendas → Carrinhos
 * abandonados). Roda a cada 15 minutos e só envia das 9h às 21h (Brasília); cada carrinho lembra uma vez, só os
 * largados há mais de X horas e há menos de 3 dias (ligar o lembrete não dispara para carrinhos antigos), até 20 por
 * loja por rodada. Também apaga carrinhos com mais de 90 dias.
 */
class SendAbandonedCartReminders extends Command
{
    protected $signature = 'carts:remind-abandoned';

    protected $description = 'Lembra pelo WhatsApp os clientes que deixaram itens no carrinho do catálogo';

    private const MAX_AGE_HOURS = 72;

    private const PER_STORE = 20;

    public function handle(AbandonedCarts $carts): int
    {
        CatalogCart::where('updated_at', '<', now()->subDays(90))->delete();

        $hour = (int) now(Delivery::TZ)->format('G');
        if ($hour < 9 || $hour >= 21) {
            return self::SUCCESS;
        }

        $companies = Company::whereNotNull('whatsapp_session_name')
            ->whereHas('setting', fn ($q) => $q->where('abandoned_cart_reminder', true))
            ->with('setting')
            ->get()
            ->filter(fn (Company $c) => AbandonedCarts::autoReminderOn($c) && $c->hasCatalogActive());

        foreach ($companies as $company) {
            $hours = AbandonedCarts::settingsFor($company)['hours'];
            $candidates = CatalogCart::where('company_id', $company->id)
                ->abandoned()
                ->whereNull('reminded_at')
                ->where('last_activity_at', '<=', now()->subHours($hours))
                ->where('last_activity_at', '>=', now()->subHours(self::MAX_AGE_HOURS))
                ->where(fn ($q) => $q->whereNotNull('customer_id')->orWhereNotNull('phone'))
                ->with('customer')
                ->orderBy('last_activity_at')
                ->limit(50)
                ->get();

            $sent = 0;
            foreach ($candidates as $cart) {
                if ($sent >= self::PER_STORE) {
                    break;
                }
                $cart->setRelation('company', $company);
                if (! $cart->contactPhone() || $carts->boughtAfter($cart)) {
                    // Não tem como lembrar (ou já comprou): marca pra não olhar de novo
                    $cart->forceFill(['reminded_at' => now(), 'reminded_by' => 'skipped'])->save();

                    continue;
                }
                $result = $carts->remind($cart, 'auto');
                if ($result['sent']) {
                    $sent++;
                } elseif ($result['reason'] === 'not_connected') {
                    break;
                } elseif (in_array($result['reason'], ['not_on_whatsapp', 'no_phone'], true)) {
                    $cart->forceFill(['reminded_at' => now(), 'reminded_by' => 'skipped'])->save();
                }
            }
            if ($sent) {
                $this->line("Loja #{$company->id}: {$sent} lembrete(s) de carrinho");
            }
        }

        return self::SUCCESS;
    }
}
