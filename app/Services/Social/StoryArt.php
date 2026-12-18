<?php

namespace App\Services\Social;

use App\Models\Company;
use App\Models\Product;
use App\Services\OfferPublisher;
use App\Services\WhatsAppCardImage;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Arte do story (1080x1920, JPEG) feita sozinha a partir do produto: a foto do produto na tela inteira, logo da loja,
 * e na frente nome, preço e uma chamada ("Encomende pelo link da bio"). Story publicado pela API não aceita link nem
 * figurinha, por isso a chamada vai escrita na arte.
 *
 * Tudo fica entre y=250 e y=1690: em cima e embaixo o Instagram põe o nome da conta e o campo de resposta.
 * Também monta o story de uma imagem enviada (fit()): a imagem inteira no meio, com ela mesma desfocada atrás.
 */
class StoryArt extends WhatsAppCardImage
{
    public const WIDTH = 1080;

    public const HEIGHT = 1920;

    public const DEFAULT_CTA = 'Encomende pelo link da bio';

    public function __construct(private OfferPublisher $publisher)
    {
        $this->width = self::WIDTH;
        $this->height = self::HEIGHT;
    }

    /** JPEG da arte; null quando o servidor não tem GD/FreeType. */
    public function product(Company $company, Product $product, ?string $cta = null): ?string
    {
        if (! self::isAvailable()) {
            return null;
        }
        $product->loadMissing('variations');

        // Foto do produto na tela inteira, escurecida em cima (logo) e embaixo (texto) para as letras brancas aparecerem
        $photo = $this->productPhoto($product);
        if ($photo) {
            $img = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
            imagealphablending($img, true);
            imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
            $this->cover($img, $photo, 0, 0, self::WIDTH, self::HEIGHT);
            $this->shade($img, 0, 620, 60, 127);
            $this->shade($img, 880, 1520, 127, 30);
            $this->shade($img, 1520, self::HEIGHT, 30, 30);
        } else {
            $img = $this->background($company);
        }
        $white = imagecolorallocate($img, 255, 255, 255);
        $soft = imagecolorallocatealpha($img, 255, 255, 255, 30);
        $shadow = imagecolorallocatealpha($img, 0, 0, 0, 70);
        [$r, $g, $b] = $this->hexToRgb($company->catalog_accent_color ?: self::DEFAULT_ACCENT);
        $accent = imagecolorallocate($img, $r, $g, $b);

        $this->logoAt($img, $company, 250);
        if (! $photo) {
            $this->centered($img, mb_strtoupper(mb_substr($product->name, 0, 1)), self::font('ExtraBold'), 320, 1000, $white);
        }

        // Texto na frente da foto, na parte de baixo: nome, preço e chamada, terminando acima do campo de resposta
        $font = self::font('Bold');
        $size = 62;
        $lines = $this->wrap($product->name, $font, $size, 940, 2);
        [$regular, $promo, $from] = $this->publisher->prices($company, $product);
        $cta = trim((string) $cta) !== '' ? trim((string) $cta) : self::DEFAULT_CTA;
        $height = count($lines) * 80 + ($regular > 0 ? ($promo !== null ? 40 : 0) + 160 : 0) + 60;
        $y = 1690 - $height;

        foreach ($lines as $line) {
            $y += 62;
            $this->centered($img, $line, $font, $size, $y + 4, $shadow, 4);
            $this->centered($img, $line, $font, $size, $y, $white);
            $y += 18;
        }
        $y += 20;

        $money = fn (float $v) => 'R$ '.number_format($v, 2, ',', '.');
        if ($regular > 0) {
            if ($promo !== null) {
                $old = 'De '.$money($regular);
                $this->centered($img, $old, self::font('Medium'), 34, $y + 18, $soft);
                $box = imagettfbbox(34, 0, self::font('Medium'), $old);
                $w = abs($box[2] - $box[0]);
                $x = intdiv(self::WIDTH - $w, 2);
                imagesetthickness($img, 3);
                imageline($img, $x, $y + 6, $x + $w, $y + 6, $soft);
                imagesetthickness($img, 1);
                $y += 40;
            }
            $price = ($from && $promo === null ? 'A partir de ' : '').$money($promo ?? $regular);
            $this->pillAt($img, $price, $y, $accent, $this->fitSize($price, self::font('ExtraBold'), 52, 820, 32), self::font('ExtraBold'), 110);
            $y += 160;
        }

        $ctaSize = $this->fitSize($cta, self::font('SemiBold'), 38, 940, 26);
        $this->centered($img, $cta, self::font('SemiBold'), $ctaSize, $y + 28, $shadow, 3);
        $this->centered($img, $cta, self::font('SemiBold'), $ctaSize, $y + 24, $white);

        return $this->toJpeg($img);
    }

    /** Faixa preta em degradê de $y0 a $y1: transparência $from (127 = nada) até $to (0 = preto). */
    private function shade(GdImage $img, int $y0, int $y1, int $from, int $to): void
    {
        $span = max(1, $y1 - $y0);
        for ($y = $y0; $y < $y1; $y++) {
            $t = ($y - $y0) / $span;
            $t = $t * $t * (3 - 2 * $t);
            imageline($img, 0, $y, self::WIDTH, $y, imagecolorallocatealpha($img, 0, 0, 0, (int) round($from + ($to - $from) * $t)));
        }
    }

    /** Imagem enviada pela loja em 9:16: já em pé = preenche a tela; senão, inteira no meio com o fundo desfocado. */
    public function fit(string $bytes): ?string
    {
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            return null;
        }
        $img = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        // PNG transparente: fundo branco (sem isso, o transparente vira preto no JPEG)
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        $w = imagesx($src);
        $h = imagesy($src);
        $ratio = $w / max(1, $h);

        if ($ratio >= 0.5 && $ratio <= 0.62) {
            $this->cover($img, $src, 0, 0, self::WIDTH, self::HEIGHT);

            return $this->toJpeg($img);
        }

        // Fundo: a própria imagem desfocada em duas escalas (pequena e média, para não ficar quadriculado), escurecida
        $tiny = imagecreatetruecolor(54, 96);
        $this->cover($tiny, $src, 0, 0, 54, 96);
        for ($i = 0; $i < 8; $i++) {
            imagefilter($tiny, IMG_FILTER_GAUSSIAN_BLUR);
        }
        $mid = imagecreatetruecolor(270, 480);
        imagecopyresampled($mid, $tiny, 0, 0, 0, 0, 270, 480, 54, 96);
        for ($i = 0; $i < 12; $i++) {
            imagefilter($mid, IMG_FILTER_GAUSSIAN_BLUR);
        }
        imagecopyresampled($img, $mid, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, 270, 480);
        imagefilledrectangle($img, 0, 0, self::WIDTH, self::HEIGHT, imagecolorallocatealpha($img, 0, 0, 0, 80));

        $scale = min(self::WIDTH / $w, 1440 / $h);
        $dw = (int) round($w * $scale);
        $dh = (int) round($h * $scale);
        imagecopyresampled($img, $src, intdiv(self::WIDTH - $dw, 2), intdiv(self::HEIGHT - $dh, 2), 0, 0, $dw, $dh, $w, $h);

        return $this->toJpeg($img);
    }

    private function background(Company $company): GdImage
    {
        $img = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagealphablending($img, true);
        [$r, $g, $b] = $this->hexToRgb($company->catalog_accent_color ?: self::DEFAULT_ACCENT);
        for ($y = 0; $y < self::HEIGHT; $y++) {
            $f = 1 - 0.5 * ($y / self::HEIGHT);
            imageline($img, 0, $y, self::WIDTH, $y, imagecolorallocate($img, (int) ($r * $f), (int) ($g * $f), (int) ($b * $f)));
        }
        $glow = imagecolorallocatealpha($img, 255, 255, 255, 112);
        imagefilledellipse($img, 980, 260, 620, 620, $glow);
        imagefilledellipse($img, 80, 1560, 560, 560, $glow);

        return $img;
    }

    /** Logo (ou o nome da loja) no topo, a partir de $y. Devolve onde termina. */
    private function logoAt(GdImage $img, Company $company, int $y): int
    {
        $white = imagecolorallocate($img, 255, 255, 255);
        $logo = null;
        if ($company->logo_path && Storage::disk('public')->exists($company->logo_path)) {
            $logo = @imagecreatefromstring(Storage::disk('public')->get($company->logo_path)) ?: null;
        }
        if (! $logo) {
            $name = mb_substr($company->name, 0, 28);
            $size = $this->fitSize($name, self::font('Bold'), 46, 900, 30);
            $this->centered($img, $name, self::font('Bold'), $size, $y + 60, $white);

            return $y + 80;
        }

        $scale = min(300 / imagesx($logo), 120 / imagesy($logo));
        $w = (int) (imagesx($logo) * $scale);
        $h = (int) (imagesy($logo) * $scale);
        $pad = 24;
        $x = intdiv(self::WIDTH - $w, 2);
        $this->roundedRect($img, $x - $pad, $y, $x + $w + $pad, $y + $h + 2 * $pad, 28, $white);
        imagecopyresampled($img, $logo, $x, $y + $pad, 0, 0, $w, $h, imagesx($logo), imagesy($logo));

        return $y + $h + 2 * $pad;
    }

    private function pillAt(GdImage $img, string $text, int $y, int $color, int $size, string $font, int $height): void
    {
        $box = imagettfbbox($size, 0, $font, $text);
        $w = min(self::WIDTH - 80, abs($box[2] - $box[0]) + 120);
        $x = intdiv(self::WIDTH - $w, 2);
        $this->roundedRect($img, $x, $y, $x + $w, $y + $height, intdiv($height, 2), imagecolorallocate($img, 255, 255, 255));
        // Centro vertical pelo desenho real das letras (topo = box[7], base = box[1], relativos à linha de base)
        $this->centered($img, $text, $font, $size, $y + intdiv($height - ($box[1] - $box[7]), 2) - $box[7], $color);
    }

    /** Copia $src preenchendo a área (corta pelo centro, sem distorcer). */
    private function cover(GdImage $dst, GdImage $src, int $x, int $y, int $w, int $h): void
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = max($w / $sw, $h / $sh);
        $cw = (int) round($w / $scale);
        $ch = (int) round($h / $scale);
        imagecopyresampled($dst, $src, $x, $y, intdiv($sw - $cw, 2), intdiv($sh - $ch, 2), $w, $h, $cw, $ch);
    }

    private function productPhoto(Product $product): ?GdImage
    {
        $path = $product->images()->orderBy('position')->value('path') ?: $product->image_path;
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return @imagecreatefromstring(Storage::disk('public')->get($path)) ?: null;
    }

    /** Quebra o texto em até $max linhas que caibam em $width; a última leva "…" se sobrar. */
    private function wrap(string $text, string $font, int $size, int $width, int $max): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $current = '';
        foreach ($words as $i => $word) {
            $try = $current === '' ? $word : "{$current} {$word}";
            $box = imagettfbbox($size, 0, $font, $try);
            if (abs($box[2] - $box[0]) <= $width || $current === '') {
                $current = $try;

                continue;
            }
            $lines[] = $current;
            $current = $word;
            if (count($lines) === $max - 1) {
                $current = implode(' ', array_slice($words, $i));
                break;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        $lines = array_slice($lines, 0, $max);
        $last = count($lines) - 1;
        if ($last >= 0) {
            while (mb_strlen($lines[$last]) > 1 && abs(($b = imagettfbbox($size, 0, $font, $lines[$last]))[2] - $b[0]) > $width) {
                $lines[$last] = rtrim(mb_substr($lines[$last], 0, -2)).'…';
            }
        }

        return $lines;
    }
}
