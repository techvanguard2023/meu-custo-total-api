<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Customer;
use App\Services\CustomerPortal;
use App\Services\Telegram\TelegramAlerts;
use App\Services\Telegram\TelegramCustomers;
use App\Services\WhatsAppMessenger;
use Illuminate\Http\Request;

/**
 * Avisos ao cliente no Telegram (fase 3, ver TelegramCustomers):
 *  - "Meus pedidos" do catálogo: o cliente (já entrou com o código) liga e desliga o Telegram dele;
 *  - perfil do cliente no painel: a loja vê se ele ligou e manda o convite com o link.
 */
class TelegramCustomersController extends Controller
{
    public function __construct(private TelegramCustomers $customers, private TelegramAlerts $alerts) {}

    /* ---- "Meus pedidos" ---- */

    public function portalShow(Request $request, string $token, CustomerPortal $portal)
    {
        [$company, $phoneKey] = $this->portalSession($request, $token, $portal);

        // Sem webhook (ex.: local): lê agora quem acabou de apertar "Iniciar"
        if ($this->customers->availableFor($company)) {
            $this->alerts->poll();
        }

        return response()->json($this->status($company, $phoneKey));
    }

    public function portalLink(Request $request, string $token, CustomerPortal $portal)
    {
        [$company, $phoneKey] = $this->portalSession($request, $token, $portal);
        abort_unless($this->customers->availableFor($company), 422, 'Os avisos pelo Telegram não estão disponíveis nesta loja.');

        return response()->json(['url' => $this->customers->linkUrl($company, $phoneKey, now()->addMinutes(TelegramCustomers::PORTAL_TTL_MINUTES))]);
    }

    public function portalDestroy(Request $request, string $token, CustomerPortal $portal)
    {
        [$company, $phoneKey] = $this->portalSession($request, $token, $portal);
        $this->customers->unlink($company, $phoneKey);

        return response()->json($this->status($company, $phoneKey));
    }

    /* ---- Perfil do cliente (painel) ---- */

    public function customerShow(Request $request, Customer $customer)
    {
        $company = $this->authorizeCustomer($request, $customer);
        $key = Customer::phoneKey($customer->phone);

        return response()->json($key === null
            ? ['available' => $this->customers->availableFor($company), 'linked' => false, 'name' => null, 'linked_at' => null, 'bot_username' => $this->alerts->username() ?: null]
            : $this->status($company, $key));
    }

    /**
     * Convite para o cliente receber os avisos no Telegram (link vale 7 dias). Manda pelo WhatsApp conectado quando
     * `send` e tudo permite; senão devolve a mensagem pronta para a tela abrir o wa.me (ou copiar).
     */
    public function customerInvite(Request $request, Customer $customer, WhatsAppMessenger $messenger)
    {
        $company = $this->authorizeCustomer($request, $customer);
        abort_unless($this->customers->availableFor($company), 422, 'Os avisos pelo Telegram ainda não estão disponíveis.');
        $key = Customer::phoneKey($customer->phone);
        abort_if($key === null, 422, 'Cadastre o telefone do cliente antes de mandar o convite.');

        $url = $this->customers->linkUrl($company, $key, now()->addDays(TelegramCustomers::INVITE_TTL_DAYS));
        $first = explode(' ', trim((string) $customer->name))[0];
        $message = implode("\n", [
            'Olá'.($first !== '' ? ", {$first}" : '')."! Aqui é da {$company->name}.",
            '',
            'Se preferir, você pode receber os avisos dos seus pedidos (andamento, pagamento e entrega) também pelo Telegram. É só abrir o link e tocar em Iniciar:',
            $url,
        ]);

        // Só pelo WhatsApp: o convite não faz sentido ir para o Telegram de quem ainda não ligou
        $delivery = $request->boolean('send')
            ? $messenger->deliverWhatsAppOnly($company, $customer->phone, $message)
            : ['sent' => false, 'reason' => null];

        return response()->json([
            'url' => $url,
            'message' => $message,
            'sent' => $delivery['sent'],
            'reason' => $delivery['reason'],
        ]);
    }

    private function status(Company $company, string $phoneKey): array
    {
        $link = \App\Models\TelegramCustomerLink::where('company_id', $company->id)->where('phone_key', $phoneKey)->first();

        return [
            'available' => $this->customers->availableFor($company),
            'linked' => $link !== null,
            'name' => $link?->name,
            'linked_at' => $link?->updated_at?->toIso8601String(),
            'bot_username' => $this->alerts->username() ?: null,
        ];
    }

    private function authorizeCustomer(Request $request, Customer $customer): Company
    {
        abort_unless($customer->company_id === $request->user()->company_id, 404);

        return $request->user()->company;
    }

    /** Mesma regra do CustomerPortalController: catálogo ligado, área disponível e sessão válida. */
    private function portalSession(Request $request, string $token, CustomerPortal $portal): array
    {
        $company = Company::active()->where(fn ($q) => $q->where('slug', $token)->orWhere('catalog_token', $token))->first();
        abort_unless($company && $company->hasCatalogActive() && CustomerPortal::isAvailable($company), 404, 'Área do cliente indisponível.');

        $phoneKey = $portal->phoneKeyForToken($company, $request->header('X-Customer-Token'));
        abort_unless($phoneKey, 401, 'Sua sessão expirou. Entre de novo com o código do WhatsApp.');

        return [$company, $phoneKey];
    }
}
