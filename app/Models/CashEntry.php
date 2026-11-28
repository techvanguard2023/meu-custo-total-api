<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Despesa ou receita lançada no fluxo de caixa. Sem paid_on = em aberto (conta a pagar / a receber).
 * Os recebimentos das vendas não são lançamentos: vêm de QuotePayment (ver App\Services\CashFlow).
 */
class CashEntry extends Model
{
    public const TYPE_EXPENSE = 'expense';

    public const TYPE_INCOME = 'income';

    /**
     * [chave => [nome, entra no resultado do mês?]]. Fora do resultado: compra de insumo (vira custo quando o
     * produto é vendido), equipamento (investimento; a depreciação já está no custo das vendas), retirada do dono
     * e empréstimos — mexem no caixa, mas não são despesa do mês.
     */
    public const EXPENSE_CATEGORIES = [
        'materials' => ['Compra de insumos e materiais', false],
        'rent' => ['Aluguel e condomínio', true],
        'utilities' => ['Água, luz e internet', true],
        'salaries' => ['Salários e pró-labore', true],
        'taxes' => ['Impostos e guias (DAS, MEI)', true],
        'fees' => ['Tarifas e taxas', true],
        'shipping' => ['Frete e correios', true],
        'marketing' => ['Marketing e anúncios', true],
        'software' => ['Assinaturas e sistemas', true],
        'maintenance' => ['Manutenção e peças', true],
        'services' => ['Contador e serviços', true],
        'equipment' => ['Equipamentos (investimento)', false],
        'withdrawal' => ['Retirada do dono', false],
        'loan' => ['Empréstimo e financiamento', false],
        'other' => ['Outras despesas', true],
    ];

    public const INCOME_CATEGORIES = [
        'sale_other' => ['Venda fora do sistema', true],
        'service' => ['Serviço prestado', true],
        'refund' => ['Reembolso e estorno', true],
        'contribution' => ['Aporte do dono', false],
        'loan' => ['Empréstimo recebido', false],
        'other' => ['Outras receitas', true],
    ];

    public const PAYMENT_METHODS = ['pix', 'dinheiro', 'debito', 'credito', 'boleto', 'transferencia'];

    protected $fillable = [
        'company_id', 'type', 'category', 'description', 'amount', 'due_date', 'paid_on', 'payment_method',
        'supplier', 'notes', 'series_id', 'installment', 'installments', 'user_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'due_date' => 'date:Y-m-d',
        'paid_on' => 'date:Y-m-d',
        'installment' => 'integer',
        'installments' => 'integer',
    ];

    public static function categories(string $type): array
    {
        return $type === self::TYPE_INCOME ? self::INCOME_CATEGORIES : self::EXPENSE_CATEGORIES;
    }

    public static function categoryLabel(string $type, string $category): string
    {
        return self::categories($type)[$category][0] ?? 'Outros';
    }

    /** Entra no resultado do mês (DRE)? */
    public static function inResult(string $type, string $category): bool
    {
        return self::categories($type)[$category][1] ?? true;
    }

    public function isPaid(): bool
    {
        return $this->paid_on !== null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
