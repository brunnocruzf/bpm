<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Identity\DirectorySyncService;
use App\Identity\Google\GoogleDirectorySyncService;
use App\Models\DirectoryGroup;
use App\Models\DirectorySyncRun;
use App\Settings\SettingsRepository;
use App\Settings\Types\GoogleDirectorySettings;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Importação de usuários e grupos do Google Workspace (ADR-0044): prévia, execução, histórico, grupos importados e
 * mapeamentos grupo → raia/papéis (mesma tabela do Entra, outro provedor). A execução ocorre no worker; o browser só
 * solicita e acompanha. Só existe enquanto o Google é o provedor da organização (rotas com RequireIdentityProvider).
 */
class GoogleDirectoryController extends DirectoryController
{
    public function __construct(DirectorySyncService $entra, private readonly GoogleDirectorySyncService $google, private readonly SettingsRepository $settingsRepo)
    {
        parent::__construct($entra);
    }

    protected function groupIdRules(): array
    {
        return ['string', 'regex:/^[A-Za-z0-9._-]{3,64}$/'];
    }

    protected function mappingBelongs(string $groupId): bool
    {
        return ! parent::mappingBelongs($groupId);
    }

    protected function recomputeMappedRoles(): void
    {
        $this->google->recomputeRoles();
    }

    protected function errorContext(): string
    {
        return 'google-directory';
    }

    public function preview(): JsonResponse
    {
        $this->authorizeSettings();

        return response()->json($this->present($this->google->request('preview', 'manual', $this->user())), 202);
    }

    public function run(Request $request): JsonResponse
    {
        $this->authorizeSettings();
        if (! $this->google->config()['enabled']) {
            throw ApiProblem::conflict('Habilite a importação antes de executar (a prévia funciona com ela desabilitada).', 'sync_disabled');
        }

        return response()->json($this->present($this->google->request('full', 'manual', $this->user())), 202);
    }

    public function runs(Request $request): JsonResponse
    {
        $this->authorizeSettings();
        $runs = DirectorySyncRun::whereIn('transport', GoogleDirectorySyncService::TRANSPORTS)->orderByDesc('created_at')->limit(min(100, max(1, (int) $request->query('limit', 30))))->get();

        return response()->json(['data' => $runs->map(fn ($r) => $this->present($r, false)), 'overview' => $this->google->overview()]);
    }

    public function groups(): JsonResponse
    {
        $this->authorizeSettings();
        $cfg = $this->google->config();
        $all = GoogleDirectorySettings::allDirectory($cfg);
        $imported = DirectoryGroup::where('entra_tenant_id', $this->google->tenantKey($cfg))->withCount(['memberships' => fn ($q) => $q->whereNull('removed_at')])->orderBy('display_name')->get();

        return response()->json(['data' => $imported->map(fn (DirectoryGroup $g) => [
            'objectId' => $g->object_id, 'name' => $g->display_name, 'mail' => $g->mail, 'members' => $g->memberships_count,
            'removed' => $g->removed_at !== null, 'selected' => $all || $g->removed_at === null, 'syncedAt' => $g->synced_at?->toIso8601String(),
        ])]);
    }

    /** Teste real de conexão (Configurações → Autenticação → Google): credencial, delegação e uma leitura por escopo. */
    public function testConnection(): JsonResponse
    {
        $this->authorizeSettings();
        $type = $this->google->type();
        $setting = $this->settingsRepo->get($type->key());
        $cfg = $this->google->config();
        if ($missing = $type->missing($cfg)) {
            throw ApiProblem::validation(['config' => ['Configuração incompleta: '.implode(', ', $missing).'.']]);
        }
        $result = $this->google->testConnection($cfg);
        $this->settingsRepo->recordValidation($type, (bool) $result['ok'], $result, $this->user(), $setting->version);

        return response()->json($type->describe($this->settingsRepo->get($type->key())));
    }
}
