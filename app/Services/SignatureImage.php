<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Assinatura do recibo: deixa só o traço (fundo claro vira transparente, tanto da foto/scan quanto do desenho na
 * tela), corta as sobras em volta e reduz para um PNG leve, que vai dentro do PDF.
 */
class SignatureImage
{
    /** Tamanho máximo do PNG final (a assinatura sai com ~64px de altura no recibo; sobra para a nitidez) */
    private const MAX_WIDTH = 900;

    private const MAX_HEIGHT = 300;

    /** Até esse brilho o pixel é fundo (papel); abaixo de INK é traço cheio; no meio, meio transparente */
    private const PAPER = 215;

    private const INK = 120;

    /** @throws InvalidArgumentException com o motivo para o lojista */
    public static function normalize(string $bytes): string
    {
        if (! extension_loaded('gd')) {
            throw new InvalidArgumentException('O servidor não consegue processar imagens agora. Tente mais tarde.');
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            throw new InvalidArgumentException('Não conseguimos abrir essa imagem. Envie um PNG ou JPG.');
        }
        imagepalettetotruecolor($source);

        // Foto grande (celular): reduz antes de olhar pixel a pixel
        $w = imagesx($source);
        $h = imagesy($source);
        if ($w > 1600) {
            $scaled = imagescale($source, 1600, (int) max(1, round($h * 1600 / $w)));
            $source = $scaled;
            $w = imagesx($source);
            $h = imagesy($source);
        }

        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));

        [$minX, $minY, $maxX, $maxY] = [$w, $h, -1, -1];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($source, $x, $y);
                $alpha = ($c >> 24) & 0x7F; // 0 = opaco, 127 = transparente
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                // Transparente conta como papel branco (desenho da tela vem com fundo transparente)
                $t = $alpha / 127;
                $light = (0.299 * $r + 0.587 * $g + 0.114 * $b) * (1 - $t) + 255 * $t;
                if ($light >= self::PAPER) {
                    continue;
                }
                $strength = min(1, (self::PAPER - $light) / (self::PAPER - self::INK));
                if ($strength > 0.25) {
                    $minX = min($minX, $x);
                    $minY = min($minY, $y);
                    $maxX = max($maxX, $x);
                    $maxY = max($maxY, $y);
                }
                // Traço sempre escuro (caneta azul continua azul), com a transparência pela força
                $k = $light < 90 ? 1 : 90 / max(1, $light);
                imagesetpixel($out, $x, $y, imagecolorallocatealpha(
                    $out, (int) ($r * $k), (int) ($g * $k), (int) ($b * $k), (int) round(127 * (1 - $strength))
                ));
            }
        }

        if ($maxX < 0 || ($maxX - $minX) < 10 || ($maxY - $minY) < 4) {
            throw new InvalidArgumentException('Não encontramos a assinatura na imagem. Use caneta escura em papel branco, ou desenhe na tela.');
        }

        // Corta as sobras (com uma folga) e reduz
        $pad = 6;
        $cx = max(0, $minX - $pad);
        $cy = max(0, $minY - $pad);
        $cw = min($w, $maxX + $pad + 1) - $cx;
        $ch = min($h, $maxY + $pad + 1) - $cy;
        $scale = min(1, self::MAX_WIDTH / $cw, self::MAX_HEIGHT / $ch);
        $tw = (int) max(1, round($cw * $scale));
        $th = (int) max(1, round($ch * $scale));

        $final = imagecreatetruecolor($tw, $th);
        imagealphablending($final, false);
        imagesavealpha($final, true);
        imagefill($final, 0, 0, imagecolorallocatealpha($final, 255, 255, 255, 127));
        imagecopyresampled($final, $out, 0, 0, $cx, $cy, $tw, $th, $cw, $ch);

        ob_start();
        imagepng($final, null, 9);

        return (string) ob_get_clean();
    }
}
