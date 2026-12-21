<?php

namespace App\Flow;

use App\Models\AppSetting;
use App\Models\ProcessCatalog;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\Types\CategoriesSettings;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Tenancy\TenantDB;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Rótulos do catálogo. A linha de configuração serializa mudanças da lista e de associação. */
class CatalogAreas
{
    public function lock(): void
    {
        TenantDB::table('app_setting')->insertOrIgnore(TenantDB::stamp([
            'id' => (string) Str::uuid(), 'key' => CategoriesSettings::KEY, 'value' => '{}',
            'version' => 0, 'status' => AppSetting::INCOMPLETE, 'created_at' => now(), 'updated_at' => now(),
        ]));
        AppSetting::where('key', CategoriesSettings::KEY)->lockForUpdate()->firstOrFail();
    }

    public function names(): array
    {
        $type = new CategoriesSettings;

        return $type->present(array_replace($type->defaults(), app(SettingsRepository::class)->get($type->key())->value ?? []))['items'];
    }

    public function effective(string $name): string
    {
        return in_array($name, $this->names(), true) ? $name : CategoriesSettings::FALLBACK;
    }

    public function validate(string $name, ?string $current = null): void
    {
        if (! in_array($name, $this->names(), true)) {
            throw new ApiProblem(422, 'Dados inválidos', 'A área não existe mais. Escolha uma área atual.', 'validation_failed',
                ['category' => ['Escolha uma área existente.']], ['currentCategory' => $current]);
        }
    }

    public function summary(): array
    {
        return DB::transaction(function () {
            $this->lock();
            $names = array_values(array_diff($this->names(), [CategoriesSettings::FALLBACK]));

            return ['data' => array_map(fn ($name) => ['name' => $name, ...array_diff_key($this->state($name), ['flows' => true])], $names),
                'other' => array_diff_key($this->state(CategoriesSettings::FALLBACK), ['flows' => true])];
        });
    }

    public function state(string $area): array
    {
        $names = $this->names();
        $query = ProcessCatalog::listed(); // fluxos e documentos: a área é a mesma para os dois (N37)
        if ($area === CategoriesSettings::FALLBACK) {
            $query->whereNotIn('category', array_diff($names, [CategoriesSettings::FALLBACK]));
        } else {
            $query->where('category', $area);
        }
        $catalogs = $query->orderBy('key')->lockForUpdate()->get();
        $flows = $catalogs->map(function (ProcessCatalog $c) {
            $published = $c->publishedVersion;
            $draft = $c->draftVersion();
            $archived = $c->status === 'archived';

            return ['key' => $c->key, 'kind' => $c->kind, 'name' => $c->name, 'published' => $published ? ['version' => $published->version] : null,
                'draft' => $draft ? ['version' => $draft->version] : null, 'building' => ! $c->isDocumentation() && ! $published && ! $archived, 'archived' => $archived];
        })->all();
        // documentos têm contagem própria: nunca são "publicados" nem "em construção" (N37).
        // Sem documentos, a resposta mantém exatamente o contrato anterior do catálogo executável.
        $counts = ['total' => count($flows), 'published' => 0, 'building' => 0, 'archived' => 0, 'withDraft' => 0];
        $documents = 0;
        foreach ($flows as $flow) {
            if ($flow['kind'] === ProcessCatalog::KIND_DOCUMENTATION) {
                $documents++;

                continue;
            }
            $counts[$flow['archived'] ? 'archived' : ($flow['building'] ? 'building' : 'published')]++;
            $counts['withDraft'] += $flow['draft'] !== null ? 1 : 0;
        }
        if ($documents > 0) {
            $counts['documents'] = $documents;
        }
        $snapshot = hash('sha256', json_encode([$names, AppSetting::where('key', CategoriesSettings::KEY)->value('version'), $area,
            $catalogs->pluck('id')->all(), $flows], JSON_THROW_ON_ERROR));

        return compact('counts', 'flows', 'snapshot');
    }

    public function inspect(string $area): array
    {
        return DB::transaction(function () use ($area) {
            $this->lock();
            $this->assertExists($area);
            $state = $this->state($area);

            return ['data' => $state['flows'], 'counts' => $state['counts'], 'snapshot' => $state['snapshot']];
        });
    }

    private function assertExists(string $area): void
    {
        if (! in_array($area, $this->names(), true)) {
            throw ApiProblem::notFound('Área não encontrada.');
        }
    }

    public function change(string $area, array $input, User $by, bool $delete): array
    {
        return DB::transaction(function () use ($area, $input, $by, $delete) {
            $this->lock();
            if (in_array(mb_strtolower($area), ['todas', 'outros'], true)) {
                throw new ApiProblem(422, 'Área reservada', 'Esta área não pode ser alterada.', 'area_reserved');
            }
            $state = $this->state($area);
            if (! hash_equals($state['snapshot'], $input['snapshot'])) {
                throw ApiProblem::conflict('A área mudou. Confira os fluxos antes de confirmar novamente.', 'area_changed', $state);
            }
            $this->assertExists($area);
            $names = $this->names();
            if ($delete) {
                if (count(array_diff($names, [CategoriesSettings::FALLBACK])) <= 1) {
                    throw new ApiProblem(422, 'Última área', 'Mantenha ao menos uma área.', 'area_last');
                }
                $destination = $input['destination'];
                if ($state['counts']['total'] && $destination === null) {
                    throw new ApiProblem(422, 'Destino obrigatório', 'Escolha para onde mover os fluxos.', 'destination_required');
                }
                if ($destination !== null && ($destination === $area || ! in_array($destination, $names, true))) {
                    throw new ApiProblem(422, 'Destino inválido', 'Escolha outra área existente ou Outros.', 'destination_invalid');
                }
                $after = array_values(array_diff($names, [$area]));
            } else {
                $destination = trim($input['name']);
                $others = array_map('mb_strtolower', array_diff($names, [$area]));
                if ($destination === '' || mb_strlen($destination) > 40 || strip_tags($destination) !== $destination || in_array(mb_strtolower($destination), [...$others, 'todas', 'outros'], true)) {
                    throw ApiProblem::validation(['name' => ['Use um nome único de até 40 caracteres, diferente de Todas e Outros.']]);
                }
                $after = array_map(fn ($name) => $name === $area ? $destination : $name, $names);
            }
            $keys = array_column($state['flows'], 'key');
            $moved = count($keys);
            if ($moved) {
                ProcessCatalog::listed()->whereIn('key', $keys)->update(['category' => $destination]);
            }
            app(SettingsRepository::class)->update(new CategoriesSettings, ['items' => $after], $by);
            AuditLogger::record($delete ? 'catalog.area_deleted' : 'catalog.area_renamed', 'app_setting', CategoriesSettings::KEY,
                ['area' => $area, 'destination' => $destination, 'moved' => $moved, 'keys' => $keys], null, $by);

            return $delete ? compact('moved', 'destination') : ['moved' => $moved, 'name' => $destination];
        });
    }
}
