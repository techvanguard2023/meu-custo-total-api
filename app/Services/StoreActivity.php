<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\CashEntry;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Material;
use App\Models\Product;
use App\Models\Quote;
use App\Models\SalesGoal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Histórico da loja: quem fez o quê (mudou preço, cancelou venda, mexeu no estoque, mudou perfil da equipe...). Os
 * controllers chamam record() nos pontos que importam — registro legível, sem o barulho de cada gravação automática.
 * Nunca atrapalha a ação: qualquer falha ao registrar só vai pro log.
 */
class StoreActivity
{
    /** Ação → [grupo, texto]. {s} = o item (venda, produto...). */
    public const ACTIONS = [
        'quote.created' => ['sales', 'criou o orçamento {s}'],
        'quote.updated' => ['sales', 'editou o orçamento {s}'],
        'quote.approved' => ['sales', 'aprovou a venda {s}'],
        'quote.rejected' => ['sales', 'recusou o orçamento {s}'],
        'quote.cancelled' => ['sales', 'cancelou a venda {s}'],
        'quote.deleted' => ['sales', 'excluiu o orçamento {s}'],
        'quote.payment' => ['sales', 'mudou o recebimento da venda {s}'],
        'quote.quick_sale' => ['sales', 'fez a venda {s} no Caixa'],
        'quote.customer' => ['sales', 'pôs o cliente na venda {s}'],
        'product.created' => ['products', 'cadastrou o produto {s}'],
        'product.updated' => ['products', 'alterou o produto {s}'],
        'product.deleted' => ['products', 'excluiu o produto {s}'],
        'product.produced' => ['products', 'lançou produção de {s}'],
        'material.created' => ['products', 'cadastrou o insumo {s}'],
        'material.updated' => ['products', 'alterou o insumo {s}'],
        'material.deleted' => ['products', 'excluiu o insumo {s}'],
        'customer.deleted' => ['customers', 'excluiu o cliente {s}'],
        'customer.merged' => ['customers', 'juntou cadastros duplicados em {s}'],
        'customer.cashback_adjusted' => ['customers', 'ajustou o cashback de {s}'],
        'coupon.created' => ['marketing', 'criou o cupom {s}'],
        'coupon.updated' => ['marketing', 'alterou o cupom {s}'],
        'coupon.deleted' => ['marketing', 'excluiu o cupom {s}'],
        'cash_entry.created' => ['finance', 'lançou {s} no fluxo de caixa'],
        'cash_entry.updated' => ['finance', 'alterou o lançamento {s}'],
        'cash_entry.deleted' => ['finance', 'excluiu o lançamento {s}'],
        'cash_entry.paid' => ['finance', 'marcou como pago {s}'],
        'cash_entry.unpaid' => ['finance', 'desfez o pagamento de {s}'],
        'goal.updated' => ['finance', 'definiu a meta de vendas de {s}'],
        'goal.deleted' => ['finance', 'tirou a meta de vendas de {s}'],
        'team.invited' => ['team', 'convidou {s} para a equipe'],
        'team.updated' => ['team', 'alterou o acesso de {s}'],
        'team.removed' => ['team', 'removeu {s} da equipe'],
        'settings.updated' => ['settings', 'alterou as configurações de preço e custos'],
        'settings.cashback' => ['settings', 'alterou o programa de cashback'],
        'settings.name' => ['settings', 'mudou o nome da loja'],
    ];

    public const GROUPS = [
        'sales' => 'Vendas',
        'products' => 'Produtos e estoque',
        'customers' => 'Clientes',
        'marketing' => 'Cupons',
        'finance' => 'Financeiro',
        'team' => 'Equipe',
        'settings' => 'Configurações',
    ];

    /** Campo → [rótulo, tipo]. tipo: money | percent | number | bool | text | role | payment */
    public const FIELDS = [
        'name' => ['Nome', 'text'],
        'sale_price' => ['Preço', 'money'],
        'cost' => ['Custo', 'money'],
        'stock_quantity' => ['Estoque', 'number'],
        'min_stock' => ['Estoque mínimo', 'number'],
        'discount_percent' => ['Desconto', 'percent'],
        'active' => ['Ativo', 'bool'],
        'show_in_catalog' => ['No catálogo', 'bool'],
        'made_to_order' => ['Sob encomenda', 'bool'],
        'final_price' => ['Total', 'money'],
        'discount_amount' => ['Desconto', 'money'],
        'amount_paid' => ['Recebido', 'money'],
        'payment_method' => ['Forma de pagamento', 'payment'],
        'is_courtesy' => ['Cortesia', 'bool'],
        'spool_cost' => ['Preço do rolo', 'money'],
        'cost_per_g' => ['Custo por grama', 'money'],
        'role' => ['Perfil', 'role'],
        'electricity_rate_kwh' => ['Tarifa de energia (kWh)', 'money'],
        'labor_hour_rate' => ['Hora de trabalho', 'money'],
        'default_failure_rate' => ['Taxa de falha', 'percent'],
        'default_markup' => ['Margem padrão', 'percent'],
        'minimum_order_price' => ['Pedido mínimo', 'money'],
        'tax_percent' => ['Imposto sobre a venda', 'percent'],
        'tax_fixed_monthly' => ['Imposto fixo por mês', 'money'],
        'fixed_costs_mode' => ['Custos fixos no preço', 'text'],
        'estimated_monthly_revenue' => ['Faturamento estimado', 'money'],
        'orders_per_month' => ['Pedidos por mês', 'number'],
        'cashback_enabled' => ['Cashback ligado', 'bool'],
        'cashback_purchase_percent' => ['Cashback por compra', 'percent'],
        'cashback_max_redeem_percent' => ['Uso máximo do cashback', 'percent'],
        'cashback_validity_months' => ['Validade do cashback (meses)', 'number'],
        'code' => ['Código', 'text'],
        'type' => ['Tipo', 'text'],
        'value' => ['Valor', 'number'],
        'amount' => ['Valor', 'money'],
        'description' => ['Descrição', 'text'],
        'due_date' => ['Vencimento', 'text'],
        'category' => ['Categoria', 'text'],
        'revenue_goal' => ['Meta de faturamento', 'money'],
        'profit_goal' => ['Meta de lucro', 'money'],
        'orders_goal' => ['Meta de vendas', 'number'],
        'balance' => ['Saldo', 'money'],
    ];

    private const SUBJECT_TYPES = [
        Quote::class => 'quote',
        Product::class => 'product',
        Material::class => 'material',
        Customer::class => 'customer',
        Coupon::class => 'coupon',
        CashEntry::class => 'cash_entry',
        SalesGoal::class => 'goal',
        User::class => 'user',
    ];

    /**
     * Registra uma ação da loja.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes  campo => [antes, depois]
     */
    public static function record(Request $request, string $action, ?Model $subject = null, array $changes = [], array $meta = [], ?string $label = null): void
    {
        try {
            $user = $request->user();
            if (! $user?->company_id) {
                return;
            }
            $token = $user->currentAccessToken();
            $integration = $token && ! in_array($token->name ?? '', ['api'], true) && ! str_starts_with((string) ($token->name ?? ''), 'impersonation:');

            ActivityLog::create([
                'company_id' => $user->company_id,
                'user_id' => $user->id,
                'user_name' => $integration ? 'Integração ('.Str::limit((string) $token->name, 40, '').')' : Str::limit((string) $user->name, 120, ''),
                'user_role' => $user->role,
                'impersonated_by' => AdminAudit::impersonatorId($token),
                'action' => $action,
                'subject_type' => $subject ? (self::SUBJECT_TYPES[$subject::class] ?? Str::snake(class_basename($subject))) : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => Str::limit($label ?? ($subject ? self::labelFor($subject) : ''), 160, '') ?: null,
                'changes' => $changes ?: null,
                'meta' => $meta ?: null,
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning("Histórico da loja não registrado ({$action}): ".$e->getMessage());
        }
    }

    /** Campos que mudaram entre dois estados (números comparados pelo valor, vazio = null). */
    public static function diff(array $before, array $after, array $fields): array
    {
        $norm = function ($v) {
            if ($v === '' || $v === null) {
                return null;
            }
            if (is_bool($v)) {
                return $v;
            }
            if (is_numeric($v)) {
                return round((float) $v, 4);
            }
            if ($v instanceof \DateTimeInterface) {
                return $v->format('Y-m-d');
            }

            return is_scalar($v) ? (string) $v : json_encode($v);
        };
        $changes = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $after)) {
                continue;
            }
            $old = $norm($before[$field] ?? null);
            $new = $norm($after[$field]);
            // bool vindo como 0/1 do banco
            if (is_bool($new) && ! is_bool($old) && $old !== null) {
                $old = (bool) $old;
            }
            if ($old !== $new) {
                $changes[$field] = [$old, $new];
            }
        }

        return $changes;
    }

    /** Campos acompanhados no produto e nas variações. */
    public const PRODUCT_FIELDS = ['name', 'sale_price', 'cost', 'stock_quantity', 'min_stock', 'discount_percent', 'active', 'show_in_catalog', 'made_to_order'];

    public const VARIATION_FIELDS = ['sale_price', 'cost', 'stock_quantity', 'min_stock', 'active'];

    /** Retrato do produto (e das variações) pra comparar antes x depois. */
    public static function productSnapshot(Product $product): array
    {
        $snapshot = $product->only(self::PRODUCT_FIELDS);
        foreach ($product->variations()->get() as $variation) {
            $name = (string) ($variation->display_name ?: '#'.$variation->id);
            foreach (self::VARIATION_FIELDS as $field) {
                $snapshot["{$field}@{$name}"] = $variation->{$field};
            }
        }

        return $snapshot;
    }

    public static function productChanges(array $before, array $after): array
    {
        return self::diff($before, $after, array_unique(array_merge(array_keys($before), array_keys($after))));
    }

    public static function labelFor(Model $subject): string
    {
        return match (true) {
            $subject instanceof Quote => '#'.$subject->id.($subject->name ? ' · '.$subject->name : ''),
            $subject instanceof Coupon => (string) $subject->code,
            $subject instanceof CashEntry => (string) $subject->description,
            $subject instanceof SalesGoal => SalesGoals::monthLabel($subject->month),
            default => (string) ($subject->name ?? '#'.$subject->getKey()),
        };
    }

    /** Registro pronto pra tela (texto, campos com rótulo, link pro item). */
    public static function present(ActivityLog $log): array
    {
        [$group, $template] = self::ACTIONS[$log->action] ?? ['other', $log->action];
        $subject = $log->subject_label ? '"'.$log->subject_label.'"' : '';
        if (in_array($log->subject_type, ['quote', 'cash_entry'], true) && $log->subject_label) {
            $subject = $log->subject_label;
        }

        return [
            'id' => $log->id,
            'created_at' => $log->created_at?->toIso8601String(),
            'user' => ['id' => $log->user_id, 'name' => $log->user_name ?: 'Alguém', 'role' => $log->user_role],
            'via_support' => $log->impersonated_by !== null,
            'action' => $log->action,
            'group' => $group,
            'text' => trim(preg_replace('/\s+/', ' ', str_replace('{s}', $subject, $template))),
            'subject' => $log->subject_type ? [
                'type' => $log->subject_type,
                'id' => $log->subject_id,
                'label' => $log->subject_label,
                'link' => self::link($log->subject_type, $log->subject_id),
            ] : null,
            'changes' => collect($log->changes ?? [])->map(function ($pair, $key) {
                // "stock_quantity@Azul" = campo de uma variação
                [$field, $variation] = array_pad(explode('@', (string) $key, 2), 2, null);
                $label = self::FIELDS[$field][0] ?? Str::headline($field);

                return [
                    'field' => $key,
                    'label' => $variation ? "{$label} ({$variation})" : $label,
                    'kind' => self::FIELDS[$field][1] ?? 'text',
                    'from' => $pair[0] ?? null,
                    'to' => $pair[1] ?? null,
                ];
            })->values()->all(),
            'meta' => $log->meta ?? (object) [],
        ];
    }

    private static function link(string $type, ?int $id): ?string
    {
        return match ($type) {
            'quote' => $id ? "/quotes/{$id}" : '/quotes',
            'product' => $id ? "/products?edit={$id}" : '/products',
            'material' => '/materials',
            'customer' => $id ? "/customers/{$id}" : '/customers',
            'coupon' => '/cupons',
            'cash_entry' => '/financeiro',
            'goal' => '/metas',
            'user' => '/equipe',
            default => null,
        };
    }
}
