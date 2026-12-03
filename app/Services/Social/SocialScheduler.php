<?php

namespace App\Services\Social;

use App\Models\Company;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Postagem automática (social:schedule, a cada minuto). Nos dias e horários da agenda, o produto do catálogo (com
 * foto) que está há mais tempo sem sair nas redes entra na fila — no feed, no story ou nos dois, em cada rede
 * escolhida que estiver conectada e liberada. O social:publish publica no minuto seguinte.
 */
class SocialScheduler
{
    /** Atraso aceito para disparar um horário (agendador parado por alguns minutos não perde a postagem). */
    private const TOLERANCE_MINUTES = 30;

    public function __construct(private SocialMedia $media, private SocialCaptions $captions) {}

    public function forCompany(Company $company): SocialSchedule
    {
        return SocialSchedule::firstOrNew(['company_id' => $company->id], SocialSchedule::DEFAULTS);
    }

    /** Produtos na rodada, na ordem do rodízio: nunca postados primeiro, depois os postados há mais tempo. */
    public function eligibleProducts(Company $company, SocialSchedule $schedule): Collection
    {
        $lastPosted = DB::table('social_posts')->where('company_id', $company->id)->whereNotNull('product_id')
            ->groupBy('product_id')->pluck(DB::raw('MAX(created_at)'), 'product_id');

        return Product::where('company_id', $company->id)
            ->where('active', true)
            ->where('show_in_catalog', true)
            ->where(fn ($q) => $q->whereNotNull('image_path')->orWhereHas('images'))
            ->with(['variations', 'category.parent'])
            ->get()
            ->filter(fn (Product $p) => ! $schedule->only_in_stock || $p->made_to_order || $p->total_stock > 0)
            ->sortBy(fn (Product $p) => [isset($lastPosted[$p->id]) ? strtotime((string) $lastPosted[$p->id]) : 0, $p->id])
            ->values();
    }

    /** Horário da agenda que está valendo agora e ainda não foi disparado (ex: "2026-11-03 18:00"). */
    public function dueSlot(SocialSchedule $schedule, Carbon $now): ?string
    {
        if (! in_array($now->dayOfWeekIso, $schedule->days ?? [], true)) {
            return null;
        }
        $slot = collect($schedule->times ?? [])
            ->map(fn (string $time) => $now->copy()->setTimeFromTimeString($time))
            ->filter(fn (Carbon $at) => $at->lte($now) && $at->diffInMinutes($now) <= self::TOLERANCE_MINUTES)
            ->sort()
            ->last();
        $key = $slot?->format('Y-m-d H:i');

        return $key && $key !== $schedule->last_slot ? $key : null;
    }

    public function nextRun(SocialSchedule $schedule, Carbon $now): ?Carbon
    {
        if (! $schedule->enabled || empty($schedule->days) || empty($schedule->times)) {
            return null;
        }
        for ($i = 0; $i <= 7; $i++) {
            $day = $now->copy()->startOfDay()->addDays($i);
            if (! in_array($day->dayOfWeekIso, $schedule->days, true)) {
                continue;
            }
            $next = collect($schedule->times)
                ->map(fn (string $time) => $day->copy()->setTimeFromTimeString($time))
                ->filter(fn (Carbon $at) => $at->gt($now) && $at->format('Y-m-d H:i') !== $schedule->last_slot)
                ->sort()
                ->first();
            if ($next) {
                return $next;
            }
        }

        return null;
    }

    /** Redes da agenda que dá para usar agora: conectadas, ativas e liberadas pela plataforma. */
    public function readyNetworks(Company $company, SocialSchedule $schedule): array
    {
        $accounts = SocialAccount::where('company_id', $company->id)->get()->keyBy('network');

        return collect($schedule->networks ?? [])
            ->filter(fn (string $network) => $accounts->get($network)?->isActive() && PlatformSetting::socialVisible($network, $schedule->editor))
            ->values()
            ->all();
    }

    /** Roda a agenda da loja agora, se for a hora. Devolve quantos posts entraram na fila. */
    public function run(Company $company, ?Carbon $now = null): int
    {
        $schedule = SocialSchedule::with('editor')->where('company_id', $company->id)->where('enabled', true)->first();
        if (! $schedule || ! $company->isPro()) {
            return 0;
        }
        $now ??= now($company->timezone ?: 'America/Sao_Paulo');
        $slot = $this->dueSlot($schedule, $now);
        if (! $slot) {
            return 0;
        }

        // Marca o horário antes de criar os posts: daqui em diante ele não é tentado de novo (nada sai em dobro)
        $schedule->update(['last_slot' => $slot]);

        $networks = $this->readyNetworks($company, $schedule);
        $product = $this->eligibleProducts($company, $schedule)->first();
        if ($networks === [] || ! $product) {
            Log::info("Redes sociais: horário {$slot} da empresa {$company->id} sem ".($networks === [] ? 'rede conectada' : 'produto na rodada').'.');

            return 0;
        }

        $created = 0;
        foreach ($schedule->postTypes() as $type) {
            try {
                $story = $type === SocialPost::TYPE_STORY;
                $path = $story ? $this->media->storyFromProduct($company, $product, null) : $this->media->fromProduct($company, $product);
                $caption = $story ? null : $this->captions->forAuto($company, $product, $schedule->ai_caption);
            } catch (Throwable $e) {
                Log::warning("Redes sociais: postagem automática da empresa {$company->id} (produto {$product->id}) falhou: {$e->getMessage()}");

                continue;
            }

            foreach ($networks as $i => $network) {
                SocialPost::create([
                    'company_id' => $company->id,
                    'network' => $network,
                    'type' => $type,
                    'caption' => $caption,
                    // Cada rede com o seu arquivo (excluir um post não apaga a imagem do outro)
                    'media' => [$i === 0 ? $path : $this->copy($company, $path)],
                    'product_id' => $product->id,
                    'origin' => SocialPost::ORIGIN_AUTO,
                    'scheduled_at' => now(),
                    'status' => SocialPost::STATUS_SCHEDULED,
                    'created_by' => $schedule->updated_by,
                ]);
                $created++;
            }
        }

        return $created;
    }

    public function copy(Company $company, string $path): string
    {
        return $this->media->copy($company, $path);
    }
}
