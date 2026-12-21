<?php

namespace App\FlowDoc;

use App\Flow\History\DraftSnapshot;
use App\Models\FlowDocElement;
use App\Models\FlowDocProfile;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;

/**
 * Estado do documento de processo (N37): XML do rascunho, documentação do fluxo e documentação por elemento.
 * A descrição de cada elemento é do XML (`bpmn:documentation`) e fica espelhada em `data.description`; aqui se mantém
 * essa correspondência, o estado "órfã" (documentação cujo elemento saiu do desenho) e o retrato usado pelo histórico.
 */
final class FlowDocStore
{
    public function profile(ProcessCatalog $catalog): FlowDocProfile
    {
        return FlowDocProfile::firstOrCreate(['catalog_id' => $catalog->id], ['data' => []]);
    }

    public function xml(ProcessDefinitionVersion $version): string
    {
        return $version->bpmn_xml !== null && $version->bpmn_xml !== '' ? $version->bpmn_xml : FlowDocXml::blank();
    }

    /** Grava o rascunho do desenho e acerta a documentação dos elementos com o que o XML diz. */
    public function setXml(ProcessCatalog $catalog, ProcessDefinitionVersion $version, string $xml): void
    {
        $version->forceFill(['bpmn_xml' => $xml])->save();
        $this->reconcile($catalog, $version);
    }

    /**
     * Espelha o XML nas linhas de documentação: descrição do XML em `data.description`, nome e tipo atuais em `meta`,
     * elemento que saiu do desenho vira órfã (a documentação fica) e volta ao normal se o elemento voltar.
     */
    public function reconcile(ProcessCatalog $catalog, ProcessDefinitionVersion $version): void
    {
        $index = FlowDocXml::elements(FlowDocXml::load($this->xml($version)));
        $rows = FlowDocElement::where('catalog_id', $catalog->id)->get()->keyBy('element_id');
        foreach ($index as $id => $el) {
            $row = $rows[$id] ?? null;
            $data = $row->data ?? [];
            if ($el['description'] !== '') {
                $data['description'] = $el['description'];
            } else {
                unset($data['description']);
            }
            $meta = ['name' => $el['name'], 'type' => $el['type'], 'kind' => $el['kind'], 'lane' => $el['laneName']];
            if ($row === null) {
                if ($data !== []) {
                    FlowDocElement::create(['catalog_id' => $catalog->id, 'element_id' => $id, 'data' => $data, 'meta' => $meta]);
                }

                continue;
            }
            $row->forceFill(['data' => $this->sorted($data), 'meta' => $meta, 'orphaned_at' => null]);
            $this->persist($row);
        }
        foreach ($rows as $id => $row) {
            if (! isset($index[$id])) {
                $row->forceFill(['orphaned_at' => $row->orphaned_at ?? now()]);
                $this->persist($row);
            }
        }
    }

    /** Linha sem nenhum campo preenchido não guarda nada: sai. */
    private function persist(FlowDocElement $row): void
    {
        if ($row->data === []) {
            $row->delete();

            return;
        }
        $row->save();
    }

    /** @param array<string,mixed> $data */
    private function sorted(array $data): array
    {
        ksort($data);

        return $data;
    }

    /**
     * Grava a documentação dos elementos (sem a descrição, que vai pelo XML). `null` limpa os campos do elemento.
     *
     * @param  array<string,array<string,mixed>>  $patches  id => campos novos
     * @param  array<string,array<string,mixed>>  $index  `FlowDocXml::elements`
     */
    public function patchElements(ProcessCatalog $catalog, array $patches, array $index): void
    {
        foreach ($patches as $id => $data) {
            $row = FlowDocElement::where('catalog_id', $catalog->id)->where('element_id', $id)->first();
            if ($row === null) {
                $el = $index[$id];
                $row = new FlowDocElement(['catalog_id' => $catalog->id, 'element_id' => $id, 'meta' => ['name' => $el['name'], 'type' => $el['type'], 'kind' => $el['kind'], 'lane' => $el['laneName']]]);
            }
            $row->data = $this->sorted($data);
            $this->persist($row);
        }
    }

    /**
     * Retrato para o histórico: `diagram` (desenho sem as descrições), `flowdoc` e `element:<id>`. Chaves em ordem canônica.
     *
     * @return array<string,mixed>
     */
    public function snapshot(ProcessDefinitionVersion $version): array
    {
        $out = ['diagram' => FlowDocXml::strip($this->xml($version))];
        $profile = FlowDocProfile::where('catalog_id', $version->catalog_id)->first();
        if ($profile !== null && $profile->data !== []) {
            $out['flowdoc'] = DraftSnapshot::canon($profile->data);
        }
        foreach (FlowDocElement::where('catalog_id', $version->catalog_id)->get() as $row) {
            if ($row->data !== []) {
                $out['element:'.$row->element_id] = DraftSnapshot::canon($row->data);
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Leva o documento ao estado descrito por um mapa de entidades (o `before` de um evento). Valor nulo = a entidade não existe.
     * As descrições vão do mapa para o XML e voltam do XML para as linhas, para as duas pontas ficarem iguais.
     *
     * @param  array<string,mixed>  $map
     */
    public function apply(ProcessDefinitionVersion $version, array $map): void
    {
        $catalog = $version->catalog;
        $xml = array_key_exists('diagram', $map) ? (string) $map['diagram'] : FlowDocXml::strip($this->xml($version));
        if (array_key_exists('flowdoc', $map)) {
            $profile = $this->profile($catalog);
            $data = (array) ($map['flowdoc'] ?? []);
            $profile->forceFill(['data' => $data, 'code' => $data['code'] ?? null, 'tags_text' => isset($data['tags']) ? implode(' ', $data['tags']) : null])->save();
        }
        foreach ($map as $key => $data) {
            if (! str_starts_with((string) $key, 'element:')) {
                continue;
            }
            $id = substr((string) $key, 8);
            $row = FlowDocElement::where('catalog_id', $catalog->id)->where('element_id', $id)->first() ?? new FlowDocElement(['catalog_id' => $catalog->id, 'element_id' => $id, 'meta' => []]);
            $row->data = (array) ($data ?? []);
            $this->persist($row);
        }
        $descriptions = [];
        // Inclui as órfãs: ao desfazer a retirada do elemento, a descrição guardada volta com ele ao XML.
        foreach (FlowDocElement::where('catalog_id', $catalog->id)->get() as $row) {
            $descriptions[$row->element_id] = (string) ($row->data['description'] ?? '');
        }
        $version->forceFill(['bpmn_xml' => FlowDocXml::withDescriptions($xml, $descriptions)])->save();
        $this->reconcile($catalog, $version);
    }

    /** Documentação sem elemento, com o último nome e tipo conhecidos. @return list<array<string,mixed>> */
    public function orphans(ProcessCatalog $catalog): array
    {
        return FlowDocElement::where('catalog_id', $catalog->id)->whereNotNull('orphaned_at')->orderBy('orphaned_at')->get()->map(fn (FlowDocElement $r) => [
            'elementId' => $r->element_id, 'name' => (string) ($r->meta['name'] ?? ''), 'type' => (string) ($r->meta['type'] ?? ''),
            'typeLabel' => FlowDocLabels::type($r->meta['type'] ?? null), 'removedAt' => $r->orphaned_at?->toIso8601String(), 'element' => $r->data,
        ])->all();
    }
}
