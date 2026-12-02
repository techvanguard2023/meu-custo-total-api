<?php

namespace App\Services\Telegram;

use App\Models\Company;
use App\Models\OfferSeries;
use App\Models\TelegramChat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Bot do Telegram da loja (Integrações → Telegram): a loja cria o bot no @BotFather e cola a chave aqui.
 *
 * Os grupos e canais vêm das atualizações do próprio bot (getUpdates): quando a loja adiciona o bot como
 * administrador, o Telegram avisa (my_chat_member) e o grupo aparece pra escolher. O Telegram guarda essas
 * atualizações por 24h — pra um canal público mais antigo, dá pra informar o @ dele (lookup).
 */
class TelegramBot
{
    public const ALLOWED_UPDATES = ['my_chat_member', 'message', 'channel_post'];

    public function __construct(private TelegramClient $client) {}

    public function token(Company $company): ?string
    {
        return $company->telegram_bot_token ?: null;
    }

    /** Pronto pra postar: Pro e com o bot conectado. */
    public function connected(Company $company): bool
    {
        return $company->isPro() && $this->token($company) !== null;
    }

    public function connect(Company $company, string $token): Company
    {
        $token = trim($token);
        if (! preg_match(TelegramClient::TOKEN_PATTERN, $token)) {
            throw ValidationException::withMessages(['token' => 'Essa não parece a chave do bot. Copie a mensagem do @BotFather que começa com números, dois-pontos e letras (ex: 123456789:AAH…).']);
        }

        try {
            $me = $this->client->getMe($token);
            // Sem webhook, as atualizações (grupos em que o bot entrou) ficam pra gente ler
            $this->client->deleteWebhook($token);
        } catch (TelegramException $e) {
            throw ValidationException::withMessages(['token' => $e->unauthorized()
                ? 'O Telegram não reconheceu essa chave. Confira se copiou inteira ou gere outra no @BotFather (/token).'
                : 'Não foi possível falar com o Telegram agora. Tente de novo em alguns minutos.']);
        }

        abort_unless($me['is_bot'] ?? false, 422, 'Essa chave não é de um bot.');

        // Cada bot atende uma loja só: as atualizações (grupos em que entrou) só podem ser lidas por uma
        $taken = Company::where('telegram_bot_id', $me['id'])->where('id', '!=', $company->id)->exists();
        if ($taken) {
            throw ValidationException::withMessages(['token' => 'Esse bot já está conectado a outra loja. Crie um bot só para esta loja no @BotFather.']);
        }

        DB::transaction(function () use ($company, $me, $token) {
            // Trocou de bot: os grupos do anterior não valem (o novo não está neles)
            if ($company->telegram_bot_id && (int) $company->telegram_bot_id !== (int) $me['id']) {
                TelegramChat::where('company_id', $company->id)->delete();
            }

            $company->forceFill([
                'telegram_bot_token' => $token,
                'telegram_bot_id' => $me['id'],
                'telegram_bot_username' => $me['username'] ?? null,
                'telegram_bot_name' => $me['first_name'] ?? null,
                'telegram_updates_offset' => null,
                // Atendimento (fase 5): chave nova ou desconectado = desligado (o webhook é do bot antigo)
                'telegram_bot_attendance' => false,
                'telegram_webhook_secret' => null,
            ])->save();
        });

        return $company->fresh();
    }

    /** Desconecta: as séries do Telegram ficam pausadas até conectar de novo (os grupos continuam no Telegram). */
    public function disconnect(Company $company): void
    {
        // Com o atendimento ligado, o bot entrega as mensagens no nosso webhook: tira antes de esquecer a chave
        if ($company->telegram_bot_attendance && $company->telegram_bot_token) {
            try {
                $this->client->deleteWebhook($company->telegram_bot_token);
            } catch (TelegramException) {
                // a chave pode já não valer
            }
        }

        DB::transaction(function () use ($company) {
            TelegramChat::where('company_id', $company->id)->delete();
            OfferSeries::where('company_id', $company->id)->where('platform', OfferSeries::PLATFORM_TELEGRAM)->update(['active' => false]);
            $company->forceFill([
                'telegram_bot_token' => null,
                'telegram_bot_id' => null,
                'telegram_bot_username' => null,
                'telegram_bot_name' => null,
                'telegram_updates_offset' => null,
                // Atendimento (fase 5): chave nova ou desconectado = desligado (o webhook é do bot antigo)
                'telegram_bot_attendance' => false,
                'telegram_webhook_secret' => null,
            ])->save();
        });
    }

    /** Lê as atualizações novas do bot e devolve os grupos/canais conhecidos (os mais recentes primeiro). */
    public function syncChats(Company $company): Collection
    {
        $token = $this->requireToken($company);

        // Atendimento ligado: as atualizações chegam pelo webhook (handleUpdate) — getUpdates não funciona junto
        if ($company->telegram_bot_attendance) {
            return TelegramChat::where('company_id', $company->id)->whereIn('bot_status', ['administrator', 'member', 'restricted'])->latest('updated_at')->get();
        }

        try {
            $updates = $this->fetchUpdates($token, $company->telegram_updates_offset);
        } catch (TelegramException $e) {
            throw $this->friendly($e);
        }

        $offset = $company->telegram_updates_offset;
        foreach ($updates as $update) {
            $offset = max((int) $offset, (int) $update['update_id'] + 1);
            try {
                $this->process($company, $token, $update);
            } catch (\Throwable $e) {
                Log::info("Telegram: atualização {$update['update_id']} ignorada (empresa {$company->id}): {$e->getMessage()}");
            }
        }
        if ($offset !== $company->telegram_updates_offset) {
            $company->forceFill(['telegram_updates_offset' => $offset])->save();
        }

        return TelegramChat::where('company_id', $company->id)->whereIn('bot_status', ['administrator', 'member', 'restricted'])->latest('updated_at')->get();
    }

    /** Canal ou grupo público pelo @ (ou t.me/…): confere se o bot é administrador e guarda. */
    public function lookup(Company $company, string $input): TelegramChat
    {
        $token = $this->requireToken($company);
        $username = preg_replace('~^(https?://)?(t(elegram)?\.me/)?@?~i', '', trim($input));
        $username = explode('/', $username)[0];
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $username)) {
            throw ValidationException::withMessages(['username' => 'Informe o @ do canal ou grupo público (ex: @ofertasdaloja) ou o link t.me/….']);
        }

        try {
            $chat = $this->client->getChat($token, '@'.$username);
        } catch (TelegramException $e) {
            throw ValidationException::withMessages(['username' => $e->getCode() === 400
                ? 'Não achei esse canal ou grupo. Confira o @ e se ele é público — se for privado, adicione o bot como administrador e clique em "Procurar".'
                : 'Não foi possível falar com o Telegram agora.']);
        }

        return $this->refresh($company, $token, $chat);
    }

    /** Confere de novo se o bot ainda pode postar no grupo/canal (na hora de usar). */
    public function refreshChat(Company $company, TelegramChat $chat): TelegramChat
    {
        $token = $this->requireToken($company);
        try {
            return $this->refresh($company, $token, $this->client->getChat($token, $chat->chat_id));
        } catch (TelegramException $e) {
            if (in_array($e->getCode(), [400, 403], true)) {
                $chat->update(['bot_status' => 'left', 'can_post' => false]);

                return $chat;
            }
            throw $this->friendly($e);
        }
    }

    /** Link pra divulgar: o público (t.me/usuario) ou um convite gerado pelo bot (precisa poder convidar). */
    public function inviteLink(Company $company, TelegramChat $chat): ?string
    {
        if ($chat->username) {
            return "https://t.me/{$chat->username}";
        }

        try {
            return $this->client->exportChatInviteLink($this->requireToken($company), $chat->chat_id);
        } catch (TelegramException) {
            return null;
        }
    }

    /** Atualização que chegou pelo webhook (atendimento ligado): grupos e canais, como na leitura sob demanda. */
    public function handleUpdate(Company $company, array $update): void
    {
        $token = $this->token($company);
        if (! $token) {
            return;
        }
        try {
            $this->process($company, $token, $update);
        } catch (\Throwable $e) {
            Log::info('Telegram: atualização '.($update['update_id'] ?? '?')." ignorada (empresa {$company->id}): {$e->getMessage()}");
        }
    }

    private function fetchUpdates(string $token, ?int $offset): array
    {
        try {
            return $this->client->getUpdates($token, $offset, self::ALLOWED_UPDATES);
        } catch (TelegramException $e) {
            // 409: alguém ligou um webhook neste bot — desliga e tenta de novo
            if ($e->getCode() !== 409) {
                throw $e;
            }
            $this->client->deleteWebhook($token);

            return $this->client->getUpdates($token, $offset, self::ALLOWED_UPDATES);
        }
    }

    private function process(Company $company, string $token, array $update): void
    {
        // Entrou, saiu ou mudou de permissão num grupo/canal
        if (isset($update['my_chat_member'])) {
            $member = $update['my_chat_member']['new_chat_member'] ?? [];
            $this->store($company, $update['my_chat_member']['chat'], $member);

            return;
        }

        $message = $update['message'] ?? $update['channel_post'] ?? null;
        if (! $message || ($message['chat']['type'] ?? 'private') === 'private') {
            return;
        }

        // Grupo virou supergrupo: o id muda (as ofertas já marcadas seguem pro id novo)
        if (isset($message['migrate_to_chat_id'])) {
            $old = (int) $message['chat']['id'];
            $new = (int) $message['migrate_to_chat_id'];
            TelegramChat::where('company_id', $company->id)->where('chat_id', $old)->update(['chat_id' => $new, 'type' => 'supergroup']);
            OfferSeries::where('company_id', $company->id)->where('platform', OfferSeries::PLATFORM_TELEGRAM)->where('channel_jid', (string) $old)->update(['channel_jid' => (string) $new]);

            return;
        }

        // Mensagem num grupo que ainda não conhecemos: pergunta qual é a situação do bot lá
        $known = TelegramChat::where('company_id', $company->id)->where('chat_id', (int) $message['chat']['id'])->exists();
        if (! $known && $company->telegram_bot_id) {
            $this->store($company, $message['chat'], $this->client->getChatMember($token, $message['chat']['id'], (int) $company->telegram_bot_id));
        }
    }

    private function refresh(Company $company, string $token, array $chat): TelegramChat
    {
        abort_unless(in_array($chat['type'] ?? '', ['group', 'supergroup', 'channel'], true), 422, 'Só dá para usar grupos e canais.');
        $member = $company->telegram_bot_id
            ? $this->client->getChatMember($token, $chat['id'], (int) $company->telegram_bot_id)
            : ['status' => 'left'];

        return $this->store($company, $chat, $member);
    }

    private function store(Company $company, array $chat, array $member): TelegramChat
    {
        $type = (string) ($chat['type'] ?? 'group');
        $status = (string) ($member['status'] ?? 'member');
        $canPost = $type === TelegramChat::TYPE_CHANNEL
            // Canal: só administrador com "Publicar mensagens"
            ? $status === 'administrator' && ($member['can_post_messages'] ?? false)
            // Grupo: membro já escreve (a não ser que esteja restrito)
            : in_array($status, ['administrator', 'member'], true) || ($status === 'restricted' && ($member['can_send_messages'] ?? false));

        return TelegramChat::updateOrCreate(
            ['company_id' => $company->id, 'chat_id' => (int) $chat['id']],
            [
                'type' => $type,
                'title' => $chat['title'] ?? null,
                'username' => $chat['username'] ?? null,
                'bot_status' => $status,
                'can_post' => (bool) $canPost,
            ]
        );
    }

    private function requireToken(Company $company): string
    {
        $token = $this->token($company);
        if (! $token) {
            throw ValidationException::withMessages(['telegram' => 'Conecte o bot do Telegram da loja em Integrações.']);
        }

        return $token;
    }

    private function friendly(TelegramException $e): ValidationException
    {
        return ValidationException::withMessages(['telegram' => $e->unauthorized()
            ? 'A chave do bot deixou de valer (foi trocada no @BotFather?). Conecte o bot de novo em Integrações.'
            : 'Não foi possível falar com o Telegram agora. Tente de novo em alguns minutos.']);
    }
}
