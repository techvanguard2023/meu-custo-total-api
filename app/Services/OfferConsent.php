<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Customer;
use App\Models\OfferConsentEvent;
use App\Models\OfferSeries;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Aceite do cliente para os grupos de ofertas da loja. Ninguém é adicionado ao grupo: quem aceita recebe o link fixo
 * das ofertas (/ofertas/{slug}, que leva ao grupo com vaga) e entra com um toque.
 *
 * Situações: pending (a loja pediu, esperando o SIM), accepted, refused, left (saiu / pediu para sair).
 * Origens: request (marcado no cadastro → mensagem pedindo o SIM), whatsapp_reply (respondeu SIM a essa mensagem),
 * bot (aceitou no atendimento do bot), cashier (presencial, no Caixa), manual (o lojista confirmou ou tirou),
 * phone_changed (o telefone mudou: o aceite era do número antigo).
 */
class OfferConsent
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const REFUSED = 'refused';
    public const LEFT = 'left';

    /** Quem recusou só é perguntado de novo depois disto */
    public const ASK_AGAIN_AFTER_DAYS = 180;

    public function __construct(private WahaClient $waha) {}

    /** A série que recebe os convites: a das ofertas da loja (não a dos achadinhos), ativa e no plano Pro. */
    public function series(Company $company): ?OfferSeries
    {
        if (! $company->isPro()) {
            return null;
        }

        return OfferSeries::where('company_id', $company->id)
            ->where('active', true)
            ->where(fn ($q) => $q->where('purpose', OfferSeries::PURPOSE_STORE)->orWhereNull('purpose'))
            ->orderByRaw('platform = ? desc', [OfferSeries::PLATFORM_WHATSAPP])
            ->orderBy('id')
            ->first();
    }

    public function inviteUrl(Company $company): ?string
    {
        $series = $this->series($company);

        return $series ? $company->offersOrigin().'/ofertas/'.$series->slug : null;
    }

    /** Pode perguntar: a loja tem grupo, o cliente nunca respondeu (ou recusou faz tempo) e não saiu. */
    public function shouldAsk(Company $company, ?Customer $customer): bool
    {
        if (! $this->series($company)) {
            return false;
        }
        if (! $customer || $customer->offer_consent_status === null) {
            return true;
        }

        return $customer->offer_consent_status === self::REFUSED
            && $customer->offer_consent_at?->lt(now()->subDays(self::ASK_AGAIN_AFTER_DAYS));
    }

    public function record(Customer $customer, ?string $status, string $source, ?User $by = null, ?string $evidence = null): Customer
    {
        DB::transaction(function () use ($customer, $status, $source, $by, $evidence) {
            $customer->forceFill([
                'offer_consent_status' => $status,
                'offer_consent_source' => $status ? $source : null,
                'offer_consent_at' => $status ? now() : null,
            ])->saveQuietly();

            OfferConsentEvent::create([
                'company_id' => $customer->company_id,
                'customer_id' => $customer->id,
                'user_id' => $by?->id,
                'phone' => $customer->phone,
                'status' => $status,
                'source' => $source,
                'evidence' => $evidence !== null ? mb_substr(trim($evidence), 0, 1000) : null,
            ]);
        });

        return $customer;
    }

    public function questionText(Company $company): string
    {
        return "Quer receber as ofertas da {$company->name} no nosso grupo do WhatsApp? Você pode sair quando quiser.";
    }

    /** Marcado no cadastro: fica pendente e o cliente recebe a pergunta pelo WhatsApp da loja (só vale com o SIM dele). */
    public function requestConfirmation(Customer $customer, User $by): array
    {
        $company = $customer->company;
        $text = "Olá, {$this->firstName($customer)}! Aqui é da {$company->name}. {$this->questionText($company)}\n\n"
            .'Responda *SIM* para receber o link do grupo. Se não quiser, é só ignorar esta mensagem.';

        $result = $this->send($customer, $text);
        if ($result['sent']) {
            $this->record($customer, self::PENDING, 'request', $by);
        }

        return $result;
    }

    /** Manda o link do grupo para quem aceitou. Sem o WhatsApp da loja: o texto volta para o lojista mandar. */
    public function sendInvite(Customer $customer): array
    {
        $company = $customer->company;
        $url = $this->inviteUrl($company);
        if (! $url) {
            return ['sent' => false, 'reason' => 'no_group', 'text' => ''];
        }

        return $this->send($customer, $this->inviteText($customer, $url));
    }

    public function inviteText(Customer $customer, string $url): string
    {
        return "Oba, {$this->firstName($customer)}! Este é o link do grupo de ofertas da {$customer->company->name}: {$url}\n\n"
            .'É só tocar para entrar. Se um dia quiser sair, é só sair do grupo.';
    }

    /** @return array{sent: bool, reason: string|null, text: string} reason: no_phone | not_connected | not_on_whatsapp | failed */
    private function send(Customer $customer, string $text): array
    {
        $company = $customer->company;
        $digits = preg_replace('/\D/', '', (string) $customer->phone);
        $fail = fn (string $reason) => ['sent' => false, 'reason' => $reason, 'text' => $text];

        if ($digits === '') {
            return $fail('no_phone');
        }
        if (! $company->isPro() || ! $company->whatsapp_session_name || ! $this->waha->isConfigured()) {
            return $fail('not_connected');
        }

        try {
            if (($this->waha->getSession($company->whatsapp_session_name)['status'] ?? null) !== 'WORKING') {
                return $fail('not_connected');
            }
            $chatId = $this->waha->chatIdFor($company->whatsapp_session_name, $digits);
            if ($chatId === null) {
                return $fail('not_on_whatsapp');
            }
            $this->waha->sendText($company->whatsapp_session_name, $chatId, $text);

            return ['sent' => true, 'reason' => null, 'text' => $text];
        } catch (\Throwable $e) {
            Log::warning("Mensagem do grupo de ofertas não enviada (cliente {$customer->id}): ".$e->getMessage());

            return $fail('failed');
        }
    }

    private function firstName(Customer $customer): string
    {
        return explode(' ', trim($customer->name))[0] ?: 'tudo bem';
    }
}
