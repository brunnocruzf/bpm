<?php

namespace App\Settings\Types;

use App\Identity\Google\GoogleServiceAccountTokens;
use App\Identity\Google\MockGoogleDirectoryClient;
use App\Models\AppSetting;
use App\Models\User;
use App\Settings\SecretStore;
use App\Settings\SettingType;
use App\Support\ApiProblem;

/**
 * Importação de usuários e grupos do Google Workspace (Admin SDK Directory API, somente leitura; ADR-0040). Conta de
 * serviço com delegação em todo o domínio, impersonando um administrador. A chave privada da conta de serviço é
 * SOMENTE ESCRITA: vai para o SecretStore e nunca volta pela API; o valor guarda só metadados (e-mail, ID, projeto).
 */
class GoogleDirectorySettings extends SettingType
{
    public const KEY = 'google.directory';

    public function __construct(private readonly SecretStore $secrets) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Google Workspace — importação de usuários e grupos';
    }

    public function defaults(): array
    {
        return [
            'enabled' => false,
            'transport' => 'google',
            'customerId' => 'my_customer',
            'adminEmail' => '',
            'serviceAccount' => null,
            'credentialRef' => null,
            // groups = só membros dos grupos informados; all = todos os grupos e usuários do domínio
            'scope' => 'groups',
            'groups' => [],
            'includeSuspended' => false,
            'scheduleMinutes' => 0,
            'staleAfterHours' => 48,
            'checklist' => ['apiEnabled' => false, 'serviceAccount' => false, 'delegation' => false, 'readOnlyScopes' => false],
        ];
    }

    public function normalize(array $input, array $current, User $by): array
    {
        $errors = [];
        $v = $current;

        foreach (['enabled', 'includeSuspended'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $v[$flag] = filter_var($input[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }
        if (array_key_exists('transport', $input)) {
            $t = (string) $input['transport'];
            if (! in_array($t, ['google', 'mock'], true)) {
                $errors['transport'][] = 'Transporte inválido.';
            } elseif ($t === 'mock' && app()->environment('production')) {
                $errors['transport'][] = 'O diretório fictício (mock) é proibido em produção.';
            }
            $v['transport'] = $t;
        }
        if (array_key_exists('customerId', $input)) {
            $c = trim((string) $input['customerId']);
            if ($c === '') {
                $c = 'my_customer';
            }
            if (! preg_match('/^(my_customer|C[0-9a-z]{4,24})$/', $c)) {
                $errors['customerId'][] = 'Use my_customer ou o ID do cliente do Workspace (começa com C).';
            }
            $v['customerId'] = $c;
        }
        if (array_key_exists('adminEmail', $input)) {
            $e = mb_strtolower(trim((string) $input['adminEmail']));
            if ($e !== '' && ! filter_var($e, FILTER_VALIDATE_EMAIL)) {
                $errors['adminEmail'][] = 'Informe o e-mail do administrador a impersonar.';
            }
            $v['adminEmail'] = $e;
        }
        if (array_key_exists('groups', $input)) {
            $groups = [];
            foreach ((array) $input['groups'] as $g) {
                $id = mb_strtolower(trim((string) (is_array($g) ? ($g['id'] ?? '') : $g)));
                if (! filter_var($id, FILTER_VALIDATE_EMAIL) && ! preg_match('/^[a-z0-9._-]{3,64}$/', $id)) {
                    $errors['groups'][] = "Grupo inválido: $id (informe o e-mail do grupo ou o ID).";

                    continue;
                }
                $groups[$id] = ['id' => $id, 'name' => is_array($g) ? mb_substr(strip_tags((string) ($g['name'] ?? '')), 0, 120) : ''];
            }
            if (count($groups) > 50) {
                $errors['groups'][] = 'No máximo 50 grupos.';
            }
            $v['groups'] = array_values($groups);
        }
        if (array_key_exists('scope', $input)) {
            $scope = (string) $input['scope'];
            if (! in_array($scope, ['groups', 'all'], true)) {
                $errors['scope'][] = 'Escopo inválido.';
            } elseif ($scope === 'all' && ! self::allDirectory($current) && empty($input['confirmAllDirectory'])) {
                // ampliação deliberada: importa nome, e-mail e departamento de todo o domínio
                $errors['scope'][] = 'Confirme a importação de todo o diretório (todos os grupos e usuários do domínio).';
            }
            $v['scope'] = $scope;
        }
        if (! self::allDirectory($v) && ($v['transport'] ?? 'google') === 'google' && (array_key_exists('groups', $input) || array_key_exists('transport', $input) || array_key_exists('scope', $input))) {
            $fictitious = array_filter(array_column((array) ($v['groups'] ?? []), 'id'), fn ($id) => MockGoogleDirectoryClient::isFictitiousGroup((string) $id));
            if ($fictitious) {
                $errors['groups'][] = count($fictitious).' grupo(s) do diretório fictício não existem no Workspace real: remova-os e informe os grupos reais.';
            }
        }
        if (array_key_exists('scheduleMinutes', $input)) {
            $m = (int) $input['scheduleMinutes'];
            if (! in_array($m, [0, 60, 240, 720, 1440], true)) {
                $errors['scheduleMinutes'][] = 'Periodicidade inválida.';
            }
            $v['scheduleMinutes'] = $m;
        }
        if (array_key_exists('staleAfterHours', $input)) {
            $v['staleAfterHours'] = max(1, min(720, (int) $input['staleAfterHours']));
        }
        if (isset($input['checklist']) && is_array($input['checklist'])) {
            foreach (array_keys($this->defaults()['checklist']) as $item) {
                if (array_key_exists($item, $input['checklist'])) {
                    $v['checklist'][$item] = (bool) $input['checklist'][$item];
                }
            }
        }

        // Chave da conta de serviço (somente escrita): o JSON baixado do Google Cloud. Só a chave privada vai ao cofre.
        if (! empty($input['serviceAccountJson'])) {
            $parsed = $this->parseServiceAccount((string) $input['serviceAccountJson'], $errors);
            if ($parsed !== null && ! $errors) {
                $v['credentialRef'] = $this->secrets->put('google.directory.key', $parsed['privateKey'], $by, $v['credentialRef'] ?? null);
                $v['serviceAccount'] = ['clientEmail' => $parsed['clientEmail'], 'clientId' => $parsed['clientId'], 'projectId' => $parsed['projectId'], 'keyId' => $parsed['keyId']];
            }
        }
        if (! empty($input['removeCredential'])) {
            $this->secrets->delete($v['credentialRef'] ?? null);
            $v['credentialRef'] = null;
            $v['serviceAccount'] = null;
        }

        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        return $v;
    }

    /**
     * @param  array<string,list<string>>  $errors
     * @return array{clientEmail:string,clientId:string,projectId:string,keyId:string,privateKey:string}|null
     */
    private function parseServiceAccount(string $json, array &$errors): ?array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || ($data['type'] ?? null) !== 'service_account') {
            $errors['serviceAccountJson'][] = 'Envie o arquivo JSON da conta de serviço (type: service_account), como baixado do Google Cloud.';

            return null;
        }
        $email = mb_strtolower(trim((string) ($data['client_email'] ?? '')));
        $key = (string) ($data['private_key'] ?? '');
        if (! preg_match('/^[a-z0-9._-]+@[a-z0-9-]+\.iam\.gserviceaccount\.com$/', $email)) {
            $errors['serviceAccountJson'][] = 'O JSON não traz um client_email de conta de serviço válido.';

            return null;
        }
        if (! str_contains($key, 'PRIVATE KEY') || ! openssl_pkey_get_private($key)) {
            $errors['serviceAccountJson'][] = 'A chave privada do JSON é inválida (sem senha, formato PEM).';

            return null;
        }
        $clientId = preg_replace('/\D/', '', (string) ($data['client_id'] ?? ''));
        if ($clientId === '') {
            $errors['serviceAccountJson'][] = 'O JSON não traz o client_id (ID numérico), necessário para a delegação em todo o domínio.';

            return null;
        }

        return ['clientEmail' => $email, 'clientId' => $clientId, 'projectId' => mb_substr((string) ($data['project_id'] ?? ''), 0, 120), 'keyId' => mb_substr((string) ($data['private_key_id'] ?? ''), 0, 64), 'privateKey' => $key];
    }

    public function statusAfterSave(array $value): array
    {
        if (! $value['enabled']) {
            return [AppSetting::DISABLED, 'Importação desabilitada.'];
        }
        $missing = $this->missing($value);
        if ($missing) {
            return [AppSetting::INCOMPLETE, 'Faltam: '.implode(', ', $missing).'.'];
        }

        return [AppSetting::TEST_PENDING, 'Teste a conexão e execute uma prévia antes da primeira importação.'];
    }

    /** @return list<string> */
    public function missing(array $value): array
    {
        $missing = [];
        if (($value['transport'] ?? 'google') === 'google') {
            if (empty($value['adminEmail'])) {
                $missing[] = 'administrador a impersonar';
            }
            if (empty($value['serviceAccount']['clientEmail'] ?? null) || empty($value['credentialRef'])) {
                $missing[] = 'chave da conta de serviço';
            }
        }
        if (! self::allDirectory($value) && empty($value['groups'])) {
            $missing[] = 'grupos a importar';
        }

        return $missing;
    }

    /** Escopo "todo o diretório": todos os grupos e usuários do domínio (a lista de grupos é ignorada). */
    public static function allDirectory(array $value): bool
    {
        return ($value['scope'] ?? 'groups') === 'all';
    }

    public function present(array $value): array
    {
        $ref = $value['credentialRef'] ?? null;
        unset($value['credentialRef']);
        $value['credential'] = $this->secrets->describe($ref);
        $value['scopes'] = GoogleServiceAccountTokens::SCOPES;

        return $value;
    }

    public function redactedForHistory(array $value): array
    {
        $value['credentialRef'] = ! empty($value['credentialRef']) ? '[referência de segredo]' : null;

        return $value;
    }
}
