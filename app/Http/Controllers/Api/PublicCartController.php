<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\AbandonedCarts;
use App\Services\CustomerPortal;
use App\Services\QrCodes;
use Illuminate\Http\Request;

/**
 * Carrinho do catálogo público guardado no servidor (carrinho abandonado). Sem login: o carrinho é achado pela chave
 * aleatória do navegador; o cliente só é identificado pela sessão de "Meus pedidos" ou pelo WhatsApp que digitou.
 */
class PublicCartController extends Controller
{
    private const KEY_RULE = ['required', 'string', 'min:16', 'max:40', 'regex:/^[A-Za-z0-9-]+$/'];

    public function __construct(private AbandonedCarts $carts, private CustomerPortal $portal) {}

    /** PUT /public/catalog/{token}/cart — o carrinho como está agora (vazio apaga). */
    public function sync(Request $request, string $token)
    {
        $data = $request->validate([
            'key' => self::KEY_RULE,
            'items' => ['present', 'array', 'max:'.AbandonedCarts::MAX_LINES],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variation_id' => ['nullable', 'integer'],
            'items.*.option_ids' => ['nullable', 'array', 'max:20'],
            'items.*.option_ids.*' => ['integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:9999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'phone' => ['nullable', 'string', 'max:30'],
            'name' => ['nullable', 'string', 'max:60'],
        ]);

        $company = $this->company($token);
        if (QrCodes::isBot($request->userAgent())) {
            return response()->noContent();
        }

        $customerId = null;
        $phoneKey = $this->portal->phoneKeyForToken($company, $request->header('X-Customer-Token'));
        if ($phoneKey) {
            $customerId = $this->portal->customerIds($company, $phoneKey)->sort()->first();
        }

        $this->carts->sync(
            $company,
            $data['key'],
            $data['items'],
            $customerId,
            $request->has('phone') ? (string) ($data['phone'] ?? '') : null,
            $request->has('name') ? (string) ($data['name'] ?? '') : null,
        );

        return response()->noContent();
    }

    /** POST /public/catalog/{token}/cart/sent — o cliente enviou o pedido pelo WhatsApp. */
    public function sent(Request $request, string $token)
    {
        $data = $request->validate(['key' => self::KEY_RULE]);
        $this->carts->markSent($this->company($token), $data['key']);

        return response()->noContent();
    }

    /** GET /public/catalog/{token}/cart/{key} — linhas pra abrir o mesmo carrinho (link do lembrete). */
    public function show(string $token, string $key)
    {
        abort_unless(preg_match('/^[A-Za-z0-9-]{16,40}$/', $key), 404);
        $lines = $this->carts->restoreLines($this->company($token), $key);
        abort_if($lines === null, 404, 'Carrinho não encontrado.');

        return response()->json(['items' => $lines]);
    }

    private function company(string $token): Company
    {
        $company = Company::active()->where(fn ($q) => $q->where('slug', $token)->orWhere('catalog_token', $token))->first();
        abort_unless($company && $company->hasCatalogActive(), 404, 'Catálogo não encontrado.');

        return $company;
    }
}
