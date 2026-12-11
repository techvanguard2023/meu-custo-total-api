<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Concerns\FindsCustomerByPhone;
use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Material;
use App\Models\MaterialMovement;
use App\Models\Printer;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\QuotePayment;
use App\Models\SalesChannel;
use App\Services\AdminAudit;
use App\Services\Cashback;
use App\Services\Coupons;
use App\Services\OptionPicker;
use App\Services\PaymentReceipts;
use App\Services\DeliveryCalendar;
use App\Services\DisplayQr;
use App\Services\DisplaySales;
use App\Services\MaterialStock;
use App\Services\PixCharges;
use App\Services\ProductionStageNotifier;
use App\Services\ProductRecipe;
use App\Services\QuoteCalculatorService;
use App\Services\QuoteListing;
use App\Services\QuotePdfNotifier;
use App\Services\StoreActivity;
use App\Support\Delivery;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class QuoteController extends Controller
{
    use EnforcesPlanLimits;
    use FindsCustomerByPhone;

    /** Motivo do cupom não ter dado desconto, por pedido criado nesta requisição (pra mensagem de erro/aviso). */
    private array $couponNotes = [];

    public function __construct(private QuoteCalculatorService $calculator) {}

    /** O que acompanha a venda nas respostas da tela de Vendas (o produto de cada item com fotos, categoria e variações). */
    private static function detailRelations(): array
    {
        return ['customer', 'printer', 'material.category', ...Product::displayRelations('items.product'), 'salesChannel:id,name'];
    }

    /**
     * Listas com filtro e paginação no banco: ?scope=quotes (orçamentos), sales (vendas, com os totais) ou
     * production (quadro da Produção). Sem scope, a lista inteira de antes — só pra versão antiga do app que
     * ainda estiver aberta em algum celular; as telas atuais não usam mais.
     */
    public function index(Request $request, QuoteListing $listing)
    {
        $company = $request->user()->company;
        $scope = $request->query('scope');

        if ($scope === null) {
            return $company->quotes()
                ->with(self::detailRelations())
                // Só a contagem — pra tela saber se o cliente já respondeu à avaliação
                // sem precisar carregar o conteúdo de cada uma.
                ->withCount('reviews')
                ->latest()
                ->get();
        }

        $filters = $request->validate([
            'scope' => ['required', Rule::in(['quotes', 'sales', 'production'])],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', Quote::STATUS_DRAFT, Quote::STATUS_SENT, Quote::STATUS_REJECTED, Quote::STATUS_CANCELLED])],
            'stage' => ['nullable', Rule::in(['all', ...Quote::PRODUCTION_STATUSES])],
            'payment' => ['nullable', Rule::in(['all', 'paid', 'partial', 'unpaid', 'courtesy'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return match ($scope) {
            'quotes' => [
                ...$listing->quotes($company, self::detailRelations(), $filters)->toArray(),
                // Total sem filtro, pro "Mostrando X de Y"
                'scope_total' => $company->quotes()->where('status', '!=', Quote::STATUS_APPROVED)->count(),
            ],
            'sales' => [
                ...$listing->sales($company, self::detailRelations(), $filters)->toArray(),
                'summary' => $listing->salesSummary($company),
            ],
            'production' => $listing->production($company, self::detailRelations()),
        };
    }

    /** Dashboard do dono: totais somados no banco, o gráfico (8 mais recentes) e os 5 últimos orçamentos. */
    public function dashboard(Request $request, QuoteListing $listing)
    {
        return $listing->dashboard($request->user()->company, self::detailRelations());
    }

    /** Painel da equipe: só as contagens (em produção, orçamentos abertos). */
    public function teamSummary(Request $request, QuoteListing $listing)
    {
        return $listing->teamSummary($request->user()->company);
    }

    /** Contador do item "Produção" no menu: pedidos que chegaram sozinhos (bot do WhatsApp) e ainda não foram vistos. */
    public function newOrders(Request $request)
    {
        $company = $request->user()->company;
        // Briefings da arte respondidos que a loja ainda não abriu também acendem o aviso (até abrir o pedido)
        $briefs = \App\Models\ArtBrief::where('company_id', $company->id)->where('status', \App\Models\ArtBrief::SUBMITTED)->whereNull('seen_at')->count();

        return ['count' => $company->quotes()->where('is_new_order', true)->whereNull('cancelled_at')->count() + $briefs, 'briefs' => $briefs];
    }

    /**
     * Abriu a tela de Produção: os pedidos novos passam a vistos (a tela guarda o selo "Novo" até sair dela).
     * No "Entrar como" o admin só olha — o aviso continua para a loja.
     */
    public function markNewOrdersSeen(Request $request)
    {
        if (AdminAudit::impersonatorId($request->user()->currentAccessToken()) === null) {
            $request->user()->company->quotes()->where('is_new_order', true)->update(['is_new_order' => false]);
        }

        return $this->newOrders($request);
    }

    public function show(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);

        return $quote->loadCount('reviews')->load(self::detailRelations());
    }

    public function preview(Request $request)
    {
        // Editando um orçamento: a prévia da equipe usa a margem/falha/custo extra dele, como o salvamento
        $editing = $request->filled('quote_id')
            ? Quote::where('company_id', $request->user()->company_id)->find($request->integer('quote_id'))
            : null;
        $data = $this->withCoupon($request, $this->withCashback($request, $this->validated($request, $editing)), $editing, strict: false);
        $materialLines = $this->resolveMaterials($request, $data);
        $printer = $this->resolvePrinter($request, $data);
        $productLines = $this->resolveProducts($request, $data);
        $channel = $this->resolveSalesChannel($request, $data);
        $setting = $request->user()->company->setting;

        $breakdown = $this->calculator->calculate($data, $materialLines, $printer, $setting, $productLines, $channel);
        // Na prévia, cupom recusado (vencido, limite...) vira aviso na tela em vez de erro
        if (isset($data['coupon_rejected'])) {
            $breakdown['coupon_note'] = $data['coupon_rejected'];
        }

        return response()->json($breakdown);
    }

    public function store(Request $request)
    {
        $this->enforceFreeLimit(
            $request,
            'quotes_per_month',
            $request->user()->company->quotes()
                ->where('created_at', '>=', now()->startOfMonth())
                ->count(),
            'orçamentos por mês'
        );

        $data = $this->withCoupon($request, $this->withCashback($request, $this->validated($request)));
        $materialLines = $this->resolveMaterials($request, $data);
        $printer = $this->resolvePrinter($request, $data);
        $productLines = $this->resolveProducts($request, $data);
        $channel = $this->resolveSalesChannel($request, $data);
        $setting = $request->user()->company->setting;

        $breakdown = $this->calculator->calculate($data, $materialLines, $printer, $setting, $productLines, $channel);
        $this->ensureCouponApplied($data, [$breakdown]);

        $quote = DB::transaction(function () use ($request, $data, $breakdown) {
            $this->lockCoupon($data['coupon']);
            $quote = $request->user()->company->quotes()->create(
                $this->quoteAttributes($data, $breakdown, Quote::STATUS_SENT)
            );
            $this->syncProductItems($quote, $breakdown);
            $this->syncMaterialItems($quote, $breakdown);
            $this->syncPackagingItems($quote, $breakdown);

            return $quote;
        });

        return response()->json($quote->load(self::detailRelations()), 201);
    }

    public function update(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);

        abort_if(
            in_array($quote->status, [Quote::STATUS_APPROVED, Quote::STATUS_REJECTED], true),
            422,
            'Orçamentos aprovados ou rejeitados não podem ser editados.'
        );

        $data = $this->withCoupon($request, $this->withCashback($request, $this->validated($request, $quote)), $quote);
        $materialLines = $this->resolveMaterials($request, $data);
        $printer = $this->resolvePrinter($request, $data);
        $productLines = $this->resolveProducts($request, $data);
        $channel = $this->resolveSalesChannel($request, $data);
        $setting = $request->user()->company->setting;

        $breakdown = $this->calculator->calculate($data, $materialLines, $printer, $setting, $productLines, $channel);
        $this->ensureCouponApplied($data, [$breakdown]);
        $before = $quote->only(['name', 'final_price', 'discount_amount']);

        DB::transaction(function () use ($quote, $data, $breakdown) {
            if ($data['coupon'] && $data['coupon']->id !== $quote->coupon_id) {
                $this->lockCoupon($data['coupon'], $quote->id);
            }
            $quote->update($this->quoteAttributes($data, $breakdown, $quote->status));
            $this->syncProductItems($quote, $breakdown);
            $this->syncMaterialItems($quote, $breakdown);
            $this->syncPackagingItems($quote, $breakdown);
        });

        $fresh = $quote->fresh();
        StoreActivity::record($request, 'quote.updated', $fresh, StoreActivity::diff($before, $fresh->only(['name', 'final_price', 'discount_amount']), ['name', 'final_price', 'discount_amount']));

        return response()->json($fresh->load(self::detailRelations()));
    }

    public function destroy(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);

        abort_if($quote->status === Quote::STATUS_APPROVED, 422, 'Orçamentos aprovados (vendas) não podem ser excluídos.');

        // Um a um, pra os arquivos das provas de arte saírem do disco (a exclusão em cascata do banco não dispara isso)
        $quote->artProofs->each->delete();
        $quote->artBriefs->each->delete();
        StoreActivity::record($request, 'quote.deleted', $quote, meta: ['total' => (float) $quote->final_price]);
        $quote->delete();

        return response()->json(null, 204);
    }

    /** PDF do orçamento — botão "Baixar PDF" na tela do orçamento. */
    public function pdf(Request $request, Quote $quote, QuotePdfNotifier $notifier)
    {
        $this->authorizeCompany($request, $quote);

        $quote->load(['customer', 'company', 'items']);

        return $notifier->render($quote)->stream("orcamento-{$quote->id}.pdf");
    }

    /**
     * GET /quotes/{quote}/receipt[?payment=ID] — recibo de pagamento em PDF: do total já recebido da venda ou,
     * com `payment`, de um pagamento só (uma linha do registro de pagamentos).
     */
    public function receipt(Request $request, Quote $quote, PaymentReceipts $receipts)
    {
        $this->authorizeCompany($request, $quote);

        $payment = null;
        if ($request->filled('payment')) {
            $payment = QuotePayment::where('quote_id', $quote->id)->find((int) $request->query('payment'));
            abort_unless($payment, 404, 'Pagamento não encontrado nesta venda.');
        }
        if ($reason = $receipts->refusal($quote, $payment)) {
            abort(422, $reason);
        }

        return $receipts->render($quote, $payment)->stream($receipts->filename($quote, $payment));
    }

    /**
     * POST /quotes/{quote}/receipt/whatsapp {payment?} — manda o recibo em PDF pelo WhatsApp da loja. Sem como
     * enviar, devolve o motivo, o telefone e um resumo para a tela abrir o WhatsApp do lojista (wa.me).
     */
    public function sendReceiptWhatsApp(Request $request, Quote $quote, PaymentReceipts $receipts)
    {
        $this->authorizeCompany($request, $quote);

        $payment = null;
        if ($request->filled('payment')) {
            $payment = QuotePayment::where('quote_id', $quote->id)->find((int) $request->input('payment'));
            abort_unless($payment, 404, 'Pagamento não encontrado nesta venda.');
        }
        if ($reason = $receipts->refusal($quote, $payment)) {
            abort(422, $reason);
        }

        $result = $receipts->sendWhatsApp($quote, $payment);
        $digits = preg_replace('/\D/', '', (string) $quote->customer?->phone);

        return response()->json($result + [
            'phone' => $digits === '' ? null : (strlen($digits) <= 11 ? '55'.$digits : $digits),
            'text' => $receipts->summaryText($quote, $payment),
        ]);
    }

    /**
     * POST /quotes/{quote}/whatsapp — botão "Enviar no WhatsApp": manda o PDF do orçamento (sem custos nem lucro)
     * pelo WhatsApp da loja. Sem como enviar, devolve o motivo, o telefone e um resumo para a tela abrir o WhatsApp
     * do lojista (wa.me) com a mensagem pronta.
     */
    public function sendWhatsApp(Request $request, Quote $quote, QuotePdfNotifier $notifier)
    {
        $this->authorizeCompany($request, $quote);
        abort_if($quote->status === Quote::STATUS_CANCELLED || $quote->cancelled_at !== null, 422, 'Este orçamento foi cancelado.');

        $result = $notifier->sendNow($quote);
        $digits = preg_replace('/\D/', '', (string) $quote->customer?->phone);

        return response()->json($result + [
            // Telefone no formato do wa.me (com 55 quando veio sem o país)
            'phone' => $digits === '' ? null : (strlen($digits) <= 11 ? '55'.$digits : $digits),
            'text' => $notifier->summaryText($quote),
        ]);
    }

    public function approve(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);

        abort_unless($quote->status === Quote::STATUS_SENT, 422, 'Apenas orçamentos enviados podem ser aprovados ou rejeitados.');
        abort_if($quote->is_incomplete, 422, 'Orçamento incompleto: adicione um produto ou um item com tempo de produção antes de aprovar.');

        $data = $request->validate([
            'payment_method' => ['sometimes', 'nullable', Rule::in(Quote::PAYMENT_METHODS)],
            // Aprovar não significa ter recebido: pode entrar tudo, parte ou nada.
            'amount_paid' => ['sometimes', 'numeric', 'min:0', 'max:'.(float) $quote->final_price],
            'is_courtesy' => ['sometimes', 'boolean'],
        ]);

        $previousPaid = (float) $quote->amount_paid;

        DB::transaction(function () use ($quote, $data) {
            $this->applyApproval($quote, $data['payment_method'] ?? null);
            $this->applyPayment($quote, (float) ($data['amount_paid'] ?? 0), (bool) ($data['is_courtesy'] ?? false));
        });
        $approved = $quote->fresh();
        StoreActivity::record($request, 'quote.approved', $approved, meta: array_filter([
            'total' => (float) $approved->final_price,
            'paid' => (float) $approved->amount_paid,
            'courtesy' => (bool) $approved->is_courtesy ?: null,
        ], fn ($v) => $v !== null));

        app(ProductionStageNotifier::class)->paymentChanged($quote, $previousPaid);

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    /**
     * Venda balcão: cria e já aprova num só passo, só com produtos prontos
     * (sem impressora/material/tempo de impressão). Tudo numa única
     * transação — se o estoque não bater (e não for sob encomenda), nada fica
     * registrado.
     *
     * Itens sob encomenda sem estoque viram uma venda separada, em Aguardando
     * Produção — o cliente não leva pra casa na hora, então não faz sentido
     * misturar com o que já sai na hora (Entregue ao Cliente). Só a venda
     * entregue na hora é marcada como paga automaticamente; a de encomenda
     * fica em aberto, pra ser recebida depois do jeito que já existe hoje.
     * Com `pay_later`, nada é marcado como pago: tudo fica a receber na conta
     * do cliente (obrigatório nesse caso).
     */
    public function quickSale(Request $request)
    {
        $this->requireEssential($request, 'Caixa (venda rápida)');

        $this->enforceFreeLimit(
            $request,
            'quotes_per_month',
            $request->user()->company->quotes()
                ->where('created_at', '>=', now()->startOfMonth())
                ->count(),
            'orçamentos por mês'
        );

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'payment_method' => ['nullable', Rule::in(Quote::PAYMENT_METHODS)],
            // "Vai pagar depois": a venda sai agora e fica a receber na conta do cliente
            'pay_later' => ['sometimes', 'boolean'],
            'is_courtesy' => ['sometimes', 'boolean'],
            'discount_amount' => ['sometimes', 'numeric', 'min:0'],
            'use_cashback' => ['sometimes', 'boolean'],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'products' => ['required', 'array', 'min:1'],
            'products.*.product_id' => ['required', 'integer'],
            'products.*.product_variation_id' => ['sometimes', 'nullable', 'integer'],
            'products.*.option_ids' => ['sometimes', 'nullable', 'array', 'max:30'],
            'products.*.option_ids.*' => ['integer'],
            // Nome das opções (o bot escreve o que o cliente disse: "Fosco" ou "Acabamento: Fosco")
            'products.*.option_labels' => ['sometimes', 'nullable', 'array', 'max:30'],
            'products.*.option_labels.*' => ['string', 'max:120'],
            'products.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $isCourtesy = (bool) ($data['is_courtesy'] ?? false);
        $payLater = (bool) ($data['pay_later'] ?? false);
        unset($data['pay_later']);
        abort_if($payLater && ($isCourtesy || ! empty($data['payment_method'])), 422, 'Venda a receber não leva forma de pagamento nem cortesia.');
        abort_if(! $isCourtesy && ! $payLater && empty($data['payment_method']), 422, 'Selecione a forma de pagamento.');
        // A receber precisa de dono: sem cliente, ninguém saberia de quem cobrar
        abort_if(
            $payLater && ! $request->user()->company->customers()->whereKey($data['customer_id'] ?? 0)->exists(),
            422,
            'Escolha o cliente para deixar a venda a receber na conta dele.'
        );
        abort_if($isCourtesy && ! empty($data['use_cashback']), 422, 'Cortesia não usa cashback.');
        abort_if($isCourtesy && ! empty($data['coupon_code']), 422, 'Cortesia não usa cupom.');
        $data = $this->withCoupon($request, $this->withCashback($request, $data));

        $productLines = $this->resolveProducts($request, $data);
        $setting = $request->user()->company->setting;

        [$readyLines, $backorderLines] = $this->splitByAvailability($productLines);

        $quotes = DB::transaction(function () use ($request, $data, $setting, $isCourtesy, $payLater, $readyLines, $backorderLines) {
            $this->lockCoupon($data['coupon']);
            $created = [];

            if ($readyLines) {
                // O desconto informado vale pro que está sendo pago agora — a parte
                // sob encomenda (se houver) sai pelo preço cheio.
                $created[] = $this->createQuickSaleQuote(
                    $request, $data, $readyLines, $setting, $isCourtesy,
                    Quote::PRODUCTION_DELIVERED, payFull: ! $payLater,
                );
            }

            if ($backorderLines) {
                // O desconto já foi aplicado na venda entregue na hora acima — aqui não desconta de novo.
                // O cashback que não coube nela (teto de X% de cada parte) passa para esta, como a tela
                // do Caixa mostra. Sem parte entregue na hora (tudo sob encomenda), os dois valem aqui.
                $backorderData = $data;
                if ($readyLines) {
                    unset($backorderData['discount_amount']);
                    $backorderData['cashback_amount'] = $this->cashbackLeft($data['cashback_amount'] ?? 0, $created[0]);
                }
                // O cupom vai na primeira parte (a entregue na hora, quando houver)
                $backorderData['coupon'] = $readyLines ? null : $data['coupon'];
                $created[] = $this->createQuickSaleQuote(
                    $request, $backorderData, $backorderLines, $setting, $isCourtesy,
                    Quote::PRODUCTION_PENDING, payFull: false,
                );
            }

            $this->ensureCouponApplied($data, $created);

            return $created;
        });
        foreach ($quotes as $sold) {
            StoreActivity::record($request, 'quote.quick_sale', $sold, meta: array_filter([
                'total' => (float) $sold->final_price,
                'courtesy' => (bool) $sold->is_courtesy ?: null,
            ], fn ($v) => $v !== null));
        }

        return response()->json(
            collect($quotes)->map(fn (Quote $q) => $q->fresh()->load(['customer', ...Product::displayRelations('items.product')]))->values(),
            201
        );
    }

    /**
     * Pedido vindo de um canal remoto (ex: chatbot de WhatsApp via n8n, autenticado
     * com um token de integração da empresa) — o cliente ainda não recebeu nada na
     * mão, então mesmo o que tem estoque só fica "Finalizado" (pronto, aguardando
     * envio), nunca "Entregue ao Cliente" (isso é exclusivo da venda de balcão).
     * Nunca marca como pago automaticamente — ninguém confirmou o pagamento ainda.
     */
    public function externalOrder(Request $request)
    {
        $this->requirePro($request, 'Pedidos externos (WhatsApp)');

        $this->enforceFreeLimit(
            $request,
            'quotes_per_month',
            $request->user()->company->quotes()
                ->where('created_at', '>=', now()->startOfMonth())
                ->count(),
            'orçamentos por mês'
        );

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_phone' => ['required', 'string', 'max:30'],
            'sales_channel_id' => [
                'nullable', 'integer',
                Rule::exists('sales_channels', 'id')->where('company_id', $request->user()->company_id),
            ],
            // Identifica o pedido do lado de quem chama (ex: ID da conversa no n8n)
            // — reenviar com a mesma referência devolve o que já foi criado, em vez
            // de duplicar a venda.
            'external_reference' => ['nullable', 'string', 'max:100'],
            'products' => ['required', 'array', 'min:1'],
            'products.*.product_id' => ['required', 'integer'],
            'products.*.product_variation_id' => ['sometimes', 'nullable', 'integer'],
            'products.*.option_ids' => ['sometimes', 'nullable', 'array', 'max:30'],
            'products.*.option_ids.*' => ['integer'],
            // Nome das opções (o bot escreve o que o cliente disse: "Fosco" ou "Acabamento: Fosco")
            'products.*.option_labels' => ['sometimes', 'nullable', 'array', 'max:30'],
            'products.*.option_labels.*' => ['string', 'max:120'],
            // Nome da variação que o cliente escolheu (ex: "Lilás"). O bot (um modelo de IA)
            // às vezes erra o NÚMERO da variação; o nome, que está na conversa, tem prioridade.
            'products.*.variation_label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'products.*.quantity' => ['required', 'integer', 'min:1'],
            // Cliente pediu pra usar o saldo de cashback (Pro) — sem saldo ou fora do programa, é ignorado
            'use_cashback' => ['sometimes', 'boolean'],
            // Código de indicação que veio do link do catálogo ("Indicação: CODIGO" na mensagem do carrinho)
            'referral_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            // Cupom de desconto ("Cupom: CODIGO" na mensagem do carrinho, ou digitado na conversa). Se não
            // valer, o pedido sai sem ele e a resposta traz o motivo em `coupon_rejected`.
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            // Observação do cliente: nomes pra personalizar, cor de embalagem, recado... (vai nas observações do pedido)
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            // Código do expositor de onde o cliente veio (QR da placa: "Expositor CODIGO" na mensagem)
            'origin_display_code' => ['sometimes', 'nullable', 'string', 'max:60'],
            // Código do QR Code de divulgação de onde o cliente veio ("QR: codigo" na mensagem do carrinho ou do WhatsApp)
            'origin_qr_code' => ['sometimes', 'nullable', 'string', 'max:60'],
            // Agenda: data desejada (AAAA-MM-DD ou DD/MM/AAAA), hora, forma (retirada/entrega/envio) e endereço
            'delivery_date' => ['sometimes', 'nullable', 'string', 'max:20'],
            'delivery_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'delivery_method' => ['sometimes', 'nullable', Rule::in(Delivery::METHODS)],
            'delivery_address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], [
            'delivery_time.date_format' => 'Hora de entrega inválida (use HH:MM, ex: 15:00).',
            'delivery_method.in' => 'Forma de entrega inválida: use pickup (retirada), local (entrega) ou shipping (envio).',
        ]);
        $data['delivery_date'] = $this->parseBotDate($data['delivery_date'] ?? null);
        $data = self::normalizeDelivery($data);
        // Regras da agenda da loja (dias de trabalho, antecedência, limite por dia, datas bloqueadas): o bot recebe o
        // motivo e as próximas datas livres pra oferecer ao cliente
        if (! empty($data['delivery_date'])) {
            $refusal = app(DeliveryCalendar::class)->refusal($request->user()->company, $data['delivery_date'], collect($data['products'])->pluck('product_id')->all());
            abort_if($refusal !== null, 422, $refusal ?? '');
        }

        if (! empty($data['external_reference'])) {
            $existing = $request->user()->company->quotes()
                ->where('external_reference', $data['external_reference'])
                ->with(['customer', ...Product::displayRelations('items.product')])
                ->get();

            if ($existing->isNotEmpty()) {
                // Reenvio do mesmo pedido: devolve também o pagamento que já foi gerado (se ainda vale)
                $payload = $existing->values()->toArray();
                $pix = app(PixCharges::class);
                if ($payment = $pix->botSummary($pix->openBotCharges($existing->pluck('id')))) {
                    $payload[0]['payment'] = $payment;
                }
                // ...e o link do briefing que já foi aberto
                if ($brief = \App\Models\ArtBrief::whereIn('quote_id', $existing->pluck('id'))->with('company')->latest('id')->first()) {
                    $payload[0]['art_brief_url'] = $brief->publicUrl();
                }

                return response()->json($payload, 200);
            }
        }

        $customer = $this->findOrCreateCustomerByPhone($request, $data['customer_name'], $data['customer_phone']);

        // Indicação: liga o cliente novo a quem indicou (as regras recusam sozinhas: já cliente, mesmo telefone...)
        if (! empty($data['referral_code']) && empty($data['sales_channel_id'])) {
            $cashbackService = app(Cashback::class);
            $cashbackService->attachReferral($customer, $cashbackService->findReferrer($request->user()->company, $data['referral_code']));
        }

        $productLines = $this->resolveProducts($request, $data);
        $this->enforceMinimumQuantities($productLines);
        $setting = $request->user()->company->setting;

        [$readyLines, $backorderLines] = $this->splitByAvailability($productLines);

        // Pedido que veio do QR Code de um expositor: fica ligado a ele (métricas da placa)
        $originDisplay = ! empty($data['origin_display_code'])
            ? app(DisplayQr::class)->resolve($request->user()->company, $data['origin_display_code'])
            : null;

        // Pedido que veio de um QR Code de divulgação. Se o bot mandou o código no campo do expositor e não há
        // expositor com ele, vale como QR (a IA às vezes troca os campos).
        $qrCodes = app(\App\Services\QrCodes::class);
        $originQr = $qrCodes->find($request->user()->company, ltrim((string) ($data['origin_qr_code'] ?? ''), '#'))
            ?? (! $originDisplay && ! empty($data['origin_display_code']) ? $qrCodes->find($request->user()->company, preg_replace('/^QR[:\s-]*/i', '', $data['origin_display_code'])) : null);

        $orderData = [
            'name' => 'Pedido via WhatsApp',
            'customer_id' => $customer->id,
            'external_reference' => $data['external_reference'] ?? null,
            'sales_channel_id' => $data['sales_channel_id'] ?? null,
            'origin_display_id' => $originDisplay?->id,
            'origin_qr_code_id' => $originQr?->id,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'delivery_date' => $data['delivery_date'] ?? null,
            'delivery_time' => $data['delivery_time'] ?? null,
            'delivery_method' => $data['delivery_method'] ?? null,
            'delivery_address' => $data['delivery_address'] ?? null,
        ];

        // Cashback vai primeiro na parte pronta (quando houver); o que não couber no teto de X% dela vai na outra
        $cashback = ! empty($data['use_cashback']) && empty($data['sales_channel_id']) && Cashback::isActive($request->user()->company)
            ? app(Cashback::class)->balance($customer)
            : 0.0;

        // Cupom também vai na primeira parte; não valendo, o pedido segue sem ele (o bot explica o motivo)
        $couponRejected = null;
        $coupon = null;
        if (! empty($data['coupon_code'])) {
            $coupon = app(Coupons::class)->find($request->user()->company, $data['coupon_code']);
            $couponRejected = match (true) {
                ! $coupon => 'Cupom não encontrado.',
                ! empty($data['sales_channel_id']) => 'Cupom não vale para vendas em marketplace.',
                default => app(Coupons::class)->unavailableReason($coupon, $customer),
            };
            if ($couponRejected) {
                $coupon = null;
            }
        }

        $quotes = DB::transaction(function () use ($request, $orderData, $setting, $readyLines, $backorderLines, $cashback, &$coupon, &$couponRejected) {
            if ($coupon && $coupon->usage_limit !== null) {
                Coupon::whereKey($coupon->id)->lockForUpdate()->first();
                if (app(Coupons::class)->uses($coupon) >= $coupon->usage_limit) {
                    [$coupon, $couponRejected] = [null, 'Este cupom já atingiu o limite de usos.'];
                }
            }

            $created = [];

            if ($readyLines) {
                $created[] = $this->createQuickSaleQuote(
                    $request, $orderData + ['cashback_amount' => $cashback, 'coupon' => $coupon], $readyLines, $setting, isCourtesy: false,
                    productionStatus: Quote::PRODUCTION_FINISHED, payFull: false,
                );
            }

            if ($backorderLines) {
                $created[] = $this->createQuickSaleQuote(
                    $request, $orderData + ['cashback_amount' => $readyLines ? $this->cashbackLeft($cashback, $created[0]) : $cashback, 'coupon' => $readyLines ? null : $coupon], $backorderLines, $setting, isCourtesy: false,
                    productionStatus: Quote::PRODUCTION_PENDING, payFull: false,
                );
            }

            // Cupom válido que não deu desconto (pedido mínimo, só itens em promoção...)
            if ($coupon && (float) $created[0]->coupon_amount <= 0) {
                $couponRejected = $this->couponNotes[$created[0]->id] ?? 'O cupom não vale para os itens deste pedido.';
            }

            // Chegou sem o lojista lançar: aviso de pedido novo em "Produção" (o pronto de estoque também, que já
            // nasce Finalizado e passaria despercebido)
            Quote::whereKey(collect($created)->pluck('id'))->update(['is_new_order' => true]);

            return $created;
        });

        // Pedido novo no Telegram do dono (Integrações → Avisos no Telegram)
        try {
            app(\App\Services\Telegram\TelegramAlerts::class)->newOrder($request->user()->company, collect($quotes));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Aviso de pedido novo no Telegram não enviado: '.$e->getMessage());
        }

        $payload = collect($quotes)->map(fn (Quote $q) => $q->fresh()->load(['customer', ...Product::displayRelations('items.product')])->toArray())->values()->all();
        if ($couponRejected) {
            $payload[0]['coupon_rejected'] = $couponRejected;
        }
        // A loja escolheu cobrar em "Meus pedidos": o bot manda só o link de lá (nem Pix nem link na conversa)
        $company = $request->user()->company;
        if ($company->botPaysInPortal()) {
            $payload[0]['payment'] = [
                'mode' => 'portal',
                'url' => $company->ordersPortalUrl(),
                'message' => "Para ver o seu pedido e pagar, acesse \"Meus pedidos\": {$company->ordersPortalUrl()} — é só entrar com este número de WhatsApp.",
                'instructions_for_bot' => 'Envie ao cliente o texto de message com o link de "Meus pedidos": é lá que ele paga. NÃO mande chave Pix, código Pix, QR Code nem link de pagamento na conversa.',
            ];

            return response()->json($payload, 201);
        }

        // Pagamento online (Pro, Mercado Pago conectado): Pix e link do cartão pela regra da loja. O bot recebe só o
        // resumo; o QR, o código e o link vão em mensagens separadas (GET /whatsapp/order-payment, chamado pelo n8n)
        $pix = app(PixCharges::class);
        $pix->forBotOrder($request->user()->company, collect($quotes)->map->fresh());
        if ($payment = $pix->botSummary($pix->openBotCharges(collect($quotes)->pluck('id')))) {
            $payload[0]['payment'] = $payment;
        }
        // Produto que pede briefing da arte: o link vai junto pro bot mandar ao cliente (um briefing por pedido; no
        // pedido dividido, fica na parte que tem esses produtos)
        if ($request->user()->company->hasEssential()) {
            foreach ($quotes as $quote) {
                if (\App\Services\ArtBriefs::briefProducts($quote)->isNotEmpty()) {
                    $payload[0]['art_brief_url'] = \App\Services\ArtBriefs::openFor($quote->fresh())->publicUrl();
                    break;
                }
            }
        }

        return response()->json($payload, 201);
    }

    /**
     * GET /whatsapp/order-payment?reference=... (n8n, depois de mandar a resposta do bot): mensagens prontas do
     * pagamento do pedido criado com esse external_reference — QR Code (imagem), o código Pix sozinho e o link do
     * cartão. Lista vazia = nada a mandar.
     */
    public function botOrderPayment(Request $request)
    {
        $reference = (string) $request->query('reference', '');
        if ($reference === '') {
            return response()->json(['messages' => []]);
        }
        $quoteIds = $request->user()->company->quotes()->where('external_reference', $reference)->pluck('id');
        $pix = app(PixCharges::class);

        return response()->json(['messages' => $quoteIds->isEmpty() ? [] : $pix->botMessages($pix->openBotCharges($quoteIds))]);
    }

    /**
     * POST /whatsapp/order-notes (bot do n8n): o cliente lembrou de um detalhe depois de fechar o pedido (nome para
     * personalizar, cor da embalagem, recado...). Acrescenta nas observações do pedido mais recente dele feito pelo bot
     * nos últimos 7 dias, sem apagar o que já havia. Pedido dividido (pronto + sob encomenda) recebe nas duas partes.
     */
    public function botOrderNote(Request $request)
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'note' => ['required', 'string', 'max:500'],
        ]);
        $company = $request->user()->company;
        $key = Customer::phoneKey($data['phone']);
        $customer = $key === null ? null : $company->customers()->get(['id', 'phone'])
            ->first(fn ($c) => Customer::phoneKey($c->phone) === $key);

        $latest = $customer ? $company->quotes()
            ->where('customer_id', $customer->id)
            ->whereNotNull('external_reference')
            ->whereNull('cancelled_at')
            ->where('created_at', '>=', now()->subDays(7))
            ->latest('id')
            ->first() : null;
        abort_unless($latest, 404, 'Este cliente não tem pedido recente feito por aqui. Se ele ainda vai pedir, guarde o detalhe e envie em notes ao chamar criar_pedido.');

        $note = trim($data['note']);
        $parts = $company->quotes()->where('external_reference', $latest->external_reference)->get();
        foreach ($parts as $quote) {
            // Mesma observação mandada de novo (o bot repetiu a chamada): não duplica
            if (! str_contains((string) $quote->notes, $note)) {
                $quote->update(['notes' => trim(((string) $quote->notes)."\n".$note)]);
            }
        }

        return response()->json([
            'ok' => true,
            'orders' => $parts->map(fn (Quote $q) => ['id' => $q->id, 'notes' => $q->notes])->values(),
        ]);
    }

    /** Saldo de cashback que sobrou depois da primeira parte de um pedido dividido (pronto + sob encomenda). */
    private function cashbackLeft(float|int|string $requested, Quote $firstPart): float
    {
        return max(0, round((float) $requested - (float) $firstPart->cashback_amount, 2));
    }

    /** Separa as linhas com estoque suficiente das que dependem de produção sob encomenda. */
    private function splitByAvailability(array $productLines): array
    {
        $ready = [];
        $backorder = [];

        foreach ($productLines as $line) {
            $target = $line['variation'] ?? $line['product'];
            if ((int) $target->stock_quantity >= $line['quantity']) {
                $ready[] = $line;
            } else {
                // Sem estoque e sem ser sob encomenda: applyApproval() recusa mais
                // adiante, com a mensagem de estoque insuficiente de sempre.
                $backorder[] = $line;
            }
        }

        return [$ready, $backorder];
    }

    /** Data mandada pelo bot: AAAA-MM-DD ou DD/MM/AAAA; não pode ser no passado (mensagem clara pro agente). */
    /**
     * Pedido do cliente (bot do WhatsApp): quantidade abaixo do mínimo do produto é recusada com o motivo — o bot
     * conta isso ao cliente e pergunta quanto ele quer. As variações do mesmo produto somam. No app a loja decide
     * (a tela só avisa), por isso a regra não vale lá.
     *
     * @param  array<int, array{product: Product, quantity: int}>  $productLines
     */
    private function enforceMinimumQuantities(array $productLines): void
    {
        $totals = [];
        foreach ($productLines as $line) {
            $id = $line['product']->id;
            $totals[$id] = ['product' => $line['product'], 'quantity' => ($totals[$id]['quantity'] ?? 0) + (int) $line['quantity']];
        }

        $problems = collect($totals)
            ->filter(fn ($t) => $t['quantity'] < $t['product']->minimumQuantity())
            ->map(fn ($t) => "\"{$t['product']->name}\" tem pedido mínimo de {$t['product']->quantityText($t['product']->minimumQuantity())} (veio {$t['quantity']}).")
            ->values();

        abort_if($problems->isNotEmpty(), 422, 'Quantidade abaixo do mínimo: '.$problems->implode(' ').' Pergunte ao cliente se quer aumentar a quantidade.');
    }

    private function parseBotDate(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $parts = match (true) {
            (bool) preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $m) => [(int) $m[1], (int) $m[2], (int) $m[3]],
            (bool) preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $raw, $m) => [(int) $m[3], (int) $m[2], (int) $m[1]],
            default => null,
        };
        abort_unless($parts && checkdate($parts[1], $parts[2], $parts[0]), 422, 'Data de entrega inválida: use AAAA-MM-DD (ex: '.now(Delivery::TZ)->addDays(3)->format('Y-m-d').').');
        $date = \Illuminate\Support\Carbon::create($parts[0], $parts[1], $parts[2], 0, 0, 0, Delivery::TZ);
        abort_if($date->lt(now(Delivery::TZ)->startOfDay()), 422, 'A data de entrega já passou. Hoje é '.now(Delivery::TZ)->format('d/m/Y').'.');

        return $date->toDateString();
    }

    private function createQuickSaleQuote(
        Request $request,
        array $data,
        array $lines,
        $setting,
        bool $isCourtesy,
        string $productionStatus,
        bool $payFull,
    ): Quote {
        $breakdown = $this->calculator->calculate($data, [], null, $setting, $lines);

        $quote = $request->user()->company->quotes()->create(array_merge(
            $this->quoteAttributes($data, $breakdown, Quote::STATUS_SENT),
            ['name' => $data['name'] ?? 'Venda balcão']
        ));
        $this->couponNotes[$quote->id] = $breakdown['coupon_note'];
        $this->syncProductItems($quote, $breakdown);
        $this->syncPackagingItems($quote, $breakdown);

        $paymentMethod = ! $isCourtesy && $payFull ? $data['payment_method'] : null;
        $this->applyApproval($quote, $paymentMethod, $productionStatus);

        $amountPaid = $isCourtesy ? 0 : ($payFull ? (float) $quote->final_price : 0);
        $this->applyPayment($quote, $amountPaid, $isCourtesy);

        return $quote;
    }

    /** Baixa de estoque (produtos e materiais) + transição pra aprovado. Deve rodar dentro de uma transação. */
    private function applyApproval(Quote $quote, ?string $paymentMethod, string $productionStatus = Quote::PRODUCTION_PENDING): void
    {
        $productItems = $quote->items()
            ->where('type', 'product')
            ->whereNotNull('product_id')
            ->get();

        if ($productItems->isNotEmpty()) {
            $products = Product::whereIn('id', $productItems->pluck('product_id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Quando a venda é de uma variação, o estoque a debitar é o dela — o do
            // produto não é usado nesse caso.
            $variations = ProductVariation::whereIn('id', $productItems->pluck('product_variation_id')->filter())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Valida tudo antes de debitar qualquer coisa: se uma linha falhar, a venda
            // inteira é recusada sem ter mexido no estoque das outras.
            foreach ($productItems as $item) {
                $product = $products->get($item->product_id);
                abort_unless($product, 422, "O produto \"{$item->description}\" não está mais cadastrado.");

                $target = $item->product_variation_id ? $variations->get($item->product_variation_id) : $product;
                abort_unless($target, 422, "A variação de \"{$product->name}\" não está mais cadastrada.");

                $label = $item->product_variation_id ? "{$product->name} ({$target->display_name})" : $product->name;
                // Sob encomenda, estoque insuficiente não bloqueia — o item ainda vai
                // ser produzido, não vendido do que já está pronto.
                abort_unless(
                    $target->stock_quantity >= $item->quantity || $product->made_to_order,
                    422,
                    "Estoque insuficiente para \"{$label}\": disponível {$target->stock_quantity}, necessário {$item->quantity}."
                );
            }

            foreach ($productItems as $item) {
                $target = $item->product_variation_id
                    ? $variations->get($item->product_variation_id)
                    : $products->get($item->product_id);

                // Só debita o que de fato existe agora — sob encomenda sem estoque
                // suficiente não deixa o saldo negativo, o item ainda não foi produzido
                // (os insumos dele baixam quando o pedido entrar em produção).
                $fromStock = $target->stock_quantity >= $item->quantity;
                if ($fromStock) {
                    $target->decrement('stock_quantity', $item->quantity);
                }
                $item->update(['stock_deducted' => $fromStock]);
            }
        }

        $materialItems = $quote->items()
            ->where('type', 'material')
            ->whereNotNull('material_id')
            ->get();

        if ($materialItems->isNotEmpty()) {
            $materials = Material::whereIn('id', $materialItems->pluck('material_id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($materialItems as $item) {
                $material = $materials->get($item->material_id);
                abort_unless($material, 422, "O material \"{$item->description}\" não está mais cadastrado.");

                if ($material->stock_quantity === null) {
                    continue; // estoque não rastreado para este material
                }

                $consumed = (float) $item->unit_weight * (int) $item->quantity;
                abort_unless(
                    (float) $material->stock_quantity >= $consumed,
                    422,
                    "Estoque insuficiente para \"{$material->name}\": disponível {$material->stock_quantity}, necessário {$consumed}."
                );
            }

            foreach ($materialItems as $item) {
                $material = $materials->get($item->material_id);
                if ($material->stock_quantity === null) {
                    continue;
                }

                $consumed = (float) $item->unit_weight * (int) $item->quantity;
                MaterialStock::move($material, -$consumed, MaterialMovement::TYPE_QUOTE, [
                    'quote_id' => $quote->id,
                    'note' => "Orçamento #{$quote->id}",
                ]);
            }
        }

        $this->movePackaging($quote, -1, MaterialMovement::TYPE_QUOTE, "Embalagem do pedido #{$quote->id}");

        // Cashback usado no pedido sai do saldo do cliente agora, na aprovação (não na criação do orçamento)
        app(Cashback::class)->redeem($quote);

        $quote->update([
            'status' => Quote::STATUS_APPROVED,
            'production_status' => $productionStatus,
            'production_order' => $this->nextProductionOrder($quote, $productionStatus),
            'approved_at' => now(),
            'payment_method' => $paymentMethod,
        ]);

        $this->scheduleDelivery($quote, $productionStatus);
    }

    /**
     * Na aprovação, o pedido ganha a data de entrega: a marcada vale; senão, o prazo em dias vira data; senão, sob
     * encomenda usa o maior prazo de produção dos produtos (dias úteis ou corridos, como no catálogo).
     */
    private function scheduleDelivery(Quote $quote, string $productionStatus): void
    {
        if ($quote->delivery_date) {
            return;
        }
        if ($quote->delivery_days) {
            $quote->update(['delivery_date' => Delivery::fromDays((int) $quote->delivery_days)->toDateString()]);

            return;
        }
        if ($productionStatus !== Quote::PRODUCTION_PENDING) {
            return;
        }

        $latest = Product::whereIn('id', $quote->items()->where('type', 'product')->whereNotNull('product_id')->pluck('product_id'))
            ->where('made_to_order', true)->where('lead_time_days', '>', 0)
            ->get(['lead_time_days', 'lead_time_days_type'])
            ->map(fn (Product $p) => Delivery::fromDays((int) $p->lead_time_days, $p->lead_time_days_type === 'business'))
            ->max();
        if ($latest) {
            $quote->update(['delivery_date' => $latest->toDateString()]);
        }
    }

    /**
     * Remarcar a entrega de um pedido (data, hora, forma, endereço) — vale para vendas já aprovadas, inclusive
     * pela Linha de Produção. Data vazia tira o pedido da agenda.
     */
    public function updateDelivery(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);
        abort_if(in_array($quote->status, [Quote::STATUS_REJECTED, Quote::STATUS_CANCELLED], true), 422, 'Este pedido foi cancelado ou recusado.');

        $data = self::normalizeDelivery($request->validate(self::deliveryRules(), [
            'delivery_date.date_format' => 'Data inválida.',
            'delivery_time.date_format' => 'Hora inválida (use HH:MM).',
            'delivery_method.in' => 'Forma de entrega inválida.',
        ]));
        $quote->update($data);

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    /**
     * Anotação interna do pedido (a "Observação"): pode ser escrita e corrigida a qualquer momento, inclusive depois de
     * aprovado — só ela muda, nada do cálculo. Não aparece no PDF nem na visão do cliente.
     */
    /**
     * PATCH /quotes/{quote}/customer {customer_id} — põe o cliente numa venda feita sem cliente (Caixa: "cadastrar o
     * cliente" depois de finalizar, para mandar o recibo). Só em venda que ainda não tem cliente: trocar o cliente de
     * uma venda não é isto. O cashback da compra entra como se ele tivesse sido escolhido na hora.
     */
    public function assignCustomer(Request $request, Quote $quote, Cashback $cashback)
    {
        $this->authorizeCompany($request, $quote);

        $data = $request->validate(['customer_id' => ['required', 'integer']]);
        $customer = $request->user()->company->customers()->findOrFail($data['customer_id']);
        abort_if($quote->customer_id !== null, 422, 'Esta venda já tem cliente.');
        abort_if($quote->status === Quote::STATUS_CANCELLED || $quote->cancelled_at !== null, 422, 'Esta venda foi cancelada.');

        $quote->forceFill(['customer_id' => $customer->id])->save();
        $cashback->creditPurchase($quote->fresh());
        StoreActivity::record($request, 'quote.customer', $quote, meta: ['customer' => $customer->name]);

        return response()->json($quote->fresh()->load('customer'));
    }

    public function updateNotes(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);

        $data = $request->validate(['notes' => ['present', 'nullable', 'string', 'max:1000']]);
        $quote->update(['notes' => trim((string) ($data['notes'] ?? '')) ?: null]);

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    /**
     * Registra quanto já foi recebido desta venda. `paid_at` marca o momento em
     * que fechou o valor total — fica nulo enquanto ainda faltar receber, e é
     * limpo se o valor for corrigido pra menos.
     */
    private function applyPayment(Quote $quote, float $amountPaid, bool $isCourtesy = false): void
    {
        // Cortesia zera qualquer valor: não entrou dinheiro e não vai entrar.
        if ($isCourtesy) {
            $quote->update([
                'is_courtesy' => true,
                'amount_paid' => 0,
                'paid_at' => null,
                'payment_method' => null,
            ]);

            return;
        }

        $amountPaid = round(max(0, min($amountPaid, (float) $quote->final_price)), 2);
        $settled = $amountPaid >= (float) $quote->final_price && $amountPaid > 0;

        $quote->update([
            'is_courtesy' => false,
            'amount_paid' => $amountPaid,
            'paid_at' => $settled ? ($quote->paid_at ?? now()) : null,
        ]);
    }

    /** Atualiza o valor recebido de uma venda já aprovada (card do kanban / detalhe). */
    public function updatePayment(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);

        abort_unless($quote->status === Quote::STATUS_APPROVED, 422, 'Apenas vendas aprovadas têm recebimento.');

        $data = $request->validate([
            'amount_paid' => ['required', 'numeric', 'min:0', 'max:'.(float) $quote->final_price],
            'payment_method' => ['sometimes', 'nullable', Rule::in(Quote::PAYMENT_METHODS)],
            'is_courtesy' => ['sometimes', 'boolean'],
        ], [
            'amount_paid.max' => 'O valor recebido não pode ser maior que o total da venda.',
        ]);

        $isCourtesy = (bool) ($data['is_courtesy'] ?? false);
        // Como estava antes (pro histórico da loja)
        $beforePayment = ['amount_paid' => (float) $quote->amount_paid, 'is_courtesy' => (bool) $quote->is_courtesy, 'payment_method' => $quote->payment_method];

        if (! $isCourtesy && array_key_exists('payment_method', $data)) {
            $quote->update(['payment_method' => $data['payment_method']]);
        }

        $previousPaid = (float) $quote->amount_paid;

        $this->applyPayment($quote, (float) $data['amount_paid'], $isCourtesy);
        $paidNow = $quote->fresh();
        StoreActivity::record($request, 'quote.payment', $paidNow, StoreActivity::diff(
            $beforePayment,
            ['amount_paid' => (float) $paidNow->amount_paid, 'is_courtesy' => (bool) $paidNow->is_courtesy, 'payment_method' => $paidNow->payment_method],
            ['amount_paid', 'is_courtesy', 'payment_method']
        ), ['total' => (float) $paidNow->final_price]);

        app(ProductionStageNotifier::class)->paymentChanged($quote, $previousPaid);

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    public function reject(Request $request, Quote $quote)
    {
        return $this->transitionStatus($request, $quote, Quote::STATUS_REJECTED);
    }

    /** Pausa a contagem de prazo — imprevisto que impede seguir a produção agora. */
    public function pause(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);
        $this->requirePro($request, 'Linha de Produção');

        abort_unless($quote->status === Quote::STATUS_APPROVED, 422, 'Apenas vendas aprovadas têm prazo de produção.');
        abort_if($quote->paused_at, 422, 'Esta venda já está pausada.');

        $data = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $quote->update([
            'paused_at' => now(),
            'pause_reason' => $data['reason'] ?? null,
        ]);

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    /** Retoma a produção — estende o prazo automaticamente pelos dias que ficou pausada. */
    public function resume(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);
        $this->requirePro($request, 'Linha de Produção');

        abort_unless($quote->paused_at, 422, 'Esta venda não está pausada.');

        // diffInHours devolve fração exata (ex: 0.001h pra poucos segundos) — arredonda
        // pro dia mais próximo em vez de ceil(), pra não somar 1 dia inteiro por uma
        // pausa de alguns minutos.
        $pausedDays = (int) round($quote->paused_at->diffInHours(now()) / 24);

        $quote->update([
            'delivery_days' => (int) $quote->delivery_days + max(0, $pausedDays),
            // A data marcada anda junto com a pausa
            'delivery_date' => $quote->delivery_date && $pausedDays > 0 ? $quote->delivery_date->copy()->addDays($pausedDays)->toDateString() : $quote->delivery_date,
            'paused_at' => null,
            'pause_reason' => null,
        ]);

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    /**
     * Cancela uma venda já aprovada: devolve ao estoque tudo que foi debitado
     * na aprovação (produtos e materiais) e marca a venda como cancelada,
     * sem apagar o registro (fica fora dos relatórios, mas continua no histórico).
     */
    public function cancel(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);

        abort_unless($quote->status === Quote::STATUS_APPROVED, 422, 'Apenas vendas aprovadas podem ser canceladas.');

        $data = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($quote, $data) {
            // Venda de expositor: as unidades saíram do expositor, não do estoque principal — voltam pra lá
            if ($quote->display_id) {
                app(DisplaySales::class)->returnToDisplay($quote);
            }

            $productItems = $quote->display_id ? collect() : $quote->items()
                ->where('type', 'product')
                ->whereNotNull('product_id')
                ->get();

            if ($productItems->isNotEmpty()) {
                $products = Product::whereIn('id', $productItems->pluck('product_id'))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                // Devolve para a mesma origem de onde foi debitado na aprovação:
                // a variação, quando a venda foi de uma; senão o próprio produto.
                $variations = ProductVariation::whereIn('id', $productItems->pluck('product_variation_id')->filter())
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($productItems as $item) {
                    // Sob encomenda vendido sem estoque pronto não saiu do estoque — não há o que devolver.
                    // (Vendas anteriores a esse controle ficam com null e seguem devolvendo como antes.)
                    if ($item->stock_deducted === false) {
                        continue;
                    }

                    if ($item->product_variation_id) {
                        $variations->get($item->product_variation_id)?->increment('stock_quantity', $item->quantity);
                        continue;
                    }

                    $products->get($item->product_id)?->increment('stock_quantity', $item->quantity);
                }
            }

            $materialItems = $quote->items()
                ->where('type', 'material')
                ->whereNotNull('material_id')
                ->get();

            if ($materialItems->isNotEmpty()) {
                $materials = Material::whereIn('id', $materialItems->pluck('material_id'))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($materialItems as $item) {
                    $material = $materials->get($item->material_id);
                    if (! $material || $material->stock_quantity === null) {
                        continue; // material excluído ou estoque não rastreado — nada a devolver
                    }

                    $consumed = (float) $item->unit_weight * (int) $item->quantity;
                    MaterialStock::move($material, $consumed, MaterialMovement::TYPE_QUOTE_RETURN, [
                        'quote_id' => $quote->id,
                        'note' => "Venda #{$quote->id} cancelada",
                    ]);
                }
            }

            $this->movePackaging($quote, 1, MaterialMovement::TYPE_QUOTE_RETURN, "Embalagem da venda #{$quote->id} cancelada");

            // Insumos da ficha técnica baixados quando o pedido entrou em produção
            app(ProductRecipe::class)->restoreForQuote($quote);

            // Devolve o cashback usado e estorna o que a venda gerou
            app(Cashback::class)->reverseForCancelledQuote($quote);

            $quote->update([
                'status' => Quote::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $data['reason'] ?? null,
            ]);
        });
        StoreActivity::record($request, 'quote.cancelled', $quote, meta: array_filter([
            'total' => (float) $quote->final_price,
            'reason' => $data['reason'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    public function updateProductionStatus(Request $request, Quote $quote)
    {
        $this->authorizeCompany($request, $quote);
        $this->requirePro($request, 'Linha de Produção');

        abort_unless(
            $quote->status === Quote::STATUS_APPROVED,
            422,
            'Apenas vendas (orçamentos aprovados) possuem estágio de produção.'
        );

        $data = $request->validate([
            'production_status' => ['required', Rule::in(Quote::PRODUCTION_STATUSES)],
        ]);

        $attributes = ['production_status' => $data['production_status']];

        // Ao trocar de estágio, o pedido entra no fim da coluna de destino
        if ($quote->production_status !== $data['production_status']) {
            $attributes['production_order'] = $this->nextProductionOrder($quote, $data['production_status']);
        }

        $previousStatus = $quote->production_status;

        $quote->update($attributes);

        app(ProductionStageNotifier::class)->stageChanged($quote, $previousStatus);

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    /**
     * Reordena (e move de estágio, se preciso) as vendas de uma coluna do kanban.
     * Recebe a lista completa de IDs na nova ordem da coluna.
     */
    public function reorderProduction(Request $request)
    {
        $this->requirePro($request, 'Linha de Produção');

        $data = $request->validate([
            'production_status' => ['required', Rule::in(Quote::PRODUCTION_STATUSES)],
            'ordered_ids' => ['required', 'array'],
            'ordered_ids.*' => ['integer'],
        ]);

        $companyId = $request->user()->company_id;

        $quotes = Quote::where('company_id', $companyId)
            ->where('status', Quote::STATUS_APPROVED)
            ->whereIn('id', $data['ordered_ids'])
            ->get()
            ->keyBy('id');

        // Só quem de fato mudou de coluna avisa o cliente — reordenar dentro da coluna não.
        $moved = [];

        // "Entregue" mostra só as últimas entregas: a ordem recebida vai pro fim da coluna, depois das que não
        // aparecem na tela (senão elas, com posição maior, passariam a ser as "últimas")
        $base = $data['production_status'] === Quote::PRODUCTION_DELIVERED
            ? (int) Quote::where('company_id', $companyId)->where('status', Quote::STATUS_APPROVED)
                ->where('production_status', Quote::PRODUCTION_DELIVERED)
                ->whereNotIn('id', $data['ordered_ids'])->max('production_order') + 1
            : 0;

        DB::transaction(function () use ($data, $quotes, &$moved, $base) {
            foreach (array_values($data['ordered_ids']) as $index => $id) {
                $quote = $quotes->get($id);
                abort_unless($quote, 404, 'Venda não encontrada.');

                $previousStatus = $quote->production_status;

                $quote->update([
                    'production_status' => $data['production_status'],
                    'production_order' => $base + $index,
                ]);

                if ($previousStatus !== $data['production_status']) {
                    $moved[] = [$quote, $previousStatus];
                }
            }
        });

        foreach ($moved as [$quote, $previousStatus]) {
            app(ProductionStageNotifier::class)->stageChanged($quote, $previousStatus);
        }

        return response()->json(['message' => 'Ordem atualizada com sucesso.']);
    }

    private function nextProductionOrder(Quote $quote, string $stage): int
    {
        return (int) Quote::where('company_id', $quote->company_id)
            ->where('status', Quote::STATUS_APPROVED)
            ->where('production_status', $stage)
            ->where('id', '!=', $quote->id)
            ->max('production_order') + 1;
    }

    private function transitionStatus(Request $request, Quote $quote, string $status)
    {
        $this->authorizeCompany($request, $quote);

        abort_unless($quote->status === Quote::STATUS_SENT, 422, 'Apenas orçamentos enviados podem ser aprovados ou rejeitados.');

        $quote->update(['status' => $status]);
        if ($status === Quote::STATUS_REJECTED) {
            StoreActivity::record($request, 'quote.rejected', $quote);
        }

        return response()->json($quote->fresh()->load(self::detailRelations()));
    }

    private function quoteAttributes(array $data, array $breakdown, string $status): array
    {
        $primaryMaterial = $breakdown['materials'][0] ?? null;

        // Campos numéricos precisam ser sempre escritos, mesmo quando o cliente omite:
        // update() é substituição completa (name é required), então campo ausente = zerado.
        // Sem isso, zerar um valor no formulário mantinha o valor antigo na coluna, deixando
        // o orçamento inconsistente com o breakdown recalculado.
        return array_merge(Arr::except($data, ['coupon', 'coupon_rejected']), [
            // Sem nenhum item: salva, mas não aprova (approve() recusa)
            'is_incomplete' => empty($breakdown['products']) && empty($breakdown['materials']) && (int) ($data['print_time_minutes'] ?? 0) <= 0,
            'print_time_minutes' => (int) ($data['print_time_minutes'] ?? 0),
            'setup_minutes' => (int) ($data['setup_minutes'] ?? 0),
            'postprocess_minutes' => (int) ($data['postprocess_minutes'] ?? 0),
            'extra_costs' => $breakdown['extra_costs'],
            'discount_amount' => $breakdown['discount_amount'],
            'cashback_amount' => $breakdown['cashback_amount'] ?? 0,
            'coupon_id' => $breakdown['coupon_id'] ?? null,
            'coupon_code' => $breakdown['coupon_code'] ?? null,
            'coupon_amount' => $breakdown['coupon_amount'] ?? 0,
            'material_id' => $primaryMaterial['material_id'] ?? null,
            'material_weight_g' => (float) ($primaryMaterial['weight'] ?? 0),
            'material_cost' => $breakdown['material_cost'],
            'energy_cost' => $breakdown['energy_cost'],
            'depreciation_cost' => $breakdown['depreciation_cost'],
            'labor_cost' => $breakdown['labor_cost'],
            'failure_rate_percent' => $breakdown['failure_rate_percent'],
            'failure_cost' => $breakdown['failure_cost'],
            'subtotal_cost' => $breakdown['subtotal_cost'],
            'markup_percent' => $breakdown['markup_percent'],
            'final_price' => $breakdown['final_price'],
            'unit_price' => $breakdown['unit_price'],
            'profit_amount' => $breakdown['profit_amount'],
            'channel_fee_amount' => $breakdown['channel_fee_amount'],
            'tax_amount' => $breakdown['tax_amount'],
            'fixed_costs_amount' => $breakdown['fixed_costs_amount'],
            'order_packaging_cost' => $breakdown['order_packaging_cost'] ?? 0,
            'status' => $status,
        ]);
    }

    private function syncProductItems(Quote $quote, array $breakdown): void
    {
        $quote->items()->whereIn('type', ['product', QuoteItem::TYPE_FEE])->delete();

        foreach ($breakdown['products'] ?? [] as $line) {
            $quote->items()->create([
                'product_id' => $line['product_id'],
                'product_variation_id' => $line['product_variation_id'] ?? null,
                'options' => ($line['options'] ?? []) ?: null,
                'description' => $line['name'],
                'type' => 'product',
                'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'unit_price' => $line['unit_price'],
                'amount' => $line['line_total'],
            ]);
        }

        // Opções "uma vez no pedido" (ex: criação da arte): uma linha cada, sem estoque nem produção
        foreach ($breakdown['fees'] ?? [] as $line) {
            $quote->items()->create([
                'product_id' => $line['product_id'],
                'options' => [$line['option']],
                'description' => $line['name'],
                'type' => QuoteItem::TYPE_FEE,
                'quantity' => 1,
                'unit_cost' => $line['unit_cost'],
                'unit_price' => $line['unit_price'],
                'amount' => $line['line_total'],
            ]);
        }
    }

    /** Embalagem do pedido: guardada no pedido (o que saiu do estoque volta igual se ele for cancelado). */
    private function syncPackagingItems(Quote $quote, array $breakdown): void
    {
        $quote->items()->where('type', QuoteItem::TYPE_PACKAGING)->delete();

        foreach ($breakdown['order_packaging'] ?? [] as $line) {
            $quote->items()->create([
                'material_id' => $line['material_id'],
                'description' => $line['name'],
                'type' => QuoteItem::TYPE_PACKAGING,
                'quantity' => 1,
                'unit_weight' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'unit_price' => 0,
                'amount' => $line['line_total'],
            ]);
        }
    }

    private function syncMaterialItems(Quote $quote, array $breakdown): void
    {
        $quote->items()->where('type', 'material')->delete();

        foreach ($breakdown['materials'] ?? [] as $line) {
            $quote->items()->create([
                'material_id' => $line['material_id'],
                'description' => $line['name'],
                'type' => 'material',
                'quantity' => $quote->quantity,
                'unit_weight' => $line['weight'],
                'unit_cost' => $line['unit_cost'],
                // Vendido direto: preço de venda por g/un (0 = insumo consumido, só custo)
                'unit_price' => $line['unit_price'] ?? 0,
                'amount' => $line['line_total'],
            ]);
        }
    }

    /**
     * Baixa (-1) ou devolve (+1) a embalagem do pedido. Falta de sacola não barra a venda: o saldo pode ficar
     * negativo, como na ficha técnica.
     */
    private function movePackaging(Quote $quote, int $direction, string $type, string $note): void
    {
        $items = $quote->items()->where('type', QuoteItem::TYPE_PACKAGING)->whereNotNull('material_id')->get();
        if ($items->isEmpty()) {
            return;
        }

        $materials = Material::whereIn('id', $items->pluck('material_id'))->lockForUpdate()->get()->keyBy('id');
        foreach ($items as $item) {
            $material = $materials->get($item->material_id);
            if (! $material || $material->stock_quantity === null) {
                continue; // material excluído ou estoque não controlado
            }
            MaterialStock::move($material, $direction * (float) $item->unit_weight * (int) $item->quantity, $type, [
                'quote_id' => $quote->id,
                'note' => $note,
            ]);
        }
    }

    private function resolvePrinter(Request $request, array $data): ?Printer
    {
        $companyId = $request->user()->company_id;

        return isset($data['printer_id'])
            ? Printer::where('company_id', $companyId)->findOrFail($data['printer_id'])
            : null;
    }

    private function resolveSalesChannel(Request $request, array $data): ?SalesChannel
    {
        $companyId = $request->user()->company_id;

        return isset($data['sales_channel_id'])
            ? SalesChannel::where('company_id', $companyId)->findOrFail($data['sales_channel_id'])
            : null;
    }

    /**
     * @return array<int, array{material: Material, weight: float}>
     */
    private function resolveMaterials(Request $request, array $data): array
    {
        $lines = $data['materials'] ?? [];
        if ($lines === []) {
            return [];
        }

        $companyId = $request->user()->company_id;
        $materials = Material::where('company_id', $companyId)
            ->whereIn('id', collect($lines)->pluck('material_id'))
            ->with('category') // acabamento/embalagem fica fora da taxa de falha
            ->get()
            ->keyBy('id');

        return collect($lines)->map(function (array $line) use ($materials) {
            $material = $materials->get($line['material_id']);
            abort_unless($material, 404, 'Material não encontrado.');

            return ['material' => $material, 'weight' => (float) $line['weight']];
        })->all();
    }

    /**
     * @return array<int, array{product: Product, quantity: int}>
     */
    private function resolveProducts(Request $request, array $data): array
    {
        $lines = $data['products'] ?? [];
        if ($lines === []) {
            return [];
        }

        // variações (escolha e estoque) e categoria (cupom restrito por categoria)
        $products = Product::where('company_id', $request->user()->company_id)
            ->with(['variations', 'category', 'optionGroups.options'])
            ->whereIn('id', collect($lines)->pluck('product_id'))
            ->get()
            // A loja já está em mãos (o cálculo pergunta se é Pro pelo produto): sem buscar de novo por produto
            ->each(fn (Product $p) => $p->setRelation('company', $request->user()->company))
            ->keyBy('id');

        return collect($lines)->map(function (array $line) use ($products) {
            $product = $products->get($line['product_id']);
            abort_unless($product, 404, 'Produto não encontrado.');

            // Grades de opções (acabamento etc.): por id (app e catálogo) ou por nome (bot do WhatsApp)
            $optionIds = (array) ($line['option_ids'] ?? []);
            $optionLabels = (array) ($line['option_labels'] ?? []);
            if (! $product->has_variations) {
                // Produto sem variações: "variação" que é o nome de uma opção ("Redondos" do MODELO) vira a opção
                $optionIds = OptionPicker::withVariationLabel($product, $optionIds, $optionLabels, (string) ($line['variation_label'] ?? ''));
            }
            $options = OptionPicker::resolve($product, $optionIds, $optionLabels);

            $variation = null;
            $variationId = $line['product_variation_id'] ?? null;
            $label = trim((string) ($line['variation_label'] ?? ''));

            // Produto sem variações não tem o que escolher: variação mandada por engano (o bot às vezes inventa
            // uma, ex: "Personalizável") é ignorada em vez de recusar o pedido inteiro
            if (! $product->has_variations) {
                if ($variationId || $label !== '') {
                    \Illuminate\Support\Facades\Log::info("Pedido: variação ignorada em \"{$product->name}\" (produto sem variações): ".($label ?: "id {$variationId}"));
                }

                return ['product' => $product, 'variation' => null, 'quantity' => (int) $line['quantity'], 'options' => $options];
            }

            if ($label !== '') {
                // Compara sem acento e sem maiúscula: "Lilás" = "lilas" = "LILAS".
                $normalize = fn (string $v) => mb_strtolower(trim(Str::ascii($v)));
                $variation = $product->variations->first(fn ($v) => $normalize($v->display_name) === $normalize($label));

                if (! $variation) {
                    $options = $product->variations->pluck('display_name')->implode(', ');
                    abort(422, "Variação \"{$label}\" não existe em \"{$product->name}\". Opções: {$options}.");
                }
            } elseif ($variationId) {
                $variation = $product->variations->firstWhere('id', (int) $variationId);
                abort_unless($variation, 422, "Variação inválida para o produto \"{$product->name}\".");
            } else {
                // Sem isso a venda baixaria estoque do produto (que não é usado quando
                // há variações), deixando o estoque das variações intacto e errado.
                abort(422, "Escolha uma variação para o produto \"{$product->name}\".");
            }

            return [
                'product' => $product,
                'variation' => $variation,
                'quantity' => (int) $line['quantity'],
                'options' => $options,
            ];
        })->all();
    }

    /**
     * Margem, taxa de falha e custo extra são do dono: quem é da equipe não vê nem mexe — vale o padrão
     * das configurações (orçamento novo) ou o que o orçamento já tinha (edição).
     */
    /** Campos da entrega (pedido no app, remarcar e pedido do bot). */
    private static function deliveryRules(): array
    {
        return [
            'delivery_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'delivery_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'delivery_method' => ['sometimes', 'nullable', Rule::in(Delivery::METHODS)],
            'delivery_address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /** Retirada não tem endereço; hora sem data não faz sentido. */
    private static function normalizeDelivery(array $data): array
    {
        if (array_key_exists('delivery_address', $data)) {
            $data['delivery_address'] = trim((string) $data['delivery_address']) ?: null;
        }
        if (($data['delivery_method'] ?? null) === Delivery::METHOD_PICKUP) {
            $data['delivery_address'] = null;
        }
        if (array_key_exists('delivery_time', $data) && empty($data['delivery_date'])) {
            $data['delivery_time'] = null;
        }

        return $data;
    }

    private function validated(Request $request, ?Quote $quote = null): array
    {
        $data = self::completeDraft($request, self::normalizeDelivery($this->validatedInput($request)));

        if (! $request->user()->seesCosts()) {
            foreach (['markup_percent', 'failure_rate_percent', 'extra_costs'] as $field) {
                unset($data[$field]);
                if ($quote) {
                    $data[$field] = $quote->{$field};
                }
            }
        }

        return $data;
    }

    /**
     * Orçamento incompleto: precisa de pelo menos o nome do item, o cliente ou um item para ser salvo. Sem nome,
     * ganha um ("Orçamento de Ana" ou "Orçamento sem nome") para aparecer nas listas.
     */
    private static function completeDraft(Request $request, array $data): array
    {
        $data['name'] = trim((string) ($data['name'] ?? ''));
        $hasItem = ! empty($data['products']) || ! empty($data['materials']) || (int) ($data['print_time_minutes'] ?? 0) > 0;
        abort_if($data['name'] === '' && empty($data['customer_id']) && ! $hasItem, 422, 'Preencha pelo menos o nome do item ou escolha o cliente para salvar.');

        if ($data['name'] === '') {
            $customer = ! empty($data['customer_id'])
                ? \App\Models\Customer::where('company_id', $request->user()->company_id)->whereKey($data['customer_id'])->value('name')
                : null;
            $data['name'] = $customer ? 'Orçamento de '.\Illuminate\Support\Str::limit(trim($customer), 200, '') : 'Orçamento sem nome';
        }

        return $data;
    }

    private function validatedInput(Request $request): array
    {
        return $request->validate([
            // Nome opcional: o orçamento pode ser salvo incompleto (ver completeDraft())
            'name' => ['nullable', 'string', 'max:255'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'printer_id' => ['nullable', 'exists:printers,id'],
            'sales_channel_id' => ['nullable', 'exists:sales_channels,id'],
            'quantity' => ['sometimes', 'integer', 'min:1'],
            'print_time_minutes' => ['nullable', 'integer', 'min:0'],
            'setup_minutes' => ['sometimes', 'integer', 'min:0'],
            'postprocess_minutes' => ['sometimes', 'integer', 'min:0'],
            'extra_costs' => ['sometimes', 'numeric', 'min:0'],
            'failure_rate_percent' => ['nullable', 'numeric', 'min:0'],
            'markup_percent' => ['nullable', 'numeric', 'min:0'],
            'discount_amount' => ['sometimes', 'numeric', 'min:0'],
            // Cliente paga parte com o saldo de cashback (Pro) — o valor sai do saldo dele
            'use_cashback' => ['sometimes', 'boolean'],
            // Cupom de desconto da loja (Pro) — conferido em withCoupon()
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'delivery_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            // Agenda: data marcada (vale mais que o prazo em dias), hora opcional, forma e endereço
            ...self::deliveryRules(),
            'model_urls' => ['sometimes', 'nullable', 'array', 'max:10'],
            'model_urls.*' => ['url', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'materials' => ['sometimes', 'array'],
            'materials.*.material_id' => ['required', 'integer'],
            'materials.*.weight' => ['required', 'numeric', 'min:0'],
            'products' => ['sometimes', 'array'],
            'products.*.product_id' => ['required', 'integer'],
            'products.*.product_variation_id' => ['sometimes', 'nullable', 'integer'],
            'products.*.option_ids' => ['sometimes', 'nullable', 'array', 'max:30'],
            'products.*.option_ids.*' => ['integer'],
            // Nome das opções (o bot escreve o que o cliente disse: "Fosco" ou "Acabamento: Fosco")
            'products.*.option_labels' => ['sometimes', 'nullable', 'array', 'max:30'],
            'products.*.option_labels.*' => ['string', 'max:120'],
            'products.*.quantity' => ['required', 'integer', 'min:1'],
        ]);
    }

    /**
     * "Usar cashback": troca o pedido do formulário pelo saldo atual do cliente — o cálculo limita ao teto
     * do pedido (X%, fora itens em promoção). Sem o pedido, o valor é sempre zero (nunca vem do cliente).
     */
    private function withCashback(Request $request, array $data): array
    {
        $use = (bool) ($data['use_cashback'] ?? false);
        unset($data['use_cashback']);
        $data['cashback_amount'] = 0;

        if (! $use) {
            return $data;
        }

        $company = $request->user()->company;
        abort_unless(Cashback::isActive($company), 422, 'O cashback não está ligado (Configurações → Cashback, plano Pro).');
        abort_if(! empty($data['sales_channel_id']), 422, 'Cashback não vale para vendas em marketplace.');

        $customer = ! empty($data['customer_id']) ? $company->customers()->find($data['customer_id']) : null;
        abort_unless($customer, 422, 'Escolha o cliente para usar o cashback dele.');

        $data['cashback_amount'] = app(Cashback::class)->balance($customer);

        return $data;
    }

    /**
     * Cupom informado (`coupon_code`): troca o código pelo cupom, conferindo as regras de uso (validade,
     * limites, primeira compra). Na prévia (`$strict` false) o motivo da recusa volta pra tela em vez de erro.
     * Orçamento que já tinha o cupom continua com ele na edição, mesmo que tenha vencido depois.
     */
    private function withCoupon(Request $request, array $data, ?Quote $editing = null, bool $strict = true): array
    {
        $code = Coupon::normalizeCode($data['coupon_code'] ?? null);
        unset($data['coupon_code']);
        $data['coupon'] = null;

        if ($code === '') {
            return $data;
        }

        $company = $request->user()->company;
        $coupon = app(Coupons::class)->find($company, $code);
        $reason = $coupon ? null : 'Cupom não encontrado.';

        if ($coupon && ! ($editing && $editing->coupon_id === $coupon->id)) {
            $customer = ! empty($data['customer_id']) ? $company->customers()->find($data['customer_id']) : null;
            $reason = app(Coupons::class)->unavailableReason($coupon, $customer, ignoreQuoteId: $editing?->id);
        }

        if ($reason) {
            abort_if($strict, 422, $reason);
            $data['coupon_rejected'] = $reason;

            return $data;
        }

        $data['coupon'] = $coupon;

        return $data;
    }

    /** Cupom aceito mas sem desconto no pedido (pedido mínimo, só itens em promoção...): avisa em vez de salvar sem ele. */
    private function ensureCouponApplied(array $data, array $results): void
    {
        if (! ($data['coupon'] ?? null)) {
            return;
        }

        $applied = collect($results)->sum(fn ($r) => (float) ($r instanceof Quote ? $r->coupon_amount : $r['coupon_amount']));
        if ($applied <= 0) {
            $first = $results[0] ?? null;
            $note = $first instanceof Quote ? ($this->couponNotes[$first->id] ?? null) : ($first['coupon_note'] ?? null);
            abort(422, $note ?: 'O cupom não deu desconto neste pedido.');
        }
    }

    /** Limite total de usos conferido de novo com o cupom travado — dois pedidos ao mesmo tempo não passam do limite. */
    private function lockCoupon(?Coupon $coupon, ?int $ignoreQuoteId = null): void
    {
        if (! $coupon || $coupon->usage_limit === null) {
            return;
        }

        Coupon::whereKey($coupon->id)->lockForUpdate()->first();
        abort_if(app(Coupons::class)->uses($coupon, $ignoreQuoteId) >= $coupon->usage_limit, 422, 'Este cupom acabou de atingir o limite de usos.');
    }

    private function authorizeCompany(Request $request, Quote $quote): void
    {
        abort_unless($quote->company_id === $request->user()->company_id, 403);
    }
}
