<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\CatalogCart;
use App\Services\AbandonedCarts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Vendas → Carrinhos abandonados (Pro; dono e vendas — o lembrete automático, só o dono configura). */
class AbandonedCartController extends Controller
{
    use EnforcesPlanLimits;

    private const FEATURE = 'Carrinho abandonado';

    public function __construct(private AbandonedCarts $carts) {}

    /** GET /abandoned-carts?status=abandoned|recovered|sent|all&days=30 */
    public function index(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['abandoned', 'recovered', 'sent', 'all'])],
            'days' => ['nullable', 'integer', Rule::in([7, 30, 90])],
        ]);
        $company = $request->user()->company;
        $since = now()->subDays((int) ($data['days'] ?? 30));
        $status = $data['status'] ?? 'abandoned';

        $base = fn () => CatalogCart::where('company_id', $company->id)->where('last_activity_at', '>=', $since);

        $abandoned = $base()->abandoned()->get(['id', 'items', 'total', 'customer_id', 'phone']);
        $sent = $base()->where('status', CatalogCart::STATUS_SENT)->get(['id', 'total', 'sent_at', 'reminded_at', 'reminded_by', 'status']);
        $recovered = $sent->filter(fn (CatalogCart $c) => $c->isRecovered());
        $finished = $abandoned->count() + $sent->count();

        // Produtos que mais ficam nos carrinhos largados (unidades)
        $topProducts = $abandoned->flatMap(fn (CatalogCart $c) => $c->items ?? [])
            ->groupBy('product_id')
            ->map(fn ($rows) => [
                'product_id' => (int) $rows->first()['product_id'],
                'name' => $rows->first()['name'],
                'quantity' => (int) $rows->sum('quantity'),
                'carts' => $rows->count(),
            ])
            ->sortByDesc('quantity')->take(5)->values();

        $query = $base()->with('customer:id,name,phone')->orderByDesc('last_activity_at');
        match ($status) {
            'abandoned' => $query->abandoned(),
            'recovered' => $query->where('status', CatalogCart::STATUS_SENT)->whereNotNull('reminded_at')->whereIn('reminded_by', CatalogCart::REMINDED_BY)->whereColumn('sent_at', '>=', 'reminded_at'),
            'sent' => $query->where('status', CatalogCart::STATUS_SENT),
            default => $query->where(fn ($q) => $q->where('status', CatalogCart::STATUS_SENT)
                ->orWhere(fn ($q) => $q->where('status', CatalogCart::STATUS_ACTIVE)->where('item_count', '>', 0))),
        };
        $items = $query->limit(200)->get()->each->setRelation('company', $company);

        return response()->json([
            'summary' => [
                'abandoned_count' => $abandoned->count(),
                'abandoned_total' => round((float) $abandoned->sum('total'), 2),
                'contactable_count' => $abandoned->filter(fn (CatalogCart $c) => $c->customer_id || $c->phone)->count(),
                'sent_count' => $sent->count(),
                'sent_total' => round((float) $sent->sum('total'), 2),
                'recovered_count' => $recovered->count(),
                'recovered_total' => round((float) $recovered->sum('total'), 2),
                // Dos carrinhos com itens, quantos viraram pedido
                'conversion_percent' => $finished > 0 ? round($sent->count() / $finished * 100, 1) : null,
                'active_now' => CatalogCart::where('company_id', $company->id)->where('status', CatalogCart::STATUS_ACTIVE)
                    ->where('item_count', '>', 0)->where('last_activity_at', '>', now()->subMinutes(CatalogCart::ABANDON_MINUTES))->count(),
            ],
            'top_products' => $topProducts,
            'items' => $items->map(fn (CatalogCart $c) => $this->carts->payload($c))->values(),
            'settings' => array_merge(AbandonedCarts::settingsFor($company), [
                'whatsapp_connected' => (bool) $company->whatsapp_session_name,
                'catalog_active' => $company->hasCatalogActive(),
            ]),
        ]);
    }

    /** POST /abandoned-carts/{cart}/remind — manda o lembrete agora pelo WhatsApp conectado da loja. */
    public function remind(Request $request, CatalogCart $cart)
    {
        $this->requirePro($request, self::FEATURE);
        $cart = $this->owned($request, $cart);
        abort_unless($cart->status === CatalogCart::STATUS_ACTIVE, 422, 'Esse carrinho já virou pedido.');
        abort_unless($cart->contactPhone(), 422, 'Esse cliente não deixou o WhatsApp.');

        $result = $this->carts->remind($cart, 'manual');
        if (! $result['sent']) {
            return response()->json([
                'message' => match ($result['reason']) {
                    'not_connected' => 'O WhatsApp da loja não está conectado. Envie pelo seu celular.',
                    'not_on_whatsapp' => 'Esse número não tem WhatsApp.',
                    default => 'Não foi possível enviar agora. Tente pelo seu celular.',
                },
                'reason' => $result['reason'],
                'whatsapp_url' => $this->carts->whatsappUrl($cart),
            ], 422);
        }

        return response()->json(['cart' => $this->carts->payload($cart->refresh()->setRelation('company', $request->user()->company))]);
    }

    /** POST /abandoned-carts/{cart}/reminded — a loja mandou pelo próprio celular (wa.me): marca como lembrado. */
    public function markReminded(Request $request, CatalogCart $cart)
    {
        $this->requirePro($request, self::FEATURE);
        $cart = $this->owned($request, $cart);
        if ($cart->status === CatalogCart::STATUS_ACTIVE && ! $cart->wasReminded()) {
            $cart->forceFill(['reminded_at' => now(), 'reminded_by' => 'manual'])->save();
        }

        return response()->json(['cart' => $this->carts->payload($cart->setRelation('company', $request->user()->company))]);
    }

    /** DELETE /abandoned-carts/{cart} — tira da lista. */
    public function destroy(Request $request, CatalogCart $cart)
    {
        $this->requirePro($request, self::FEATURE);
        $this->owned($request, $cart)->delete();

        return response()->noContent();
    }

    /** PUT /abandoned-carts/settings — lembrete automático (só o dono). */
    public function settings(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'hours' => ['required', 'integer', 'min:1', 'max:48'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);
        $company = $request->user()->company;
        $message = trim((string) ($data['message'] ?? ''));
        if ($message !== '' && ! str_contains($message, '{link}')) {
            return response()->json(['message' => 'Deixe o {link} na mensagem: é ele que abre o carrinho do cliente.', 'errors' => ['message' => ['Falta o {link}.']]], 422);
        }

        $company->setting()->updateOrCreate(['company_id' => $company->id], [
            'abandoned_cart_reminder' => $data['enabled'],
            'abandoned_cart_hours' => $data['hours'],
            'abandoned_cart_message' => $message === '' || $message === AbandonedCarts::DEFAULT_MESSAGE ? null : $message,
        ]);
        $company->unsetRelation('setting');

        return response()->json(array_merge(AbandonedCarts::settingsFor($company), [
            'whatsapp_connected' => (bool) $company->whatsapp_session_name,
            'catalog_active' => $company->hasCatalogActive(),
        ]));
    }

    private function owned(Request $request, CatalogCart $cart): CatalogCart
    {
        abort_unless($cart->company_id === $request->user()->company_id, 404);

        return $cart->setRelation('company', $request->user()->company);
    }
}
