<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\Log;

/**
 * Manda uma mensagem de texto a um cliente pelo WhatsApp conectado da loja. Só envia quando tudo
 * permite — Pro, WhatsApp conectado e telefone preenchido; nos outros casos devolve o motivo e a
 * tela cai no jeito antigo (abrir o wa.me com a mensagem pronta, ou copiar o texto).
 */
class WhatsAppMessenger
{
    public function __construct(private WahaClient $waha) {}

    /**
     * Várias mensagens em sequência para o mesmo cliente (ex.: QR Code do Pix e depois o código sozinho).
     * Cada item: ['type' => 'text', 'text' => ...] ou ['type' => 'image', 'data' => base64, 'mimetype', 'filename', 'caption'].
     * Se uma imagem falhar, vai a legenda como texto e segue.
     *
     * @return array{sent: bool, reason: string|null}  reason: no_phone | not_connected | not_on_whatsapp | failed
     */
    public function deliverMessages(Company $company, ?string $phone, array $messages): array
    {
        $telegram = $this->telegram()->deliverMessages($company, $phone, $messages);

        return $this->withTelegram($this->whatsAppMessages($company, $phone, $messages), $telegram);
    }

    private function whatsAppMessages(Company $company, ?string $phone, array $messages): array
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return ['sent' => false, 'reason' => 'no_phone'];
        }
        if (! $company->isPro() || ! $company->whatsapp_session_name || ! $this->waha->isConfigured()) {
            return ['sent' => false, 'reason' => 'not_connected'];
        }

        try {
            $session = $this->waha->getSession($company->whatsapp_session_name);
            if (($session['status'] ?? null) !== 'WORKING') {
                return ['sent' => false, 'reason' => 'not_connected'];
            }
            $chatId = $this->waha->chatIdFor($company->whatsapp_session_name, $digits);
            if ($chatId === null) {
                return ['sent' => false, 'reason' => 'not_on_whatsapp'];
            }

            foreach ($messages as $message) {
                if (($message['type'] ?? '') === 'image') {
                    try {
                        $this->waha->sendImage($company->whatsapp_session_name, $chatId, base64_decode((string) $message['data']), (string) $message['mimetype'], (string) $message['filename'], $message['caption'] ?? null);
                    } catch (\Throwable $e) {
                        Log::warning("Imagem pelo WhatsApp não enviada, indo só a legenda (empresa {$company->id}): ".$e->getMessage());
                        if (! empty($message['caption'])) {
                            $this->waha->sendText($company->whatsapp_session_name, $chatId, (string) $message['caption']);
                        }
                    }
                } else {
                    $this->waha->sendText($company->whatsapp_session_name, $chatId, (string) $message['text']);
                }
            }

            return ['sent' => true, 'reason' => null];
        } catch (\Throwable $e) {
            Log::warning("Mensagens pelo WhatsApp não enviadas (empresa {$company->id}): ".$e->getMessage());

            return ['sent' => false, 'reason' => 'failed'];
        }
    }

    /**
     * @return array{sent: bool, reason: string|null, chat_id?: string}  reason: no_phone | not_connected | not_on_whatsapp | failed;
     *                                                                   chat_id: pra onde foi (com ou sem o 9º dígito)
     */
    public function deliver(Company $company, ?string $phone, string $message): array
    {
        $telegram = $this->telegram()->send($company, $phone, $message);

        return $this->withTelegram($this->whatsAppText($company, $phone, $message), $telegram);
    }

    /** Só pelo WhatsApp (ex.: o convite para o cliente ligar o Telegram). */
    public function deliverWhatsAppOnly(Company $company, ?string $phone, string $message): array
    {
        return $this->whatsAppText($company, $phone, $message);
    }

    private function whatsAppText(Company $company, ?string $phone, string $message): array
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        if ($digits === '') {
            return ['sent' => false, 'reason' => 'no_phone'];
        }

        if (! $company->isPro() || ! $company->whatsapp_session_name || ! $this->waha->isConfigured()) {
            return ['sent' => false, 'reason' => 'not_connected'];
        }

        try {
            $session = $this->waha->getSession($company->whatsapp_session_name);
            if (($session['status'] ?? null) !== 'WORKING') {
                return ['sent' => false, 'reason' => 'not_connected'];
            }

            $chatId = $this->waha->chatIdFor($company->whatsapp_session_name, $digits);
            if ($chatId === null) {
                return ['sent' => false, 'reason' => 'not_on_whatsapp'];
            }

            $this->waha->sendText($company->whatsapp_session_name, $chatId, $message);

            return ['sent' => true, 'reason' => null, 'chat_id' => $chatId];
        } catch (\Throwable $e) {
            Log::warning("Mensagem pelo WhatsApp não enviada (empresa {$company->id}): ".$e->getMessage());

            return ['sent' => false, 'reason' => 'failed'];
        }
    }

    /**
     * Imagem com o texto como legenda. Se a imagem não passar (WAHA sem suporte, arquivo recusado),
     * manda só o texto — o cliente recebe a mensagem de qualquer jeito.
     *
     * @return array{sent: bool, reason: string|null}
     */
    public function deliverImage(Company $company, ?string $phone, ?string $jpeg, string $caption): array
    {
        $telegram = $jpeg !== null
            ? $this->telegram()->sendImage($company, $phone, $jpeg, 'imagem.jpg', $caption)
            : $this->telegram()->send($company, $phone, $caption);

        return $this->withTelegram($this->whatsAppImage($company, $phone, $jpeg, $caption), $telegram);
    }

    private function whatsAppImage(Company $company, ?string $phone, ?string $jpeg, string $caption): array
    {
        if ($jpeg === null) {
            return $this->whatsAppText($company, $phone, $caption);
        }

        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return ['sent' => false, 'reason' => 'no_phone'];
        }
        if (! $company->isPro() || ! $company->whatsapp_session_name || ! $this->waha->isConfigured()) {
            return ['sent' => false, 'reason' => 'not_connected'];
        }

        try {
            $session = $this->waha->getSession($company->whatsapp_session_name);
            if (($session['status'] ?? null) !== 'WORKING') {
                return ['sent' => false, 'reason' => 'not_connected'];
            }

            $chatId = $this->waha->chatIdFor($company->whatsapp_session_name, $digits);
            if ($chatId === null) {
                return ['sent' => false, 'reason' => 'not_on_whatsapp'];
            }

            $this->waha->sendImage(
                $company->whatsapp_session_name,
                $chatId,
                $jpeg,
                'image/jpeg',
                'cashback.jpg',
                $caption
            );

            return ['sent' => true, 'reason' => null];
        } catch (\Throwable $e) {
            Log::warning("Imagem pelo WhatsApp não enviada, indo só o texto (empresa {$company->id}): ".$e->getMessage());

            return $this->whatsAppText($company, $phone, $caption);
        }
    }

    /**
     * Aviso pra própria loja: no número conectado ("mensagem para você") e no Telegram do dono, quando ligado
     * (Integrações → Avisos no Telegram). True se chegou por algum dos dois. Falha aqui nunca derruba quem chamou.
     */
    /**
     * O cliente ligou o Telegram ("Meus pedidos" ou convite da loja, ver TelegramCustomers): o aviso também vai
     * para lá, e conta como enviado mesmo com o WhatsApp da loja fora do ar.
     */
    private function withTelegram(array $result, bool $telegram): array
    {
        return $telegram && ! $result['sent'] ? ['sent' => true, 'reason' => null, 'via' => 'telegram'] : $result;
    }

    private function telegram(): \App\Services\Telegram\TelegramCustomers
    {
        return app(\App\Services\Telegram\TelegramCustomers::class);
    }

    public function notifyStore(Company $company, string $message): bool
    {
        $telegram = app(\App\Services\Telegram\TelegramAlerts::class)->send($company, $message);

        return $this->notifyStoreWhatsApp($company, $message) || $telegram;
    }

    private function notifyStoreWhatsApp(Company $company, string $message): bool
    {
        if (! $company->isPro() || ! $company->whatsapp_session_name || ! $this->waha->isConfigured()) {
            return false;
        }

        try {
            $session = $this->waha->getSession($company->whatsapp_session_name);
            $self = $session['me']['id'] ?? null;
            if (($session['status'] ?? null) !== 'WORKING' || ! $self) {
                return false;
            }

            $this->waha->sendText($company->whatsapp_session_name, $self, $message);

            return true;
        } catch (\Throwable $e) {
            Log::warning("Aviso pra loja não enviado (empresa {$company->id}): ".$e->getMessage());

            return false;
        }
    }
}
