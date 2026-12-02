<?php

namespace App\Services\Telegram;

/**
 * Os textos das ofertas são montados com a marcação do WhatsApp (*negrito*, _itálico_, ~riscado~, ```mono```).
 * No Telegram eles vão em HTML (parse_mode=HTML): escapa o texto e troca a marcação pelas tags.
 */
class TelegramFormat
{
    public static function fromWhatsApp(string $text): string
    {
        $html = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = preg_replace('/```(.+?)```/s', '<code>$1</code>', $html);

        // Marcador colado no texto (não no meio de uma palavra nem de um link), sem espaço logo depois de abrir
        // nem logo antes de fechar — o mesmo critério do WhatsApp
        foreach (['\*' => 'b', '_' => 'i', '~' => 's'] as $mark => $tag) {
            $html = preg_replace(
                "/(?<![\\w{$mark}\\/]){$mark}(?=\\S)([^\\n]*?\\S){$mark}(?![\\w{$mark}])/u",
                "<{$tag}>$1</{$tag}>",
                $html
            );
        }

        return $html;
    }

    /** Tamanho do texto que o Telegram conta (sem as tags e com as entidades já convertidas). */
    public static function visibleLength(string $html): int
    {
        return mb_strlen(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
