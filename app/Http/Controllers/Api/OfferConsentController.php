<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\FindsCustomerByPhone;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RestrictIntegrationTokens;
use App\Models\Customer;
use App\Services\AiUsage;
use App\Services\OfferConsent;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Aceite dos grupos de ofertas: telas do sistema (Clientes, Caixa) e o bot do WhatsApp. Ver App\Services\OfferConsent. */
class OfferConsentController extends Controller
{
    use FindsCustomerByPhone;

    public function __construct(private OfferConsent $consent) {}

    /** GET /offer-consent — a loja tem grupo de ofertas? (sem grupo, as telas não perguntam nada) */
    public function info(Request $request)
    {
        $company = $request->user()->company;

        return response()->json([
            'available' => $this->consent->series($company) !== null,
            'invite_url' => $this->consent->inviteUrl($company),
            'question' => $this->consent->questionText($company),
            'ask_again_after_days' => OfferConsent::ASK_AGAIN_AFTER_DAYS,
        ]);
    }

    /**
     * POST /customers/{customer}/offer-consent {action}
     *  - request: marcado no cadastro → mensagem pedindo o SIM (só entra quem confirmar)
     *  - cashier: aceitou na hora, no Caixa (presencial) → manda o link
     *  - confirm: o lojista viu o SIM do cliente → manda o link
     *  - revoke: tira o aceite (o cliente pediu para sair, ou cancelar o pedido pendente)
     */
    public function update(Request $request, Customer $customer)
    {
        $this->authorizeCompany($request, $customer);
        $data = $request->validate(['action' => ['required', Rule::in(['request', 'cashier', 'confirm', 'revoke'])]]);
        $company = $request->user()->company;
        $user = $request->user();

        if ($data['action'] === 'revoke') {
            $this->consent->record($customer, OfferConsent::LEFT, 'manual', $user);

            return response()->json(['customer' => $customer->fresh(), 'invite' => null]);
        }

        abort_unless($this->consent->series($company), 422, 'A loja não tem um grupo de ofertas ativo.');
        abort_if(blank($customer->phone), 422, 'Cadastre o WhatsApp do cliente para convidar para o grupo.');

        if ($data['action'] === 'request') {
            abort_if($customer->offer_consent_status === OfferConsent::ACCEPTED, 422, 'Este cliente já aceitou o grupo de ofertas.');
            $result = $this->consent->requestConfirmation($customer, $user);

            return response()->json(['customer' => $customer->fresh(), 'request' => $result]);
        }

        $this->consent->record($customer, OfferConsent::ACCEPTED, $data['action'] === 'cashier' ? 'cashier' : 'manual', $user);

        return response()->json(['customer' => $customer->fresh(), 'invite' => $this->invitePayload($customer)]);
    }

    /** POST /customers/{customer}/offer-invite — manda o link de novo para quem já aceitou. */
    public function invite(Request $request, Customer $customer)
    {
        $this->authorizeCompany($request, $customer);
        abort_unless($customer->offer_consent_status === OfferConsent::ACCEPTED, 422, 'O cliente ainda não aceitou o grupo de ofertas.');

        return response()->json($this->invitePayload($customer));
    }

    /**
     * GET /whatsapp/offer-consent/{phone} — bot: situação de quem está conversando e se pode perguntar.
     * O n8n chama uma vez por resposta, logo antes da IA: também conta o uso do bot (ver App\Services\AiUsage).
     */
    public function botShow(Request $request, string $phone, AiUsage $usage)
    {
        $company = $request->user()->company;
        if (RestrictIntegrationTokens::isBot($request)) {
            $usage->botReply($company, $phone);
        }
        $customer = $this->customerByPhone($request, $phone);

        return response()->json([
            'available' => $this->consent->series($company) !== null,
            'status' => $customer?->offer_consent_status,
            'should_ask' => $this->consent->shouldAsk($company, $customer),
            'invite_url' => $customer?->offer_consent_status === OfferConsent::ACCEPTED ? $this->consent->inviteUrl($company) : null,
            'question' => $this->consent->questionText($company),
        ]);
    }

    /**
     * POST /whatsapp/offer-consent {phone, name?, answer, message} — bot: o cliente respondeu. `message` é a resposta
     * dele, guardada como prova. Aceitou: devolve o link para o bot mandar na conversa.
     */
    public function botStore(Request $request)
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:255'],
            'answer' => ['required', Rule::in(['accepted', 'refused', 'left'])],
            'message' => ['required', 'string', 'max:1000'],
        ]);
        $company = $request->user()->company;
        abort_if($data['answer'] === 'accepted' && ! $this->consent->series($company), 422, 'A loja não tem um grupo de ofertas ativo.');

        $customer = $this->findOrCreateCustomerByPhone($request, trim((string) ($data['name'] ?? '')) ?: 'Cliente do WhatsApp', $data['phone']);
        $source = $data['answer'] === 'accepted' && $customer->offer_consent_status === OfferConsent::PENDING ? 'whatsapp_reply' : 'bot';
        $status = ['accepted' => OfferConsent::ACCEPTED, 'refused' => OfferConsent::REFUSED, 'left' => OfferConsent::LEFT][$data['answer']];
        $this->consent->record($customer, $status, $source, null, $data['message']);

        return response()->json([
            'status' => $status,
            'invite_url' => $status === OfferConsent::ACCEPTED ? $this->consent->inviteUrl($company) : null,
        ]);
    }

    private function invitePayload(Customer $customer): array
    {
        $result = $this->consent->sendInvite($customer);
        $digits = preg_replace('/\D/', '', (string) $customer->phone);

        return $result + ['phone' => $digits === '' ? null : (strlen($digits) <= 11 ? '55'.$digits : $digits)];
    }

    private function authorizeCompany(Request $request, Customer $customer): void
    {
        abort_unless($customer->company_id === $request->user()->company_id, 403);
    }

    private function customerByPhone(Request $request, string $phone): ?Customer
    {
        $key = Customer::phoneKey($phone);

        return $key === null ? null : $request->user()->company->customers()->whereNotNull('phone')->orderBy('id')->get()
            ->first(fn (Customer $c) => Customer::phoneKey($c->phone) === $key);
    }
}
