<?php

namespace App\Services\Social;

use App\Models\Company;
use App\Models\Product;
use App\Models\SocialPost;
use App\Services\ImageOptimizer;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Mídia pronta para as redes. Imagens: JPEG (o único formato que a API do Instagram aceita), até 1440 px e dentro
 * das proporções do feed — de 4:5 (em pé) a 1,91:1 (deitada); fora disso, corta pelo centro. No carrossel todas as
 * fotos ficam no formato da primeira (o Instagram corta as outras para o formato dela). Vídeo do Reels: guardado
 * como veio (MP4 ou MOV); quem confere duração e codec é a Meta, e o erro dela volta para a tela.
 */
class SocialMedia
{
    /** altura / largura máximas e mínimas aceitas no feed */
    private const MAX_TALL = 1.25;   // 4:5

    private const MAX_WIDE = 1.91;   // 1,91:1

    public function __construct(private ImageOptimizer $optimizer, private StoryArt $art) {}

    public function fromUpload(Company $company, UploadedFile $file): string
    {
        return $this->store($company, (string) file_get_contents($file->getRealPath()));
    }

    /** Primeira foto do produto (a capa da galeria, ou a foto antiga do cadastro). */
    public function fromProduct(Company $company, Product $product): string
    {
        $path = $product->images()->orderBy('position')->value('path') ?: $product->image_path;
        if (! $path || ! Storage::disk('public')->exists($path)) {
            throw ValidationException::withMessages(['product_id' => 'Esse produto não tem foto. Envie uma imagem para o post.']);
        }

        return $this->store($company, (string) Storage::disk('public')->get($path));
    }

    /**
     * Carrossel com as imagens enviadas, na ordem. Devolve os caminhos.
     *
     * @param  UploadedFile[]  $files
     */
    public function carouselFromUploads(Company $company, array $files): array
    {
        return $this->carousel($company, array_map(fn (UploadedFile $f) => (string) file_get_contents($f->getRealPath()), $files));
    }

    /** Carrossel com as fotos do produto (a galeria na ordem; até 10). */
    public function carouselFromProduct(Company $company, Product $product): array
    {
        $paths = $product->images()->orderBy('position')->pluck('path')->all();
        if ($paths === [] && $product->image_path) {
            $paths = [$product->image_path];
        }
        $paths = array_values(array_filter($paths, fn ($p) => $p && Storage::disk('public')->exists($p)));
        if (count($paths) < SocialPost::CAROUSEL_MIN) {
            throw ValidationException::withMessages(['product_id' => 'O carrossel precisa de pelo menos 2 fotos, e esse produto tem '.count($paths).'. Cadastre mais fotos no produto ou envie as imagens.']);
        }

        return $this->carousel($company, array_map(fn ($p) => (string) Storage::disk('public')->get($p), array_slice($paths, 0, SocialPost::CAROUSEL_MAX)));
    }

    /** Vídeo do Reels, guardado como veio. */
    public function video(Company $company, UploadedFile $file): string
    {
        $ext = strtolower($file->getClientOriginalExtension()) === 'mov' || $file->getMimeType() === 'video/quicktime' ? 'mov' : 'mp4';
        $name = Str::uuid().'.'.$ext;
        Storage::disk('public')->putFileAs("social/{$company->id}", $file, $name);

        return "social/{$company->id}/{$name}";
    }

    /** Copia um arquivo de mídia (post em mais de uma rede: cada um com o seu, para excluir um não apagar o outro). */
    public function copy(Company $company, string $path): string
    {
        $new = "social/{$company->id}/".Str::uuid().'.'.(pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg');
        Storage::disk('public')->copy($path, $new);

        return $new;
    }

    /** Story com a arte automática do produto (1080x1920). */
    public function storyFromProduct(Company $company, Product $product, ?string $cta): string
    {
        $bytes = $this->art->product($company, $product, $cta);
        if (! $bytes) {
            throw ValidationException::withMessages(['product_id' => 'Não deu para gerar a arte agora. Envie uma imagem para o story.']);
        }

        return $this->put($company, $bytes);
    }

    /** Story com a imagem da loja, ajustada para 9:16. */
    public function storyFromUpload(Company $company, UploadedFile $file): string
    {
        $bytes = $this->art->fit((string) file_get_contents($file->getRealPath()));
        if (! $bytes) {
            throw ValidationException::withMessages(['image' => 'Não deu para ler essa imagem. Envie uma foto em JPG, PNG ou WebP.']);
        }

        return $this->put($company, $bytes);
    }

    private function put(Company $company, string $bytes): string
    {
        $path = "social/{$company->id}/".Str::uuid().'.jpg';
        Storage::disk('public')->put($path, $bytes);

        return $path;
    }

    public function delete(?array $paths): void
    {
        foreach ($paths ?? [] as $path) {
            if (is_string($path) && str_starts_with($path, 'social/')) {
                Storage::disk('public')->delete($path);
            }
        }
    }

    /** @param  string[]  $images  bytes de cada imagem, na ordem */
    private function carousel(Company $company, array $images): array
    {
        $ratio = null;
        $paths = [];
        try {
            foreach ($images as $bytes) {
                $paths[] = $this->store($company, $bytes, $ratio);
                if ($ratio === null) {
                    [$w, $h] = getimagesizefromstring((string) Storage::disk('public')->get(end($paths)));
                    $ratio = $h / max(1, $w);
                }
            }
        } catch (ValidationException $e) {
            $this->delete($paths);
            throw $e;
        }

        return $paths;
    }

    /** @param  float|null  $ratio  altura/largura exata (carrossel); null = só manter dentro do feed */
    private function store(Company $company, string $bytes, ?float $ratio = null): string
    {
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw ValidationException::withMessages(['image' => 'Não deu para ler essa imagem. Envie uma foto em JPG, PNG ou WebP.']);
        }
        $cropped = $this->cropToFeed($image, $ratio);

        ob_start();
        imagejpeg($cropped, null, 95);
        $optimized = $this->optimizer->optimize((string) ob_get_clean(), 'social');
        if (! $optimized) {
            throw ValidationException::withMessages(['image' => 'Não deu para preparar essa imagem. Tente outra foto.']);
        }

        return $this->put($company, $optimized['bytes']);
    }

    private function cropToFeed(GdImage $image, ?float $forced = null): GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $ratio = $h / max(1, $w);

        if ($forced !== null && abs($ratio - $forced) > 0.01) {
            // Formato exato (carrossel): corta o que sobra, na altura ou na largura
            $cropped = $ratio > $forced
                ? imagecrop($image, ['x' => 0, 'y' => (int) floor(($h - $w * $forced) / 2), 'width' => $w, 'height' => (int) floor($w * $forced)])
                : imagecrop($image, ['x' => (int) floor(($w - $h / $forced) / 2), 'y' => 0, 'width' => (int) floor($h / $forced), 'height' => $h]);
        } elseif ($forced !== null) {
            $cropped = $image;
        } elseif ($ratio > self::MAX_TALL) {
            $newH = (int) floor($w * self::MAX_TALL);
            $cropped = imagecrop($image, ['x' => 0, 'y' => (int) floor(($h - $newH) / 2), 'width' => $w, 'height' => $newH]);
        } elseif ($w / max(1, $h) > self::MAX_WIDE) {
            $newW = (int) floor($h * self::MAX_WIDE);
            $cropped = imagecrop($image, ['x' => (int) floor(($w - $newW) / 2), 'y' => 0, 'width' => $newW, 'height' => $h]);
        } else {
            $cropped = $image;
        }
        $cropped = $cropped ?: $image;

        // PNG com transparência: fundo branco (o JPEG não tem transparência; sem isso o fundo fica preto)
        $canvas = imagecreatetruecolor(imagesx($cropped), imagesy($cropped));
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $cropped, 0, 0, 0, 0, imagesx($cropped), imagesy($cropped));

        return $canvas;
    }
}
