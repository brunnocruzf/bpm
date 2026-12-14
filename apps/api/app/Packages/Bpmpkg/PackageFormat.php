<?php

namespace App\Packages\Bpmpkg;

use App\Support\ApiProblem;

/**
 * Formato do pacote de processo (.bpmpkg, um ZIP): manifest.json com a versão do formato, o autor e o hash de cada
 * arquivo; flow.json (etapas e rotas), forms/<chave>.json, notifications.json, groups.json (chave e nome, sem membros),
 * integrations.json (operação e contrato esperado, nunca endereço nem credencial) e scenarios.json (M04).
 *
 * O hash garante integridade (o arquivo não mudou depois de exportado), não autoria: quem recria o ZIP recalcula o
 * hash. Por isso a importação trata o conteúdo como entrada não confiável e nunca publica.
 */
final class PackageFormat
{
    public const VERSION = 1;

    public const EXTENSION = 'bpmpkg';

    public const MANIFEST = 'manifest.json';

    public const FLOW = 'flow.json';

    public const GROUPS = 'groups.json';

    public const INTEGRATIONS = 'integrations.json';

    public const NOTIFICATIONS = 'notifications.json';

    public const SCENARIOS = 'scenarios.json';

    public const FORMS_DIR = 'forms/';

    public const FIXED_FILES = [self::MANIFEST, self::FLOW, self::GROUPS, self::INTEGRATIONS, self::NOTIFICATIONS, self::SCENARIOS];

    public const FORM_ENTRY = '#^forms/[A-Za-z][A-Za-z0-9_]{0,62}\.json$#';

    /** O que o pacote nunca leva (a tela da conferência mostra). */
    public const NOT_INCLUDED = [
        'Membros dos grupos',
        'Endereços das integrações, senhas e chaves',
        'Solicitações já abertas',
    ];

    /**
     * Hash do pacote: sha256 do mapa nome → sha256 de cada arquivo, em ordem de nome.
     *
     * @param  array<string,string>  $fileHashes
     */
    public static function hashOf(array $fileHashes): string
    {
        ksort($fileHashes);

        return hash('sha256', (string) json_encode($fileHashes, JSON_UNESCAPED_SLASHES));
    }

    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    // ---------- recusas (texto aprovado no quadro "pacote recusado") ----------

    public static function notAPackage(): ApiProblem
    {
        return new ApiProblem(422, 'Pacote recusado', 'Este arquivo não é um pacote do BPM. Use um arquivo .bpmpkg exportado pelo botão “Exportar pacote”.', 'package_invalid');
    }

    public static function malformed(string $what): ApiProblem
    {
        return new ApiProblem(422, 'Pacote recusado', 'O pacote está incompleto ou fora do formato esperado ('.$what.'). Exporte-o de novo no ambiente de origem.', 'package_invalid');
    }

    public static function tampered(): ApiProblem
    {
        return new ApiProblem(422, 'Pacote recusado', 'A verificação de integridade falhou, então o conteúdo não é confiável. Exporte o pacote de novo no ambiente de origem e envie o arquivo novo.', 'package_tampered');
    }

    public static function tooNew(int $format): ApiProblem
    {
        return new ApiProblem(422, 'Pacote recusado', "Este pacote foi gerado por uma versão mais nova do BPM (formato $format). Atualize este ambiente ou exporte o pacote de uma versão compatível.", 'package_too_new');
    }

    public static function tooLarge(?int $bytes, int $limit): ApiProblem
    {
        $mb = fn (int $b) => rtrim(rtrim(number_format($b / 1048576, 1, ',', ''), '0'), ',');
        $detail = $bytes !== null
            ? 'O arquivo tem '.$mb($bytes).' MB e o limite é '.$mb($limit).' MB. Remova os cenários de teste do pacote ou divida o fluxo.'
            : 'O arquivo passa do limite de '.$mb($limit).' MB. Remova os cenários de teste do pacote ou divida o fluxo.';

        return new ApiProblem(413, 'Pacote recusado', $detail, 'package_too_large');
    }

    public static function importForbidden(): ApiProblem
    {
        return new ApiProblem(403, 'Acesso negado', 'Importar pacotes exige permissão de designer. Peça a quem administra o BPM.', 'package_import_forbidden');
    }
}
