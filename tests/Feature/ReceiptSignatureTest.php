<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Quote;
use App\Models\User;
use App\Services\PaymentReceipts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Assinatura do lojista no recibo: desenhada na tela ou enviada como imagem, e a chave de ligar/desligar. */
class ReceiptSignatureTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->company = Company::create(['name' => 'Doce Ateliê', 'slug' => 'doce-atelie', 'plan' => Company::PLAN_PRO, 'timezone' => 'America/Sao_Paulo']);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** Foto de papel: fundo branco com um rabisco escuro (ou só o papel, com $ink = false) */
    private function photo(bool $ink = true): string
    {
        $img = imagecreatetruecolor(400, 200);
        imagefill($img, 0, 0, imagecolorallocate($img, 250, 250, 245));
        if ($ink) {
            imagesetthickness($img, 4);
            imageline($img, 60, 120, 340, 80, imagecolorallocate($img, 20, 30, 90));
            imageline($img, 100, 60, 160, 150, imagecolorallocate($img, 20, 30, 90));
        }
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }

    /** Desenho da tela: PNG transparente com o traço preto */
    private function drawing(): string
    {
        $img = imagecreatetruecolor(600, 200);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagealphablending($img, true);
        imagesetthickness($img, 3);
        imageline($img, 50, 150, 550, 40, imagecolorallocate($img, 15, 23, 42));
        ob_start();
        imagepng($img);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private function sale(): Quote
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana Lima', 'phone' => '21988887777']);
        $quote = Quote::forceCreate([
            'company_id' => $this->company->id, 'customer_id' => $customer->id, 'name' => 'Topo de bolo', 'status' => Quote::STATUS_APPROVED,
            'quantity' => 1, 'final_price' => 90, 'subtotal_cost' => 30, 'material_cost' => 10, 'profit_amount' => 60,
            'print_time_minutes' => 0, 'material_weight_g' => 0, 'payment_method' => Quote::PAYMENT_PIX,
        ]);
        $quote->update(['amount_paid' => 90]);

        return $quote->fresh();
    }

    public function test_drawn_signature_goes_into_the_receipt_pdf(): void
    {
        $res = $this->as($this->owner)->postJson('/api/v1/settings/receipt/signature', ['drawing' => $this->drawing()])->assertOk()
            ->assertJsonPath('receipt_signature_enabled', true);
        $this->assertStringStartsWith('data:image/png;base64,', $res->json('receipt_signature'));

        $path = $this->company->fresh()->receipt_signature_path;
        Storage::disk('local')->assertExists($path);
        // Só o traço, cortado: bem mais estreito que a tela de 600px, com fundo transparente
        $png = imagecreatefromstring(Storage::disk('local')->get($path));
        $this->assertLessThan(600, imagesx($png));
        $this->assertSame(127, (imagecolorat($png, 0, 0) >> 24) & 0x7F);

        $data = app(PaymentReceipts::class)->data($this->sale());
        $this->assertStringStartsWith('data:image/png;base64,', $data['issuer']['signature']);
        $this->assertStringContainsString('class="signature-img"', view('pdf.receipt', $data)->render());
    }

    public function test_photo_signature_replaces_the_old_one_and_can_be_turned_off(): void
    {
        $this->as($this->owner)->postJson('/api/v1/settings/receipt/signature', ['drawing' => $this->drawing()])->assertOk();
        $first = $this->company->fresh()->receipt_signature_path;

        $this->as($this->owner)->post('/api/v1/settings/receipt/signature', [
            'image' => UploadedFile::fake()->createWithContent('assinatura.jpg', $this->photo()),
        ], ['Accept' => 'application/json'])->assertOk();
        $second = $this->company->fresh()->receipt_signature_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        // O papel virou transparente
        $png = imagecreatefromstring(Storage::disk('local')->get($second));
        $this->assertSame(127, (imagecolorat($png, 0, 0) >> 24) & 0x7F);

        // Desligada: some do recibo, mas continua guardada (e aparece na prévia); o resto dos dados não muda
        $this->company->update(['receipt_city' => 'Niterói']);
        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['receipt_signature_enabled' => false])->assertOk()
            ->assertJsonPath('receipt_signature_enabled', false)->assertJsonPath('receipt_city', 'Niterói');
        $this->assertNotNull($this->as($this->owner)->getJson('/api/v1/settings/receipt')->json('receipt_signature'));
        $data = app(PaymentReceipts::class)->data($this->sale());
        $this->assertNull($data['issuer']['signature']);
        $this->assertStringNotContainsString('class="signature-img"', view('pdf.receipt', $data)->render());

        $this->as($this->owner)->deleteJson('/api/v1/settings/receipt/signature')->assertOk()->assertJsonPath('receipt_signature', null);
        Storage::disk('local')->assertMissing($second);
    }

    public function test_signer_can_be_a_person(): void
    {
        $this->company->update(['receipt_tax_id' => '12345678000190']);
        $render = fn () => view('pdf.receipt', app(PaymentReceipts::class)->data($this->sale()))->render();

        // Padrão: a empresa assina (nome e CNPJ da loja)
        $html = $render();
        $this->assertStringContainsString('<strong>Doce Ateliê</strong>', $html);
        $this->assertStringContainsString('<span class="muted">CNPJ 12.345.678/0001-90</span>', $html);

        $this->as($this->owner)->putJson('/api/v1/settings/receipt', [
            'receipt_signer_type' => 'person', 'receipt_signer_name' => ' Juliana Souza ', 'receipt_signer_role' => 'Proprietária',
            'receipt_signer_tax_id' => '123.456.789-01',
        ])->assertOk()->assertJsonPath('receipt_signer_type', 'person')->assertJsonPath('receipt_signer_name', 'Juliana Souza')
            ->assertJsonPath('receipt_signer_tax_id', '12345678901')
            // O resto dos dados do recibo não muda
            ->assertJsonPath('receipt_tax_id', '12345678000190');

        $html = $render();
        $this->assertStringContainsString('<strong>Juliana Souza</strong>', $html);
        $this->assertStringContainsString('Proprietária · Doce Ateliê', $html);
        $this->assertStringContainsString('<span class="muted">CPF 123.456.789-01</span>', $html);
        $this->assertStringNotContainsString('<strong>Doce Ateliê</strong>', $html);

        // Pessoa sem nome não vale; CPF incompleto também não
        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['receipt_signer_name' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('receipt_signer_name');
        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['receipt_signer_tax_id' => '123'])
            ->assertStatus(422)->assertJsonValidationErrors('receipt_signer_tax_id');

        // Volta para a empresa (o nome da pessoa fica guardado)
        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['receipt_signer_type' => 'company'])->assertOk()
            ->assertJsonPath('receipt_signer_name', 'Juliana Souza');
        $this->assertStringContainsString('<strong>Doce Ateliê</strong>', $render());
    }

    public function test_refusals(): void
    {
        // Papel em branco: não tem assinatura
        $this->as($this->owner)->post('/api/v1/settings/receipt/signature', [
            'image' => UploadedFile::fake()->createWithContent('vazio.jpg', $this->photo(false)),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Não encontramos a assinatura'));

        $this->as($this->owner)->postJson('/api/v1/settings/receipt/signature', [])->assertStatus(422)->assertJsonValidationErrors('image');
        $this->as($this->owner)->postJson('/api/v1/settings/receipt/signature', ['drawing' => 'data:image/png;base64,bm9wZQ=='])->assertStatus(422);
        $this->as($this->owner)->post('/api/v1/settings/receipt/signature', [
            'image' => UploadedFile::fake()->create('assinatura.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('image');

        $sales = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES]);
        $this->as($sales)->postJson('/api/v1/settings/receipt/signature', ['drawing' => $this->drawing()])->assertForbidden();
        $this->as($sales)->deleteJson('/api/v1/settings/receipt/signature')->assertForbidden();
        $this->assertNull($this->company->fresh()->receipt_signature_path);
    }
}
