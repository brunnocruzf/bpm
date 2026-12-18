<?php

namespace Database\Seeders;

use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\User;
use App\Reports\ReportTemplateService;
use Database\Seeders\Blueprints\CatalogoCorporativo;
use Database\Seeders\Blueprints\DemoFlows;
use Database\Seeders\Blueprints\For023;
use Database\Seeders\Blueprints\For1264;
use Database\Seeders\Blueprints\For784;
use Database\Seeders\Blueprints\Po159;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Raias do PO 159. Associação aos grupos Entra é feita por ambiente (Administração → Grupos). */
    public const GROUPS = [
        'CQ' => ['CQ / Recebimento', 'Controle de qualidade no recebimento'],
        'PPCPM' => ['PPCPM', 'Planejamento e controle da produção e materiais'],
        'COMITE' => ['Comitê', 'Comitê de avaliação (urgência e não procedência)'],
        'GEF' => ['GEF', 'Gestão de fornecedores'],
        'FORNECEDOR' => ['Fornecedor', 'Resposta do fornecedor (acesso externo pendente de decisão)'],
        'SUP' => ['Suprimentos', 'Suprimentos / compras'],
        'FISCAL' => ['Fiscal', 'Fiscal — OCDev no ERP'],
        'QUALIDADE' => ['Qualidade', 'Separação, entrega e transferência'],
        'EXPEDICAO' => ['Expedição', 'Definição de frete e coleta'],
        'FATURAMENTO' => ['Faturamento', 'Emissão de NF e NF espelho'],
    ];

    public function run(): void
    {
        // Raias, PO 159 e fluxos de demonstração são da TMSA e da instância de demonstração ("demo", só dados
        // fictícios; ADR-0022); outra organização começa vazia (ADR-0019).
        $org = (string) config('bpm.organization.key');
        $tmsa = in_array($org, ['tmsa', 'demo'], true);
        // FOR-784 (Ocorrência de Ponto), FOR-023 (Banco de Horas) e FOR-1264 (Adiantamento de fornecedores) rodam na TMSA, no IMS e na demonstração.
        $for784 = in_array($org, ['tmsa', 'ims', 'demo'], true);
        if ($tmsa) {
            foreach (self::GROUPS as $key => [$name, $description]) {
                BpmGroup::updateOrCreate(['key' => $key], ['name' => $name, 'description' => $description, 'email' => strtolower($key).'@bpm.btech.local']);
            }
        }

        if (! app()->environment('production')) {
            $this->call(DevUserSeeder::class);
        }
        app(ReportTemplateService::class)->ensureDefaults();
        // Catálogo corporativo (15 fluxos reutilizáveis): só nas organizações de CatalogoCorporativo::ORGANIZATIONS (dinamize).
        $catalogo = CatalogoCorporativo::enabled();
        if (! $tmsa && ! $for784 && ! $catalogo) {
            return;
        }

        $owner = User::where('username', 'designer')->first() ?? User::first();
        if (! $owner) {
            $this->command?->warn('Sem usuário para registrar autoria dos fluxos seed.');

            return;
        }
        $publisher = User::where('username', 'publisher')->first() ?? $owner;

        if ($tmsa) {
            if (! ProcessCatalog::where('key', 'item_reprovado_recebimento')->exists()) {
                FlowBlueprint::create(Po159::spec(), $owner, false);
                app(PublishService::class)->publish(ProcessCatalog::where('key', 'item_reprovado_recebimento')->first()->latestVersion(), $publisher);
                $this->command?->info('PO 159 criado e publicado (deploy agendado no outbox).');
            }
            if (! ProcessCatalog::where('key', 'homologacao_fornecedor')->exists()) {
                FlowBlueprint::create(DemoFlows::homologacaoFornecedor(), $owner, false);
                app(PublishService::class)->publish(ProcessCatalog::where('key', 'homologacao_fornecedor')->first()->latestVersion(), $publisher);
            }
            if (! ProcessCatalog::where('key', 'aprovacao_frete_especial')->exists()) {
                FlowBlueprint::create(DemoFlows::freteEspecial(), $owner, false);
            }
        }
        if ($catalogo) {
            CatalogoCorporativo::install();
        }
        // Instalação nova: a migration do FOR-784 rodou antes de existir usuário (idempotente).
        if ($for784) {
            For784::install();
            For023::install();
            For1264::install();
        }
    }
}
