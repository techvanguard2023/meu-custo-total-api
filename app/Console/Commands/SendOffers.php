<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\OfferDelivery;
use App\Models\OfferSeries;
use App\Services\OfferPublisher;
use Illuminate\Console\Command;

/** Fila das ofertas: uma entrega por loja a cada minuto (espaçado, pra não parecer disparo em massa). */
class SendOffers extends Command
{
    protected $signature = 'offers:send';

    protected $description = 'Envia a próxima oferta pendente de cada loja nos grupos/canais de ofertas';

    public function handle(OfferPublisher $publisher): int
    {
        $companyIds = OfferDelivery::where('status', OfferDelivery::STATUS_PENDING)->distinct()->pluck('company_id');

        foreach (Company::active()->whereIn('id', $companyIds)->get() as $company) {
            // WhatsApp: uma por minuto (espaçado, pra não parecer disparo em massa)
            $delivery = $publisher->sendNext($company, OfferSeries::PLATFORM_WHATSAPP);
            if ($delivery) {
                $this->line("Empresa #{$company->id}: {$delivery->target_label} → {$delivery->status}");
            }

            // Telegram: API oficial, sem esse risco — sai tudo o que estiver na fila (até 20 por minuto por loja)
            for ($i = 0; $i < 20; $i++) {
                $delivery = $publisher->sendNext($company, OfferSeries::PLATFORM_TELEGRAM);
                if (! $delivery || $delivery->status === OfferDelivery::STATUS_PENDING) {
                    break;
                }
                $this->line("Empresa #{$company->id}: {$delivery->target_label} → {$delivery->status}");
            }
        }

        return self::SUCCESS;
    }
}
