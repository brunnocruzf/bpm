<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\VersionDiff;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Reports\NativeReportRenderer;
use App\Reports\ReportDocument;
use App\Reports\ReportService;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M03: o que muda de uma versão para outra (por padrão, do rascunho para a última publicada), na tela e em PDF. */
class VersionDiffController extends ApiController
{
    private const KIND_LABELS = [
        'added' => 'Adicionada', 'removed' => 'Removida', 'changed' => 'Alterada', 'route_changed' => 'Rota alterada',
        'field_added' => 'Campo novo', 'field_removed' => 'Campo removido', 'field_required' => 'Passou a ser obrigatório', 'text_changed' => 'Texto alterado',
    ];

    private const SECTION_LABELS = ['stages' => 'Etapas', 'forms' => 'Formulários', 'notifications' => 'Notificações'];

    public function __construct(private readonly VersionDiff $diff) {}

    /** Leitura: mesmo acesso de `show` (canReadDefinitions). */
    public function show(Request $request, string $key, string $v): JsonResponse
    {
        [$catalog, $to, $against] = $this->resolve($request, $key, $v);

        return response()->json($this->diff->compare($to, $against));
    }

    public function pdf(Request $request, string $key, string $v, ReportService $reports, NativeReportRenderer $renderer): Response
    {
        [$catalog, $to, $against] = $this->resolve($request, $key, $v);
        $result = $this->diff->compare($to, $against);

        $doc = new ReportDocument('Mudanças da versão '.$to->version, 'mudancas-'.$catalog->key.'-v'.$to->version);
        $doc->heading($catalog->name.' — mudanças da versão '.$to->version)
            ->keyValues([
                ['Fluxo', $catalog->name],
                ['Versão', 'v'.$to->version.($to->isDraft() ? ' (rascunho)' : '')],
                ['Comparada com', $against ? 'v'.$against->version : 'sem versão anterior'],
            ]);
        if (! $against) {
            $doc->paragraph('Esta é a primeira versão do fluxo, então não há o que comparar. Tudo o que está no rascunho será publicado.');
        } else {
            $s = $result['summary'];
            $doc->paragraph($s['added'].' adicionada(s), '.$s['removed'].' removida(s), '.$s['changed'].' alterada(s); '.$s['incompatible'].' incompatível(is) com solicitações em andamento.');
            $any = false;
            foreach ($result['sections'] as $section) {
                if ($section['items'] === []) {
                    continue;
                }
                $any = true;
                $doc->heading(self::SECTION_LABELS[$section['key']] ?? $section['key'], 2)->table(
                    [['label' => 'Mudança', 'width' => 0.16], ['label' => 'Item', 'width' => 0.34], ['label' => 'Detalhe', 'width' => 0.38], ['label' => 'Compatível', 'width' => 0.12]],
                    array_map(fn (array $i) => [self::KIND_LABELS[$i['kind']] ?? $i['kind'], $i['title'], $i['detail'], $i['incompatible'] ? 'Incompatível' : 'Sim'], $section['items']),
                );
            }
            if (! $any) {
                $doc->paragraph('Nenhuma diferença entre as duas versões.');
            }
        }
        $artifact = $renderer->render($doc, 'pdf', null, $reports->branding($this->user()));

        return response($artifact->bytes, 200, [
            'Content-Type' => $artifact->contentType,
            'Content-Disposition' => 'attachment; filename="'.$doc->fileName.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{0:ProcessCatalog,1:ProcessDefinitionVersion,2:?ProcessDefinitionVersion} */
    private function resolve(Request $request, string $key, string $v): array
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }
        $data = $request->validate(['against' => ['nullable', 'integer', 'min:1']]);
        $catalog = $this->findCatalog($key);
        $to = $this->findVersion($catalog, $v);
        if (isset($data['against'])) {
            if ((int) $data['against'] === $to->version) {
                throw ApiProblem::validation(['against' => ['Escolha uma versão diferente da que está sendo comparada.']]);
            }
            $against = $this->findVersion($catalog, (string) $data['against']);
        } else {
            // padrão: a última publicada antes desta (ou a vigente, quando esta é o rascunho)
            $against = ProcessDefinitionVersion::where('catalog_id', $catalog->id)->where('version', '<', $to->version)
                ->whereIn('status', [ProcessDefinitionVersion::STATUS_PUBLISHED, ProcessDefinitionVersion::STATUS_SUSPENDED, ProcessDefinitionVersion::STATUS_RETIRED])
                ->orderByDesc('version')->first();
        }

        return [$catalog, $to, $against];
    }
}
