<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Cashback;
use App\Services\CashbackImage;
use App\Services\CashbackRetroactive;
use App\Services\ProductRecipe;
use App\Support\Background;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Services\StoreActivity;

class SettingsController extends Controller
{
    use EnforcesPlanLimits;

    public function show(Request $request)
    {
        return $request->user()->company->setting;
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'electricity_rate_kwh' => ['required', 'numeric', 'min:0'],
            'labor_hour_rate' => ['required', 'numeric', 'min:0'],
            'default_failure_rate' => ['required', 'numeric', 'min:0'],
            'default_markup' => ['required', 'numeric', 'min:0'],
            'minimum_order_price' => ['required', 'numeric', 'min:0'],
            // Desconto por valor do pedido (Pro): "a partir de R$ X, Y% de desconto"
            'order_discount_tiers' => ['sometimes', 'nullable', 'array', 'max:5'],
            'order_discount_tiers.*.min_total' => ['required', 'numeric', 'gt:0', 'max:99999999', 'distinct'],
            'order_discount_tiers.*.percent' => ['required', 'numeric', 'gt:0', 'max:95'],
            ...self::FIXED_COSTS_RULES,
        ], self::FIXED_COSTS_MESSAGES);

        $setting = $request->user()->company->setting;

        // Funcionários e impostos (Essencial e Pro). Quem não tem o plano mantém o que já estava gravado e
        // ainda pode desligar (sem rateio e sem imposto %), mas não criar nem alterar.
        $fixed = $this->normalizeFixedCosts($data, $setting);
        foreach (array_keys($fixed) as $key) {
            unset($data[$key]);
        }
        if ($fixed !== []) {
            $current = collect(self::FIXED_COSTS_FIELDS)->mapWithKeys(fn ($k) => [$k => $this->fixedCostValue($setting, $k)])->all();
            $proposed = array_merge($current, $fixed);
            if ($proposed != $current && ! $this->isEssential($request)) {
                $turningOff = $proposed['fixed_costs_mode'] === \App\Models\Setting::FIXED_COSTS_NONE && (float) $proposed['tax_percent'] === 0.0;
                abort_unless($turningOff, 403, '"Funcionários e impostos" é um recurso dos planos Essencial e Pro. Assine para desbloquear.');
            }
            $this->validateFixedCosts($setting->replicate()->forceFill($proposed));
            $data = array_merge($data, $fixed);
        }

        if (array_key_exists('order_discount_tiers', $data)) {
            $tiers = collect($data['order_discount_tiers'] ?? [])
                ->map(fn ($t) => ['min_total' => round((float) $t['min_total'], 2), 'percent' => round((float) $t['percent'], 2)])
                ->sortBy('min_total')
                ->values()
                ->all();
            $data['order_discount_tiers'] = $tiers === [] ? null : $tiers;

            // Mesmo critério dos produtos: sair do Pro não trava a tela de custos, só impede criar/alterar faixas.
            if (! $this->isPro($request)) {
                $unchanged = $data['order_discount_tiers'] === $setting->order_discount_tiers;
                abort_unless(
                    $data['order_discount_tiers'] === null || $unchanged,
                    403,
                    '"Desconto por valor do pedido" é um recurso exclusivo do plano Pro. Assine para desbloquear.'
                );
                if ($unchanged) {
                    unset($data['order_discount_tiers']);
                }
            }
        }

        $tracked = ['electricity_rate_kwh', 'labor_hour_rate', 'default_failure_rate', 'default_markup', 'minimum_order_price', 'fixed_costs_mode', 'estimated_monthly_revenue', 'orders_per_month', 'tax_percent', 'tax_fixed_monthly'];
        $lists = ['employees' => 'Funcionários', 'fixed_expenses' => 'Despesas fixas', 'order_discount_tiers' => 'Desconto por valor do pedido'];
        $beforeSetting = $setting->only([...$tracked, ...array_keys($lists)]);

        $setting->update($data);

        $settingChanges = StoreActivity::diff($beforeSetting, $setting->only($tracked), $tracked);
        // Listas (funcionários, despesas, faixas de desconto): só diz que mudou
        foreach (array_keys($lists) as $list) {
            if (array_key_exists($list, $data) && json_encode($beforeSetting[$list] ?? null) !== json_encode($setting->{$list})) {
                $settingChanges[$list] = [null, 'alterado'];
            }
        }
        if ($settingChanges) {
            StoreActivity::record($request, 'settings.updated', null, $settingChanges);
        }

        // Produtos com custo pela ficha técnica usam energia, mão de obra e taxa de falha daqui
        // (e a margem, nos que seguem o preço sugerido)
        // (e funcionários/impostos: hora da folha, imposto e rateio por dentro no preço sugerido)
        if ($setting->wasChanged(['electricity_rate_kwh', 'labor_hour_rate', 'default_failure_rate', 'default_markup', ...self::FIXED_COSTS_FIELDS])) {
            app(ProductRecipe::class)->refreshCompany($setting->company_id);
        }

        return $setting;
    }

    /** Campos de funcionários e impostos (Parâmetros de Precificação). */
    private const FIXED_COSTS_FIELDS = ['employees', 'fixed_expenses', 'fixed_costs_mode', 'estimated_monthly_revenue', 'orders_per_month', 'tax_percent', 'tax_fixed_monthly'];

    private const FIXED_COSTS_RULES = [
        'employees' => ['sometimes', 'nullable', 'array', 'max:50'],
        'employees.*.name' => ['required', 'string', 'max:80'],
        'employees.*.salary' => ['required', 'numeric', 'min:0', 'max:9999999'],
        'employees.*.charges_percent' => ['required', 'numeric', 'min:0', 'max:200'],
        'employees.*.hours_per_month' => ['required', 'numeric', 'min:0', 'max:744'],
        'fixed_expenses' => ['sometimes', 'nullable', 'array', 'max:30'],
        'fixed_expenses.*.name' => ['required', 'string', 'max:80'],
        'fixed_expenses.*.amount' => ['required', 'numeric', 'min:0', 'max:9999999'],
        'fixed_costs_mode' => ['sometimes', 'string', 'in:none,revenue,hour,order'],
        'estimated_monthly_revenue' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
        'orders_per_month' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        'tax_percent' => ['sometimes', 'numeric', 'min:0', 'max:50'],
        'tax_fixed_monthly' => ['sometimes', 'numeric', 'min:0', 'max:9999999'],
    ];

    private const FIXED_COSTS_MESSAGES = [
        'employees.*.name.required' => 'Informe o nome ou a função de cada funcionário.',
        'employees.*.salary.required' => 'Informe o salário de cada funcionário.',
        'employees.*.hours_per_month.max' => 'Um mês tem no máximo 744 horas.',
        'tax_percent.max' => 'O imposto sobre a venda pode ser no máximo 50%.',
        'employees.max' => 'Cadastre no máximo 50 funcionários.',
        'fixed_expenses.*.name.required' => 'Informe o nome de cada despesa fixa.',
        'fixed_expenses.*.amount.required' => 'Informe o valor por mês de cada despesa fixa.',
        'fixed_expenses.max' => 'Cadastre no máximo 30 despesas fixas.',
    ];

    /** Valores enviados de funcionários/impostos, já limpos (só os que vieram na requisição). */
    private function normalizeFixedCosts(array $data, \App\Models\Setting $setting): array
    {
        $out = [];
        if (array_key_exists('employees', $data)) {
            $employees = collect($data['employees'] ?? [])->map(fn ($e) => [
                'name' => trim((string) $e['name']),
                'salary' => round((float) $e['salary'], 2),
                'charges_percent' => round((float) $e['charges_percent'], 2),
                'hours_per_month' => round((float) $e['hours_per_month'], 1),
            ])->values()->all();
            $out['employees'] = $employees === [] ? null : $employees;
        }
        if (array_key_exists('fixed_expenses', $data)) {
            $expenses = collect($data['fixed_expenses'] ?? [])->map(fn ($e) => [
                'name' => trim((string) $e['name']),
                'amount' => round((float) $e['amount'], 2),
            ])->values()->all();
            $out['fixed_expenses'] = $expenses === [] ? null : $expenses;
        }
        if (array_key_exists('fixed_costs_mode', $data)) {
            $out['fixed_costs_mode'] = $data['fixed_costs_mode'];
        }
        if (array_key_exists('estimated_monthly_revenue', $data)) {
            $out['estimated_monthly_revenue'] = $data['estimated_monthly_revenue'] === null ? null : round((float) $data['estimated_monthly_revenue'], 2);
        }
        if (array_key_exists('orders_per_month', $data)) {
            $out['orders_per_month'] = $data['orders_per_month'] === null ? null : (int) $data['orders_per_month'];
        }
        foreach (['tax_percent', 'tax_fixed_monthly'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = round((float) $data[$key], 2);
            }
        }

        return $out;
    }

    /** Valor gravado no mesmo formato de normalizeFixedCosts (pra comparar se algo mudou). */
    private function fixedCostValue(\App\Models\Setting $setting, string $key): mixed
    {
        return match ($key) {
            'employees' => $setting->employees ?: null,
            'fixed_expenses' => $setting->fixed_expenses ?: null,
            'fixed_costs_mode' => $setting->fixedCostsMode(),
            'estimated_monthly_revenue' => $setting->estimated_monthly_revenue === null ? null : (float) $setting->estimated_monthly_revenue,
            'orders_per_month' => $setting->orders_per_month,
            default => (float) $setting->{$key},
        };
    }

    /** Cada forma de rateio precisa do seu dado; e imposto + rateio por dentro não podem engolir o preço. */
    private function validateFixedCosts(\App\Models\Setting $proposed): void
    {
        $mode = $proposed->fixedCostsMode();
        $errors = [];
        if ($mode !== \App\Models\Setting::FIXED_COSTS_NONE && $proposed->fixedCostsMonthly() <= 0) {
            $errors['employees'] = 'Cadastre pelo menos um funcionário com salário, uma despesa fixa ou um imposto fixo mensal para incluir no preço.';
        }
        if ($mode === \App\Models\Setting::FIXED_COSTS_REVENUE && (float) $proposed->estimated_monthly_revenue <= 0) {
            $errors['estimated_monthly_revenue'] = 'Informe o faturamento mensal estimado.';
        }
        if ($mode === \App\Models\Setting::FIXED_COSTS_HOUR && $proposed->employeeHoursMonthly() <= 0) {
            $errors['employees'] = 'Informe as horas trabalhadas por mês dos funcionários.';
        }
        if ($mode === \App\Models\Setting::FIXED_COSTS_ORDER && (int) $proposed->orders_per_month <= 0) {
            $errors['orders_per_month'] = 'Informe quantos pedidos a loja faz por mês.';
        }
        if ($errors === [] && $proposed->taxRate() + $proposed->fixedCostsPercent() > \App\Models\Setting::MAX_INSIDE_PERCENT) {
            $errors['estimated_monthly_revenue'] = 'Imposto + custos fixos passam de '.\App\Models\Setting::MAX_INSIDE_PERCENT.'% do faturamento — confira o faturamento estimado.';
        }

        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    /**
     * Prévia de funcionários e impostos, antes de salvar: faturamento e pedidos médios dos últimos 3 meses
     * (sugestões pros campos) e o preço de um produto de exemplo antes e depois dos valores informados.
     */
    public function fixedCostsPreview(Request $request)
    {
        $data = $request->validate(self::FIXED_COSTS_RULES, self::FIXED_COSTS_MESSAGES);
        $company = $request->user()->company;
        $setting = $company->setting;
        $proposed = $setting->replicate()->forceFill($this->normalizeFixedCosts($data, $setting));

        // Vendas aprovadas dos últimos 3 meses (ou desde o cadastro, se a loja é mais nova)
        $since = now()->subMonths(3);
        $months = max(1, min(3, (int) ceil($company->created_at->diffInDays(now()) / 30)));
        $sales = \App\Models\Quote::where('company_id', $company->id)
            ->where('status', \App\Models\Quote::STATUS_APPROVED)
            ->whereNull('cancelled_at')
            ->whereRaw('COALESCE(approved_at, created_at) >= ?', [$since])
            ->selectRaw('COUNT(*) as orders, COALESCE(SUM(final_price), 0) as revenue')
            ->first();

        return response()->json([
            'months' => $months,
            'suggested_revenue' => round((float) $sales->revenue / $months, 2),
            'suggested_orders' => (int) round($sales->orders / $months),
            'sample' => $this->samplePrice($company->id, $setting, $proposed),
        ]);
    }

    /** Um produto cujo preço é calculado (ficha técnica ou custo + margem), com o preço atual e o novo. */
    private function samplePrice(int $companyId, \App\Models\Setting $current, \App\Models\Setting $proposed): ?array
    {
        $product = \App\Models\Product::where('company_id', $companyId)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('auto_cost', true)->where('auto_price', true))
                ->orWhere(fn ($q) => $q->whereNull('sale_price')->where('cost', '>', 0)))
            ->orderByDesc('auto_price')
            ->orderByDesc('updated_at')
            ->first();
        if (! $product) {
            return null;
        }

        $recipe = app(ProductRecipe::class);
        $priceWith = function (\App\Models\Setting $setting) use ($product, $recipe) {
            if ($product->auto_cost) {
                $unit = $recipe->unitCost($product, null, $setting);

                return $product->auto_price ? (float) $unit['suggested_price'] : $setting->autoPrice($unit['total']);
            }

            return $setting->autoPrice($product->cost);
        };

        return [
            'name' => $product->name,
            'before' => $priceWith($current),
            'after' => $priceWith($proposed),
        ];
    }

    /**
     * Agenda (Pro): regras de entrega — dias em que a loja trabalha, antecedência mínima, limite de pedidos por dia,
     * datas bloqueadas, formas oferecidas e se o cliente escolhe a data no catálogo e no bot.
     */
    public function updateDelivery(Request $request)
    {
        $this->requirePro($request, 'Agenda');
        $data = $request->validate([
            'weekdays' => ['required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:0,6', 'distinct'],
            'min_days' => ['required', 'integer', 'min:0', 'max:60'],
            'daily_limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'blocked_dates' => ['sometimes', 'array', 'max:120'],
            'blocked_dates.*' => ['date_format:Y-m-d', 'distinct'],
            'methods' => ['required', 'array', 'min:1'],
            'methods.*' => [\Illuminate\Validation\Rule::in(\App\Support\Delivery::METHODS), 'distinct'],
            'customer_chooses' => ['required', 'boolean'],
        ], [
            'weekdays.required' => 'Marque pelo menos um dia em que a loja trabalha.',
            'weekdays.min' => 'Marque pelo menos um dia em que a loja trabalha.',
            'methods.required' => 'Escolha pelo menos uma forma de entrega.',
            'methods.min' => 'Escolha pelo menos uma forma de entrega.',
        ]);

        $today = now(\App\Support\Delivery::TZ)->toDateString();
        $rules = [
            'weekdays' => collect($data['weekdays'])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all(),
            'min_days' => (int) $data['min_days'],
            'daily_limit' => $data['daily_limit'] ? (int) $data['daily_limit'] : null,
            // Datas passadas não servem pra nada: saem da lista
            'blocked_dates' => collect($data['blocked_dates'] ?? [])->filter(fn ($d) => $d >= $today)->unique()->sort()->values()->all(),
            'methods' => array_values(array_intersect(\App\Support\Delivery::METHODS, $data['methods'])),
            'customer_chooses' => (bool) $data['customer_chooses'],
        ];
        $setting = $request->user()->company->setting;
        $setting->update(['delivery_rules' => $rules]);
        // O catálogo público guarda a página por alguns minutos: a pergunta da data entra ou sai na hora
        \App\Services\CatalogCache::forget($setting->company_id);

        return $setting->fresh();
    }

    /**
     * Embalagem do pedido (sacola, caixa de envio, cartão de agradecimento...): vai uma vez em cada pedido, entra no
     * custo (sai do lucro) e baixa o estoque quando a venda é aprovada. O preço para o cliente não muda.
     */
    public function updateOrderPackaging(Request $request)
    {
        $companyId = $request->user()->company_id;
        $data = $request->validate([
            'lines' => ['present', 'array', 'max:20'],
            'lines.*.material_id' => ['required', 'integer', 'distinct', \Illuminate\Validation\Rule::exists('materials', 'id')->where('company_id', $companyId)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999'],
        ], [
            'lines.*.material_id.exists' => 'Escolha um material cadastrado na loja.',
            'lines.*.material_id.distinct' => 'O mesmo material aparece duas vezes.',
            'lines.*.quantity.gt' => 'Informe a quantidade de cada item.',
        ]);

        $setting = $request->user()->company->setting;
        $setting->update([
            'order_packaging' => collect($data['lines'])
                ->map(fn ($l) => ['material_id' => (int) $l['material_id'], 'quantity' => round((float) $l['quantity'], 2)])
                ->values()->all() ?: null,
        ]);

        return $setting->fresh();
    }

    /**
     * Nome da loja (errou no cadastro, mudou de nome). O endereço do catálogo, o QR das placas e a sessão do
     * WhatsApp usam o slug, que fica como está — nenhum link já divulgado quebra.
     */
    public function updateName(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:255', 'regex:/\p{L}/u'],
        ], [
            'name.required' => 'Informe o nome da loja.',
            'name.min' => 'O nome da loja deve ter pelo menos 3 caracteres.',
            'name.max' => 'O nome da loja pode ter no máximo 255 caracteres.',
            'name.regex' => 'Informe um nome de loja válido.',
        ]);

        $company = $request->user()->company;
        $oldName = $company->name;
        $company->update(['name' => trim($data['name'])]);
        if ($oldName !== $company->name) {
            StoreActivity::record($request, 'settings.name', null, ['name' => [$oldName, $company->name]]);
        }

        // Nome nas faturas e recibos da Stripe (sem travar a tela se a Stripe não responder)
        if ($company->stripe_id) {
            $companyId = $company->id;
            Background::run(static function () use ($companyId) {
                try {
                    $company = Company::find($companyId);
                    $company?->updateStripeCustomer(['name' => $company->name]);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Nome da loja {$companyId} não atualizado na Stripe: ".$e->getMessage());
                }
            });
        }

        return response()->json(['name' => $company->name]);
    }

    /** GET /settings/receipt — dados da loja que saem no recibo de pagamento. */
    public function receipt(Request $request)
    {
        return response()->json($this->receiptPayload($request->user()->company));
    }

    /** PUT /settings/receipt — CPF/CNPJ, endereço e cidade do recibo (tudo opcional). */
    public function updateReceipt(Request $request)
    {
        $data = $request->validate([
            'receipt_tax_id' => ['nullable', 'string', 'max:20', function ($attribute, $value, $fail) {
                if (! in_array(strlen(preg_replace('/\D/', '', (string) $value)), [11, 14], true)) {
                    $fail('Informe um CPF (11 números) ou um CNPJ (14 números).');
                }
            }],
            'receipt_address' => ['nullable', 'string', 'max:255'],
            'receipt_city' => ['nullable', 'string', 'max:120'],
            // Liga/desliga a assinatura nos recibos (sem apagar a imagem guardada)
            'receipt_signature_enabled' => ['sometimes', 'boolean'],
            // Quem assina: a empresa (nome e CPF/CNPJ da loja) ou uma pessoa (nome, cargo e CPF dela)
            'receipt_signer_type' => ['sometimes', Rule::in(['company', 'person'])],
            'receipt_signer_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'receipt_signer_role' => ['sometimes', 'nullable', 'string', 'max:80'],
            'receipt_signer_tax_id' => ['sometimes', 'nullable', 'string', 'max:20', function ($attribute, $value, $fail) {
                if (strlen(preg_replace('/\D/', '', (string) $value)) !== 11) {
                    $fail('O CPF de quem assina tem 11 números.');
                }
            }],
            // Cupom não fiscal do Caixa
            'slip_paper_width' => ['sometimes', 'integer', Rule::in(\App\Services\SaleSlip::WIDTHS)],
            'slip_footer' => ['sometimes', 'nullable', 'string', 'max:200'],
            'slip_show_qr' => ['sometimes', 'boolean'],
            'slip_auto_print' => ['sometimes', 'boolean'],
            'slip_auto_send' => ['sometimes', 'boolean'],
        ], [
            'slip_paper_width.in' => 'A bobina tem 58 ou 80 mm.',
            'slip_footer.max' => 'A mensagem do rodapé pode ter até 200 letras.',
            'receipt_signer_name.max' => 'O nome de quem assina pode ter até 120 letras.',
            'receipt_signer_role.max' => 'O cargo pode ter até 80 letras.',
        ]);

        // Só muda o que veio: a chave da assinatura salva sozinha, sem mexer no CPF/CNPJ e no endereço
        $clean = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
        $company = $request->user()->company;
        $changes = [];
        if (array_key_exists('receipt_tax_id', $data)) {
            $changes['receipt_tax_id'] = ($digits = preg_replace('/\D/', '', (string) $data['receipt_tax_id'])) === '' ? null : $digits;
        }
        foreach (['receipt_address', 'receipt_city'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $clean($data[$field]);
            }
        }
        if (array_key_exists('receipt_signature_enabled', $data)) {
            $changes['receipt_signature_enabled'] = (bool) $data['receipt_signature_enabled'];
        }
        if (array_key_exists('receipt_signer_type', $data)) {
            $changes['receipt_signer_type'] = $data['receipt_signer_type'];
        }
        foreach (['receipt_signer_name', 'receipt_signer_role'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $clean($data[$field]);
            }
        }
        if (array_key_exists('receipt_signer_tax_id', $data)) {
            $changes['receipt_signer_tax_id'] = ($digits = preg_replace('/\D/', '', (string) $data['receipt_signer_tax_id'])) === '' ? null : $digits;
        }
        if (array_key_exists('slip_paper_width', $data)) {
            $changes['slip_paper_width'] = (int) $data['slip_paper_width'];
        }
        if (array_key_exists('slip_footer', $data)) {
            $changes['slip_footer'] = $clean($data['slip_footer']);
        }
        foreach (['slip_show_qr', 'slip_auto_print', 'slip_auto_send'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = (bool) $data[$field];
            }
        }
        // Assinatura de pessoa precisa do nome dela (é o que sai embaixo da linha)
        $type = $changes['receipt_signer_type'] ?? $company->receipt_signer_type;
        $name = array_key_exists('receipt_signer_name', $changes) ? $changes['receipt_signer_name'] : $company->receipt_signer_name;
        if ($type === 'person' && ! $name) {
            throw \Illuminate\Validation\ValidationException::withMessages(['receipt_signer_name' => 'Informe o nome de quem assina.']);
        }
        $company->update($changes);

        return response()->json($this->receiptPayload($company->fresh()));
    }

    private function receiptPayload(Company $company): array
    {
        return [
            'receipt_tax_id' => $company->receipt_tax_id,
            'receipt_address' => $company->receipt_address,
            'receipt_city' => $company->receipt_city,
            // Sem endereço próprio, o recibo usa o do catálogo
            'catalog_address' => $company->catalog_address,
            // Assinatura guardada (PNG em data URL, para a prévia) e se ela sai nos recibos
            'receipt_signature' => \App\Services\PaymentReceipts::signature($company, false),
            'receipt_signature_enabled' => (bool) ($company->receipt_signature_enabled ?? true),
            'receipt_signer_type' => $company->receipt_signer_type ?: 'company',
            'receipt_signer_name' => $company->receipt_signer_name,
            'receipt_signer_role' => $company->receipt_signer_role,
            'receipt_signer_tax_id' => $company->receipt_signer_tax_id,
            // Cupom não fiscal do Caixa
            ...\App\Services\SaleSlip::settings($company),
            'catalog_active' => $company->hasCatalogActive(),
        ];
    }

    /**
     * POST /settings/receipt/signature — assinatura do recibo: desenhada na tela (`drawing`, PNG em data URL) ou
     * imagem enviada (`image`, foto ou scan). Fica só o traço, num PNG guardado fora da pasta pública.
     */
    public function uploadReceiptSignature(Request $request)
    {
        $request->validate([
            'image' => ['required_without:drawing', 'nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'drawing' => ['required_without:image', 'nullable', 'string', 'max:3000000', 'starts_with:data:image/png;base64,'],
        ], [
            'image.required_without' => 'Desenhe a assinatura ou envie uma imagem.',
            'image.mimes' => 'Envie a assinatura em PNG ou JPG.',
            'image.max' => 'A imagem pode ter até 5 MB.',
            'drawing.starts_with' => 'Desenho inválido. Tente assinar de novo.',
        ]);

        $bytes = $request->hasFile('image')
            ? (string) file_get_contents($request->file('image')->getRealPath())
            : (string) base64_decode(substr((string) $request->input('drawing'), strlen('data:image/png;base64,')), true);

        try {
            $png = \App\Services\SignatureImage::normalize($bytes);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        $company = $request->user()->company;
        $old = $company->receipt_signature_path;
        $path = 'receipt-signatures/'.$company->id.'-'.\Illuminate\Support\Str::random(16).'.png';
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, $png);
        $company->update(['receipt_signature_path' => $path, 'receipt_signature_enabled' => true]);
        if ($old && $old !== $path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($old);
        }

        return response()->json($this->receiptPayload($company->fresh()));
    }

    /** DELETE /settings/receipt/signature — apaga a assinatura: o recibo volta a sair com a linha em branco. */
    public function deleteReceiptSignature(Request $request)
    {
        $company = $request->user()->company;
        if ($company->receipt_signature_path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($company->receipt_signature_path);
        }
        $company->update(['receipt_signature_path' => null]);

        return response()->json($this->receiptPayload($company->fresh()));
    }

    /** Nicho da empresa: só muda nomes nas telas e as categorias padrão sugeridas — nada do que já foi cadastrado. */
    public function updateSegment(Request $request)
    {
        $data = $request->validate([
            'segment' => ['required', Rule::in(Company::SEGMENTS)],
        ]);

        $company = $request->user()->company;
        $company->update($data);

        return response()->json(['segment' => $company->segment]);
    }

    /** Regras do cashback (Pro): % por compra, teto de uso por pedido e validade dos créditos. */
    public function updateCashback(Request $request)
    {
        $data = $request->validate([
            'cashback_enabled' => ['required', 'boolean'],
            'cashback_purchase_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'cashback_review_percent' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'cashback_referral_percent' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'cashback_max_redeem_percent' => ['required', 'numeric', 'min:1', 'max:100'],
            'cashback_validity_months' => ['required', 'integer', 'min:1', 'max:36'],
        ]);

        // Desligar sempre pode (o saldo dos clientes fica guardado); ligar e mudar as regras é do Pro
        if ($data['cashback_enabled']) {
            abort_unless($this->isPro($request), 403, '"Cashback" é um recurso exclusivo do plano Pro. Assine para desbloquear.');
        }

        $setting = $request->user()->company->setting;
        $cashbackFields = ['cashback_enabled', 'cashback_purchase_percent', 'cashback_max_redeem_percent', 'cashback_validity_months'];
        $beforeCashback = $setting->only($cashbackFields);
        $setting->update($data);
        $cashbackChanges = StoreActivity::diff($beforeCashback, $setting->only($cashbackFields), $cashbackFields);
        if ($cashbackChanges) {
            StoreActivity::record($request, 'settings.cashback', null, $cashbackChanges);
        }

        return $setting;
    }

    /** Prévia do cashback retroativo: quem recebe e quanto, sem gravar nada. */
    public function cashbackRetroactivePreview(Request $request, CashbackRetroactive $retroactive)
    {
        $company = $request->user()->company;
        abort_unless(Cashback::isActive($company), 422, 'Ligue o cashback (plano Pro) antes de creditar os clientes atuais.');

        $data = $request->validate(['months' => ['required', 'integer', 'min:1', 'max:24']]);

        return response()->json([
            ...$retroactive->preview($company, (int) $data['months']),
            'queue' => $retroactive->queueStatus($company),
        ]);
    }

    /** Credita o cashback retroativo e, se pedido, enfileira os avisos pelo WhatsApp (um por minuto). */
    public function cashbackRetroactiveApply(Request $request, CashbackRetroactive $retroactive)
    {
        $company = $request->user()->company;
        abort_unless(Cashback::isActive($company), 422, 'Ligue o cashback (plano Pro) antes de creditar os clientes atuais.');

        $data = $request->validate([
            'months' => ['required', 'integer', 'min:1', 'max:24'],
            'notify' => ['sometimes', 'boolean'],
        ]);

        $result = $retroactive->apply($company, (int) $data['months'], (bool) ($data['notify'] ?? false));
        abort_if($result['customers_count'] === 0, 422, 'Nenhuma compra desse período ainda sem cashback.');

        return response()->json([...$result, 'queue' => $retroactive->queueStatus($company)]);
    }

    /** Andamento da fila de avisos de cashback. */
    public function cashbackNotificationsStatus(Request $request, CashbackRetroactive $retroactive)
    {
        return response()->json($retroactive->queueStatus($request->user()->company));
    }

    /** Prévia da imagem que vai junto do aviso de cashback (com valores de exemplo). */
    public function cashbackImagePreview(Request $request, CashbackImage $image)
    {
        $company = $request->user()->company;
        $jpeg = $image->render($company, 'Maria', 24.5, now()->addMonths(max(1, (int) $company->setting->cashback_validity_months)));
        abort_unless($jpeg, 503, 'O servidor não conseguiu gerar a imagem.');

        return response($jpeg, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }
}
