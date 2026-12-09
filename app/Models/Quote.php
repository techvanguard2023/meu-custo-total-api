<?php

namespace App\Models;

use App\Services\ProductRecipe;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quote extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SENT = 'sent';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    public const PRODUCTION_PENDING = 'pending';
    public const PRODUCTION_IN_PRODUCTION = 'in_production';
    public const PRODUCTION_FINISHED = 'finished';
    public const PRODUCTION_DELIVERED = 'delivered';

    public const PRODUCTION_STATUSES = [
        self::PRODUCTION_PENDING,
        self::PRODUCTION_IN_PRODUCTION,
        self::PRODUCTION_FINISHED,
        self::PRODUCTION_DELIVERED,
    ];

    public const PAYMENT_CASH = 'dinheiro';
    public const PAYMENT_PIX = 'pix';
    public const PAYMENT_CREDIT = 'credito';
    public const PAYMENT_DEBIT = 'debito';

    public const PAYMENT_METHODS = [
        self::PAYMENT_CASH,
        self::PAYMENT_PIX,
        self::PAYMENT_CREDIT,
        self::PAYMENT_DEBIT,
    ];

    public const PAYMENT_UNPAID = 'unpaid';
    public const PAYMENT_PARTIAL = 'partial';
    public const PAYMENT_PAID = 'paid';
    public const PAYMENT_COURTESY = 'courtesy';

    protected $fillable = [
        'company_id', 'customer_id', 'printer_id', 'material_id',
        'name', 'is_incomplete', 'quantity', 'print_time_minutes', 'material_weight_g',
        'setup_minutes', 'postprocess_minutes', 'extra_costs',
        'failure_rate_percent', 'markup_percent', 'discount_amount', 'cashback_amount', 'coupon_id', 'coupon_code', 'coupon_amount', 'delivery_days', 'delivery_date', 'delivery_time', 'delivery_method', 'delivery_address',
        'material_cost', 'energy_cost', 'depreciation_cost', 'labor_cost',
        'failure_cost', 'subtotal_cost', 'final_price', 'unit_price',
        'profit_amount', 'status', 'production_status', 'production_order', 'is_new_order', 'approved_at',
        'payment_method', 'amount_paid', 'paid_at', 'is_courtesy', 'review_token', 'review_requested_at', 'notified_stages', 'external_reference', 'cancelled_at', 'cancel_reason',
        'model_urls', 'notes', 'paused_at', 'pause_reason',
        'sales_channel_id', 'channel_fee_amount', 'tax_amount', 'fixed_costs_amount', 'order_packaging_cost',
        'display_id', 'display_commission_amount', 'display_source', 'origin_display_id', 'origin_qr_code_id',
    ];

    protected $casts = [
        'is_incomplete' => 'boolean',
        'material_weight_g' => 'decimal:2',
        'model_urls' => 'array',
        'extra_costs' => 'decimal:2',
        'failure_rate_percent' => 'decimal:2',
        'markup_percent' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'cashback_amount' => 'decimal:2',
        'coupon_amount' => 'decimal:2',
        'material_cost' => 'decimal:2',
        'energy_cost' => 'decimal:2',
        'depreciation_cost' => 'decimal:2',
        'labor_cost' => 'decimal:2',
        'failure_cost' => 'decimal:2',
        'subtotal_cost' => 'decimal:2',
        'final_price' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'profit_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'channel_fee_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'fixed_costs_amount' => 'decimal:2',
        'order_packaging_cost' => 'decimal:2',
        'display_commission_amount' => 'decimal:2',
        'is_courtesy' => 'boolean',
        'is_new_order' => 'boolean',
        'approved_at' => 'datetime',
        'delivery_date' => 'date:Y-m-d',
        'paid_at' => 'datetime',
        'review_requested_at' => 'datetime',
        'charge_requested_at' => 'datetime',
        'notified_stages' => 'array',
        'cancelled_at' => 'datetime',
        'paused_at' => 'datetime',
    ];

    protected $appends = ['payment_status', 'amount_due'];

    /**
     * Situação do recebimento, derivada do valor — nunca armazenada. Guardar o
     * rótulo junto do valor abriria espaço pros dois discordarem entre si.
     */
    protected function paymentStatus(): Attribute
    {
        return Attribute::get(function () {
            // Cortesia vem antes de tudo: é a única situação que o valor não revela.
            if ($this->is_courtesy) {
                return self::PAYMENT_COURTESY;
            }

            $paid = (float) $this->amount_paid;
            $total = (float) $this->final_price;

            return match (true) {
                $paid <= 0 => self::PAYMENT_UNPAID,
                $paid >= $total => self::PAYMENT_PAID,
                default => self::PAYMENT_PARTIAL,
            };
        });
    }

    /** Quanto ainda falta receber desta venda. Cortesia não gera nada a receber. */
    protected function amountDue(): Attribute
    {
        return Attribute::get(
            fn () => $this->is_courtesy
                ? 0.0
                : round(max(0, (float) $this->final_price - (float) $this->amount_paid), 2)
        );
    }

    /**
     * Custo total da venda: produção (material, energia, máquina, mão de obra, extras), falhas e o custo dos
     * produtos de estoque — a mesma regra dos Relatórios. Usa os itens carregados.
     */
    public function totalCost(): float
    {
        $products = $this->items->whereIn('type', ['product', QuoteItem::TYPE_FEE])->sum(fn ($item) => (float) $item->unit_cost * (int) $item->quantity);

        return round((float) $this->subtotal_cost + (float) $this->failure_cost + $products, 2);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * Registra a data em que o pedido entrou em cada etapa da produção — é a linha do tempo que o cliente vê
     * em "Meus pedidos". Toda mudança de etapa passa pelo model (criação, Kanban, aprovação, expositor).
     */
    protected static function booted(): void
    {
        static::created(fn (Quote $quote) => $quote->recordStage());

        // Registro de pagamentos: toda mudança no valor recebido vira uma linha (ver QuotePayments)
        // ("created" e "updated" separados: wasRecentlyCreated continua true nas gravações seguintes do mesmo objeto)
        static::created(function (Quote $quote) {
            if ((float) $quote->amount_paid != 0) {
                app(\App\Services\QuotePayments::class)->recordChange($quote, 0.0, (float) $quote->amount_paid);
            }
        });
        static::updated(function (Quote $quote) {
            if ($quote->wasChanged('amount_paid')) {
                app(\App\Services\QuotePayments::class)->recordChange($quote, (float) $quote->getOriginal('amount_paid'), (float) $quote->amount_paid);
            }
        });
        static::updated(function (Quote $quote) {
            if ($quote->wasChanged('production_status')) {
                $quote->recordStage();
            }

            // Cashback (Pro): credita quando a venda fica entregue e paga — qualquer que seja a ordem
            if ($quote->wasChanged(['status', 'production_status', 'paid_at'])) {
                app(\App\Services\Cashback::class)->creditPurchase($quote);
            }

            // Peça sob encomenda vendida sem estoque pronto: os insumos da ficha técnica baixam
            // quando o pedido entra em produção (ou pula direto pra pronto/entregue).
            if (($quote->wasChanged('production_status') || $quote->wasChanged('status'))
                && $quote->status === self::STATUS_APPROVED
                && in_array($quote->production_status, ProductRecipe::CONSUMING_STAGES, true)) {
                app(ProductRecipe::class)->consumeForQuote($quote);
            }
        });
    }

    private function recordStage(): void
    {
        if ($this->production_status) {
            \Illuminate\Support\Facades\DB::table('quote_stage_events')->insert([
                'quote_id' => $this->id,
                'stage' => $this->production_status,
                'created_at' => now(),
            ]);
        }
    }

    public function stageEvents(): HasMany
    {
        return $this->hasMany(QuoteStageEvent::class);
    }

    /** Registro de pagamentos (ver App\Services\QuotePayments) */
    public function payments(): HasMany
    {
        return $this->hasMany(QuotePayment::class)->orderBy('id');
    }

    /** Pix gerados pelo sistema (Mercado Pago) */
    public function charges(): HasMany
    {
        return $this->hasMany(PaymentCharge::class)->latest('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class);
    }

    /** Entregas de parte do pedido (entrega dividida), da mais nova para a mais antiga. */
    public function partialDeliveries(): HasMany
    {
        return $this->hasMany(QuotePartialDelivery::class)->latest()->latest('id');
    }

    /** Provas de arte enviadas ao cliente (uma por versão). */
    public function artProofs(): HasMany
    {
        return $this->hasMany(ArtProof::class)->orderByDesc('version');
    }

    /** Briefings da arte do pedido (o mais novo primeiro; na prática um por pedido). */
    public function artBriefs(): HasMany
    {
        return $this->hasMany(ArtBrief::class)->latest('id');
    }

    /** O briefing mais recente — a produção mostra "briefing aguardando" / "briefing recebido". */
    public function latestArtBrief(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ArtBrief::class)->ofMany('id', 'max');
    }

    /** A prova mais recente — o que a produção e as listas mostram ("arte aguardando aprovação"). */
    public function latestArtProof(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ArtProof::class)->ofMany('version', 'max');
    }

    /**
     * O que o cliente efetivamente comprou: os produtos do orçamento, os materiais vendidos direto (com preço de
     * venda no cadastro — os outros insumos, filamento e embalagem, são custo interno e não aparecem pro cliente) e,
     * quando há, a peça impressa sob medida. Sem nada disso (orçamento de peça avulsa), vira uma linha só.
     *
     * @return array<int, array{description: string, quantity: int, unit_price: float, amount: float}>
     */
    public function soldLines(): array
    {
        // Produtos e, logo depois, as opções cobradas uma vez no pedido ("Criação da arte (Caneca)")
        $products = $this->items->whereIn('type', ['product', QuoteItem::TYPE_FEE]);
        $soldMaterials = $this->items->where('type', 'material')->filter(fn ($i) => (float) $i->unit_price > 0);
        $name = trim(explode('|__JSON__|', (string) $this->name)[0]) ?: "Venda #{$this->id}";
        $quantity = max(1, (int) $this->quantity);

        if ($products->isEmpty() && $soldMaterials->isEmpty()) {
            return [[
                'description' => $name,
                'quantity' => $quantity,
                'unit_price' => round((float) $this->final_price / $quantity, 2),
                'amount' => (float) $this->final_price,
            ]];
        }

        $lines = $products->map(fn ($i) => [
            'description' => $i->description,
            'quantity' => (int) $i->quantity,
            'unit_price' => (float) $i->unit_price,
            'amount' => (float) $i->amount,
        ])->values()->all();

        // Unidade do material (g ou un) decide como a linha aparece
        $soldMaterials->loadMissing('material.category');
        foreach ($soldMaterials as $i) {
            $lines[] = self::soldMaterialLine($i);
        }
        $itemsTotal = collect($lines)->sum('amount');

        // Peça impressa sob medida (ou, sem produtos, o resto do pedido): o que sobra do total depois dos itens —
        // sem esta linha ela sumia (o cliente via itens somando menos que o total, no PDF, no perfil e em
        // "Meus pedidos").
        if ((int) $this->print_time_minutes > 0 || $products->isEmpty()) {
            $printed = round((float) $this->final_price - $itemsTotal, 2);
            if ($printed > 0.009) {
                $lines[] = [
                    'description' => $name,
                    'quantity' => $quantity,
                    'unit_price' => round($printed / $quantity, 2),
                    'amount' => $printed,
                ];
            }
        }

        return $lines;
    }

    /** Material vendido direto: por unidade ("3x Switch") ou, se for por peso, numa linha só ("PLA Preto (500 g)"). */
    private static function soldMaterialLine(QuoteItem $item): array
    {
        $units = (float) $item->unit_weight * max(1, (int) $item->quantity);
        $amount = round($units * (float) $item->unit_price, 2);
        $byWeight = $item->material?->unitLabel() === 'g';
        $whole = abs($units - round($units)) < 0.0001;

        if ($byWeight || ! $whole) {
            $label = rtrim(rtrim(number_format($units, 2, ',', '.'), '0'), ',').($byWeight ? ' g' : ' un');

            return ['description' => "{$item->description} ({$label})", 'quantity' => 1, 'unit_price' => $amount, 'amount' => $amount];
        }

        return ['description' => $item->description, 'quantity' => (int) round($units), 'unit_price' => (float) $item->unit_price, 'amount' => $amount];
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class);
    }

    public function display(): BelongsTo
    {
        return $this->belongsTo(Display::class);
    }
}
