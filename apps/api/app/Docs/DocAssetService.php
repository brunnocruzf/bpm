<?php

namespace App\Docs;

use App\Models\DocAsset;
use App\Models\User;
use App\Runtime\VirusScanner;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Tenancy\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Imagens da Base de conhecimento (servidas sem login): só PNG e JPEG, validados pelo conteúdo (assinatura e decodificação),
 * até 2 MB, sem SVG. A imagem é RECODIFICADA (GD), o que remove metadados e qualquer conteúdo anexado; o nome é gerado aqui.
 */
class DocAssetService
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    private const MAX_SIDE = 8000;

    public function __construct(private readonly VirusScanner $scanner) {}

    public function upload(UploadedFile $file, User $by): DocAsset
    {
        if (! $file->isValid()) {
            throw ApiProblem::validation(['file' => ['Falha no envio do arquivo.']]);
        }
        $asset = $this->store((string) $file->getRealPath(), $file->getClientOriginalExtension(), $file->getSize() ?: 0, null, $by);
        AuditLogger::record('docs.asset_uploaded', 'doc_asset', $asset->id, ['size' => $asset->size, 'type' => $asset->content_type, 'width' => $asset->width, 'height' => $asset->height], null, $by);

        return $asset;
    }

    /** Importação do repositório: idempotente pelo nome do arquivo de origem. */
    public function importFile(string $path, string $source): DocAsset
    {
        $existing = DocAsset::where('source', $source)->first();
        if ($existing) {
            return $existing;
        }

        return $this->store($path, pathinfo($source, PATHINFO_EXTENSION), (int) filesize($path), $source, null);
    }

    private function store(string $path, string $extension, int $size, ?string $source, ?User $by): DocAsset
    {
        $ext = strtolower($extension);
        $head = (string) file_get_contents($path, false, null, 0, 512);
        if ($ext === 'svg' || stripos($head, '<svg') !== false || stripos($head, '<?xml') !== false) {
            throw ApiProblem::validation(['file' => ['SVG não é aceito: pode conter código. Envie PNG ou JPEG.']]);
        }
        if ($size > self::MAX_BYTES) {
            throw ApiProblem::validation(['file' => ['A imagem passa de 2 MB.']]);
        }
        $info = @getimagesize($path);
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) || ! function_exists('imagecreatefromstring')) {
            throw ApiProblem::validation(['file' => [$info && ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) ? 'Envie uma imagem PNG ou JPEG.' : 'O arquivo não é uma imagem PNG ou JPEG válida.']]);
        }
        [$w, $h] = [$info[0], $info[1]];
        if ($w < 1 || $h < 1 || $w > self::MAX_SIDE || $h > self::MAX_SIDE) {
            throw ApiProblem::validation(['file' => ['A imagem tem dimensões fora do permitido (até '.self::MAX_SIDE.' px de lado).']]);
        }
        $av = $this->scanner->scan($path);
        if ($av === 'infected') {
            throw ApiProblem::validation(['file' => ['Arquivo recusado pelo antivírus.']]);
        }
        if ($av === 'not_scanned' && config('bpm.attachments.scan_policy', 'optional') !== 'optional') {
            $av = 'pending';
        }
        $isPng = $info[2] === IMAGETYPE_PNG;
        $bytes = $this->reencode((string) file_get_contents($path), $isPng);
        $disk = (string) config('bpm.attachments.disk');
        $key = TenantStorage::prefix().'docs/assets/'.Str::uuid().($isPng ? '.png' : '.jpg');
        Storage::disk($disk)->put($key, $bytes);

        return DocAsset::create([
            'disk' => $disk, 'object_key' => $key, 'content_type' => $isPng ? 'image/png' : 'image/jpeg', 'size' => strlen($bytes), 'width' => $w, 'height' => $h,
            'sha256' => hash('sha256', $bytes), 'source' => $source, 'av_status' => $av, 'created_by' => $by?->id, 'created_at' => now('UTC'),
        ]);
    }

    private function reencode(string $raw, bool $png): string
    {
        $image = @imagecreatefromstring($raw);
        if ($image === false) {
            throw ApiProblem::validation(['file' => ['O arquivo não é uma imagem PNG ou JPEG válida.']]);
        }
        ob_start();
        if ($png) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagepng($image, null, 6);
        } else {
            imagejpeg($image, null, 90);
        }
        $out = (string) ob_get_clean();

        return $out;
    }

    public function contents(DocAsset $asset): ?string
    {
        return Storage::disk($asset->disk)->get(TenantStorage::guard($asset->object_key));
    }
}
