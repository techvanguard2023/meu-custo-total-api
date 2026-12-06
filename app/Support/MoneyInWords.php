<?php

namespace App\Support;

/**
 * Valor em reais por extenso, para o recibo: 1234.5 → "mil, duzentos e trinta e quatro reais e cinquenta centavos".
 */
class MoneyInWords
{
    private const UNITS = ['', 'um', 'dois', 'três', 'quatro', 'cinco', 'seis', 'sete', 'oito', 'nove', 'dez',
        'onze', 'doze', 'treze', 'quatorze', 'quinze', 'dezesseis', 'dezessete', 'dezoito', 'dezenove'];

    private const TENS = ['', '', 'vinte', 'trinta', 'quarenta', 'cinquenta', 'sessenta', 'setenta', 'oitenta', 'noventa'];

    private const HUNDREDS = ['', 'cento', 'duzentos', 'trezentos', 'quatrocentos', 'quinhentos', 'seiscentos',
        'setecentos', 'oitocentos', 'novecentos'];

    /** [singular, plural] de cada grupo de três dígitos, do menor para o maior */
    private const SCALES = [['', ''], ['mil', 'mil'], ['milhão', 'milhões'], ['bilhão', 'bilhões']];

    public static function brl(float $value): string
    {
        $cents = (int) round(abs($value) * 100);
        $reais = intdiv($cents, 100);
        $cents %= 100;

        $parts = [];
        if ($reais > 0) {
            // "um milhão de reais", "dois milhões de reais" (nada depois dos milhões)
            $de = $reais >= 1_000_000 && $reais % 1_000_000 === 0 ? ' de' : '';
            $parts[] = self::integer($reais).$de.($reais === 1 ? ' real' : ' reais');
        }
        if ($cents > 0) {
            $parts[] = self::integer($cents).($cents === 1 ? ' centavo' : ' centavos');
        }

        return $parts ? implode(' e ', $parts) : 'zero real';
    }

    public static function integer(int $n): string
    {
        if ($n === 0) {
            return 'zero';
        }

        $groups = [];
        for ($i = 0; $n > 0; $i++) {
            $group = $n % 1000;
            $n = intdiv($n, 1000);
            if ($group === 0) {
                continue;
            }
            $scale = self::SCALES[min($i, 3)];
            $text = $i === 1 && $group === 1
                ? 'mil'
                : self::hundreds($group).($scale[0] !== '' ? ' '.($group === 1 ? $scale[0] : $scale[1]) : '');
            array_unshift($groups, ['text' => $text, 'value' => $group]);
        }

        $out = '';
        foreach ($groups as $k => $g) {
            if ($k === 0) {
                $out = $g['text'];
                continue;
            }
            // "e" antes do último grupo quando ele é menor que 100 ou uma centena redonda: "mil e vinte", "mil e trezentos"
            $last = $k === count($groups) - 1;
            $out .= ($last && ($g['value'] < 100 || $g['value'] % 100 === 0) ? ' e ' : ', ').$g['text'];
        }

        return $out;
    }

    private static function hundreds(int $n): string
    {
        if ($n === 100) {
            return 'cem';
        }
        $parts = [];
        if ($h = intdiv($n, 100)) {
            $parts[] = self::HUNDREDS[$h];
        }
        $rest = $n % 100;
        if ($rest > 0) {
            $parts[] = $rest < 20
                ? self::UNITS[$rest]
                : self::TENS[intdiv($rest, 10)].($rest % 10 ? ' e '.self::UNITS[$rest % 10] : '');
        }

        return implode(' e ', $parts);
    }
}
