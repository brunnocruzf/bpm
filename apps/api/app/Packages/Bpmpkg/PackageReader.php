<?php

namespace App\Packages\Bpmpkg;

use App\Models\ProcessStageVersion as Stage;
use App\Support\ApiProblem;
use Illuminate\Http\UploadedFile;
use Throwable;
use ZipArchive;

/**
 * Lê e confere um pacote sem gravar nada: tamanho, formato ZIP, nomes de arquivo permitidos, formato do pacote,
 * integridade (hash de cada arquivo e do conjunto) e estrutura. O conteúdo é entrada não confiável.
 */
class PackageReader
{
    private const FILE_CAP = 8 * 1048576;

    private const STAGE_KEY = '/^[A-Za-z][A-Za-z0-9_]{0,62}$/';

    /**
     * @return array{manifest:array<string,mixed>, flow:array<string,mixed>, forms:array<string,array<string,mixed>>, groups:list<array{key:string,name:string}>, integrations:list<array<string,mixed>>, notifications:list<array<string,mixed>>, scenarios:list<array<string,mixed>>, fileName:string}
     */
    public function read(UploadedFile $file): array
    {
        $limit = (int) config('bpm.packages.max_bytes');
        if (! $file->isValid()) {
            // acima do limite do servidor (upload_max_filesize) ou envio interrompido
            throw $file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE ? PackageFormat::tooLarge(null, $limit) : PackageFormat::notAPackage();
        }
        $size = (int) $file->getSize();
        if ($size > $limit) {
            throw PackageFormat::tooLarge($size, $limit);
        }
        $path = (string) $file->getRealPath();
        if (file_get_contents($path, false, null, 0, 4) !== "PK\x03\x04") {
            throw PackageFormat::notAPackage();
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw PackageFormat::notAPackage();
        }
        try {
            $raw = $this->entries($zip, $limit);
        } catch (ApiProblem $e) {
            throw $e;
        } catch (Throwable) {
            // entrada corrompida (CRC, descompactação): o arquivo foi alterado depois de exportado ou está danificado
            throw PackageFormat::tampered();
        } finally {
            $zip->close();
        }
        if (! isset($raw[PackageFormat::MANIFEST])) {
            throw PackageFormat::notAPackage();
        }
        $manifest = json_decode($raw[PackageFormat::MANIFEST], true);
        if (! is_array($manifest) || ! isset($manifest['format'])) {
            throw PackageFormat::notAPackage();
        }
        if ((int) $manifest['format'] > PackageFormat::VERSION) {
            throw PackageFormat::tooNew((int) $manifest['format']);
        }
        $this->assertIntegrity($manifest, $raw);

        return $this->parse($manifest, $raw) + ['fileName' => $file->getClientOriginalName()];
    }

    /** @return array<string,string> nome → conteúdo */
    private function entries(ZipArchive $zip, int $limit): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > (int) config('bpm.packages.max_files')) {
            throw PackageFormat::notAPackage();
        }
        $total = 0;
        $raw = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) ($stat['name'] ?? '');
            $allowed = in_array($name, PackageFormat::FIXED_FILES, true) || preg_match(PackageFormat::FORM_ENTRY, $name) === 1;
            if (! $stat || ! $allowed || isset($raw[$name]) || $stat['size'] > self::FILE_CAP) {
                throw PackageFormat::notAPackage();
            }
            $total += (int) $stat['size'];
            if ($total > (int) config('bpm.packages.max_uncompressed_bytes')) {
                throw PackageFormat::tooLarge(null, $limit);
            }
            // lê só o tamanho declarado (já limitado acima): o ZIP não escolhe quanto memória gastamos
            $content = (int) $stat['size'] === 0 ? '' : $zip->getFromIndex($i, (int) $stat['size']);
            if ($content === false || strlen($content) !== (int) $stat['size']) {
                throw PackageFormat::notAPackage();
            }
            $raw[$name] = $content;
        }

        return $raw;
    }

    /** @param array<string,mixed> $manifest */
    private function assertIntegrity(array $manifest, array $raw): void
    {
        $declared = $manifest['files'] ?? null;
        $files = array_diff_key($raw, [PackageFormat::MANIFEST => true]);
        if (! is_array($declared) || count($declared) !== count($files)) {
            throw PackageFormat::tampered();
        }
        $actual = [];
        foreach ($files as $name => $content) {
            $actual[$name] = hash('sha256', $content);
            if (! isset($declared[$name]) || ! hash_equals((string) $declared[$name], $actual[$name])) {
                throw PackageFormat::tampered();
            }
        }
        if (! hash_equals((string) ($manifest['hash'] ?? ''), PackageFormat::hashOf($actual))) {
            throw PackageFormat::tampered();
        }
    }

    /**
     * @param  array<string,mixed>  $manifest
     * @param  array<string,string>  $raw
     */
    private function parse(array $manifest, array $raw): array
    {
        $decode = function (string $name, bool $required = true) use ($raw): mixed {
            if (! isset($raw[$name])) {
                if ($required) {
                    throw PackageFormat::malformed($name.' ausente');
                }

                return [];
            }
            $v = json_decode($raw[$name], true);
            if (! is_array($v)) {
                throw PackageFormat::malformed($name.' ilegível');
            }

            return $v;
        };
        $flow = $decode(PackageFormat::FLOW);
        $flowInfo = $manifest['flow'] ?? null;
        if (! is_array($flowInfo) || ! preg_match('/^[a-z][a-z0-9_]{2,63}$/', (string) ($flowInfo['key'] ?? '')) || ! is_string($flowInfo['name'] ?? null) || $flowInfo['name'] === '') {
            throw PackageFormat::malformed('dados do fluxo');
        }
        $keys = [];
        foreach ((array) ($flow['stages'] ?? []) as $s) {
            $key = (string) ($s['key'] ?? '');
            if (! is_array($s) || ! preg_match(self::STAGE_KEY, $key) || isset($keys[$key]) || ! in_array($s['type'] ?? null, [Stage::START, Stage::USER_TASK, Stage::EXCLUSIVE_GATEWAY, Stage::PARALLEL_GATEWAY, Stage::SERVICE_TASK, Stage::TIMER, Stage::END], true)
                || ! is_string($s['name'] ?? null) || $s['name'] === '' || mb_strlen($s['name']) > 200 || ! is_array($s['config'] ?? [])) {
                throw PackageFormat::malformed('etapas');
            }
            $keys[$key] = true;
        }
        if ($keys === []) {
            throw PackageFormat::malformed('sem etapas');
        }
        foreach ((array) ($flow['transitions'] ?? []) as $t) {
            if (! is_array($t) || ! isset($keys[(string) ($t['source'] ?? '')], $keys[(string) ($t['target'] ?? '')])) {
                throw PackageFormat::malformed('caminhos');
            }
        }
        $forms = [];
        foreach ($raw as $name => $_) {
            if (str_starts_with($name, PackageFormat::FORMS_DIR)) {
                $form = $decode($name);
                if (! isset($keys[(string) ($form['stageKey'] ?? '')]) || ! is_array($form['schema'] ?? null) || ! is_string($form['title'] ?? null) || ! preg_match(self::STAGE_KEY, (string) ($form['formKey'] ?? ''))) {
                    throw PackageFormat::malformed($name);
                }
                $forms[(string) $form['formKey']] = $form;
            }
        }
        foreach (['groups' => PackageFormat::GROUPS, 'integrations' => PackageFormat::INTEGRATIONS, 'notifications' => PackageFormat::NOTIFICATIONS, 'scenarios' => PackageFormat::SCENARIOS] as $_ => $name) {
            $decode($name, false);
        }
        $groups = [];
        foreach ($decode(PackageFormat::GROUPS, false) as $g) {
            if (is_array($g) && preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', (string) ($g['key'] ?? ''))) {
                $groups[] = ['key' => (string) $g['key'], 'name' => mb_substr((string) ($g['name'] ?? $g['key']), 0, 120)];
            }
        }

        return [
            'manifest' => $manifest,
            'flow' => $flow,
            'forms' => $forms,
            'groups' => $groups,
            'integrations' => array_values(array_filter($decode(PackageFormat::INTEGRATIONS, false), 'is_array')),
            'notifications' => array_values(array_filter($decode(PackageFormat::NOTIFICATIONS, false), 'is_array')),
            'scenarios' => array_values(array_filter($decode(PackageFormat::SCENARIOS, false), 'is_array')),
        ];
    }
}
