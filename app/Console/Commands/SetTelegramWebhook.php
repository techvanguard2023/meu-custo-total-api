<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramAlerts;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use Illuminate\Console\Command;

/**
 * Registra (ou tira, com --delete) o webhook do bot da plataforma no Telegram. Rodar uma vez no deploy, depois de
 * preencher PLATFORM_TELEGRAM_BOT_TOKEN, PLATFORM_TELEGRAM_BOT_USERNAME e TELEGRAM_WEBHOOK_SECRET.
 */
class SetTelegramWebhook extends Command
{
    protected $signature = 'telegram:set-webhook {--delete : Tira o webhook (o app volta a ler as atualizações quando a pessoa clica em "Já conectei")}';

    protected $description = 'Registra o webhook do bot da plataforma (avisos no Telegram)';

    public function handle(TelegramAlerts $alerts, TelegramClient $client): int
    {
        if (! $alerts->available()) {
            $this->error('Preencha PLATFORM_TELEGRAM_BOT_TOKEN e PLATFORM_TELEGRAM_BOT_USERNAME no .env.');

            return self::FAILURE;
        }

        try {
            if ($this->option('delete')) {
                $client->deleteWebhook($alerts->token());
                $this->info('Webhook removido.');

                return self::SUCCESS;
            }

            if (! $alerts->usesWebhook()) {
                $this->error('Preencha TELEGRAM_WEBHOOK_SECRET no .env (uma sequência aleatória, só letras, números, _ e -).');

                return self::FAILURE;
            }

            $url = rtrim((string) config('app.url'), '/').'/api/v1/telegram/webhook';
            $client->call($alerts->token(), 'setWebhook', [
                'url' => $url,
                'secret_token' => (string) config('services.telegram.webhook_secret'),
                'allowed_updates' => ['message'],
            ]);
            $this->info("Webhook registrado: {$url}");

            return self::SUCCESS;
        } catch (TelegramException $e) {
            $this->error("O Telegram recusou: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
