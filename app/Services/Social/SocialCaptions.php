<?php

namespace App\Services\Social;

use App\Models\Company;
use App\Models\Product;
use App\Services\OfferPublisher;
use App\Services\OfferTextAi;
use Illuminate\Support\Str;

/** Legendas dos posts de produto: modelo pronto (nome, descrição, preço e link) ou escrita pela IA das ofertas. */
class SocialCaptions
{
    public function __construct(private OfferPublisher $publisher, private OfferTextAi $ai) {}

    public function template(Company $company, Product $product): string
    {
        [$regular, $promo, $from] = $this->publisher->prices($company, $product);
        $money = fn (float $v) => 'R$ '.number_format($v, 2, ',', '.');
        $price = $promo !== null
            ? "De {$money($regular)} por {$money($promo)}"
            : (($from ? 'A partir de ' : '').$money($regular));
        $description = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $product->description))), 280);

        return trim(implode("\n\n", array_filter([
            "✨ {$product->name}",
            $description,
            $regular > 0 ? "💰 {$price}" : null,
            '🛒 Encomende pelo catálogo: '.$this->publisher->productUrl($company, $product),
        ])));
    }

    /** Pela IA; erro da IA = ValidationException com a frase para a tela. */
    public function ai(Company $company, Product $product, ?string $instructions = null): string
    {
        // O fluxo da IA corta as instruções em 300 caracteres
        $instructions = Str::limit(trim('Legenda para o Instagram: sem asteriscos de negrito, com 3 a 6 hashtags no fim. '.($instructions ?? '')), 300, '');

        return $this->fromWhatsApp($this->ai->generate($company, $product, $instructions));
    }

    /** IA ligada na postagem automática: se ela falhar, vai o modelo (o horário não se perde). */
    public function forAuto(Company $company, Product $product, bool $useAi): string
    {
        if ($useAi && $this->ai->isConfigured()) {
            try {
                return $this->ai($company, $product);
            } catch (\Throwable) {
                // cai no modelo
            }
        }

        return $this->template($company, $product);
    }

    /** O texto da IA das ofertas vem no jeito do WhatsApp (*negrito*, _itálico_): no Instagram isso aparece cru. */
    private function fromWhatsApp(string $text): string
    {
        return preg_replace(['/\*([^*\n]+)\*/u', '/(?<![\w])_([^_\n]+)_(?![\w])/u', '/~([^~\n]+)~/u'], '$1', $text) ?? $text;
    }
}
