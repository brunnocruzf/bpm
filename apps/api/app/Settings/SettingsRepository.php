<?php

namespace App\Settings;

use App\Audit\AuditDiff;
use App\Auth\AuthMethods;
use App\Auth\EntraAuthConfig;
use App\Auth\GoogleAuthConfig;
use App\Flow\CatalogAreas;
use App\Models\AppSetting;
use App\Models\AppSettingRevision;
use App\Models\SettingValidation;
use App\Models\User;
use App\Settings\Types\CategoriesSettings;
use App\Settings\Types\EntraAuthSettings;
use App\Settings\Types\GoogleAuthSettings;
use App\Settings\Types\IdentityProviderSettings;
use App\Support\AuditLogger;
use App\Support\Correlation;
use App\Support\Masker;
use App\Tenancy\LegacyTenant;
use App\Tenancy\TenancyConfig;
use App\Tenancy\TenantCache;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Persistência versionada das configurações: cada gravação incrementa a versão, guarda uma
 * revisão redigida e registra auditoria com diff seguro, na mesma transação.
 */
class SettingsRepository
{
    private function getRaw(string $key): AppSetting
    {
        return AppSetting::firstOrNew(['key' => $key]);
    }

    public function get(string $key): AppSetting
    {
        return $this->scoped($key, fn () => $this->getRaw($key));
    }

    public function value(SettingType $type): array
    {
        return $this->scoped($type->key(), fn () => $this->valueRaw($type));
    }

    public function update(SettingType $type, array $input, User $by): AppSetting
    {
        return $this->scoped($type->key(), fn () => $this->updateRaw($type, $input, $by));
    }

    public function recordValidation(SettingType $type, bool $ok, array $result, User $by, ?int $expectedVersion = null): AppSetting
    {
        return $this->scoped($type->key(), fn () => $this->recordValidationRaw($type, $ok, $result, $by, $expectedVersion));
    }

    public function activate(SettingType $type, User $by): AppSetting
    {
        return $this->scoped($type->key(), fn () => $this->activateRaw($type, $by));
    }

    public function deactivate(SettingType $type, User $by): AppSetting
    {
        return $this->scoped($type->key(), fn () => $this->deactivateRaw($type, $by));
    }

    public function forget(SettingType $type): void
    {
        $this->scoped($type->key(), fn () => $this->forgetRaw($type));
    }

    /**
     * Configuração da PLATAFORMA (SettingScope) é lida e gravada no tenant da instância, para quem roda sem contexto de tenant (agente de
     * backup, agendador). As do cliente seguem o contexto da requisição ou do job. Desligada a multiempresa nada muda.
     */
    private function scoped(string $key, callable $callback): mixed
    {
        if (! TenancyConfig::fromConfig()->enabled || ! SettingScope::isPlatform($key)) {
            return $callback();
        }
        $platform = LegacyTenant::model() ?? throw new RuntimeException('Tenant da plataforma não cadastrado: rode bpm:tenancy bootstrap.');

        return app(TenantContext::class)->runAs($platform, $callback);
    }

    /** @return array<string,mixed> valor efetivo (padrões + gravado) */
    private function valueRaw(SettingType $type): array
    {
        if ($type instanceof CategoriesSettings) {
            // O editor e o menu precisam observar exclusões assim que a transação confirmar.
            return array_replace($type->defaults(), $this->get($type->key())->value ?? []);
        }

        return Cache::remember(TenantCache::prefix().'bpm:setting:'.$type->key(), 30, fn () => array_replace_recursive($type->defaults(), $this->get($type->key())->value ?? []));
    }

    /** @param array<string,mixed> $input */
    private function updateRaw(SettingType $type, array $input, User $by): AppSetting
    {
        return DB::transaction(function () use ($type, $input, $by) {
            if ($type instanceof CategoriesSettings) {
                app(CatalogAreas::class)->lock();
            }
            $setting = AppSetting::where('key', $type->key())->lockForUpdate()->first() ?? new AppSetting(['key' => $type->key()]);
            $before = array_replace_recursive($type->defaults(), $setting->value ?? []);
            $after = $type->normalize($input, $before, $by);
            [$status, $detail] = $type->statusAfterSave($after);

            $setting->fill([
                'value' => $after,
                'version' => $setting->version + 1,
                'status' => $status,
                'status_detail' => $detail,
                'updated_by' => $by->id,
                'updated_by_name' => $by->name,
            ]);
            if ($type->requiresActivation() && $before !== $after) {
                $setting->activated_at = null; // mudança exige nova validação/ativação
            }
            $setting->save();

            AppSettingRevision::create([
                'setting_key' => $type->key(),
                'version' => $setting->version,
                'value' => Masker::mask($type->redactedForHistory($after)),
                'changed_by' => $by->id,
                'changed_by_name' => $by->name,
                'created_at' => now('UTC'),
            ]);
            AuditLogger::record('settings.updated', 'app_setting', $setting->id, ['setting' => $type->key(), 'version' => $setting->version, 'status' => $status], null, $by,
                diff: AuditDiff::between($type->redactedForHistory($before), $type->redactedForHistory($after)),
                context: ['object_name' => $type->label()]);
            $this->forget($type);

            return $setting;
        });
    }

    /**
     * Registra o resultado de uma validação/teste real (nunca um sucesso fixo).
     *
     * @param  array<string,mixed>  $result
     */
    private function recordValidationRaw(SettingType $type, bool $ok, array $result, User $by, ?int $expectedVersion = null): AppSetting
    {
        return DB::transaction(function () use ($type, $ok, $result, $by, $expectedVersion) {
            $setting = AppSetting::where('key', $type->key())->lockForUpdate()->first();
            if (! $setting) {
                // validação de uma configuração nunca gravada: parte do estado calculado pelos padrões
                [$status, $detail] = $type->statusAfterSave($type->defaults());
                $setting = new AppSetting(['key' => $type->key(), 'value' => $type->defaults(), 'status' => $status, 'status_detail' => $detail]);
            }
            $safe = Masker::mask([...$result, 'ok' => $ok, 'by' => $by->name, 'version' => $setting->version]);
            $setting->last_validation = $safe;
            $setting->last_validated_at = now();
            if ($expectedVersion === null || $expectedVersion === $setting->version) {
                if (! $ok) {
                    $setting->status = AppSetting::ERROR;
                    $setting->status_detail = mb_substr((string) ($result['message'] ?? 'Validação falhou.'), 0, 500);
                } elseif ($setting->status !== AppSetting::DISABLED && $setting->status !== AppSetting::INCOMPLETE) {
                    $setting->status = ($result['complete'] ?? true) ? AppSetting::CONFIGURED : AppSetting::TEST_PENDING;
                    $setting->status_detail = $result['detail'] ?? null;
                }
            }
            $setting->save();
            // histórico (a última validação continua em app_setting; aqui fica cada execução)
            SettingValidation::create([
                'setting_key' => $type->key(), 'step' => isset($safe['step']) ? mb_substr((string) $safe['step'], 0, 30) : null, 'ok' => $ok,
                'code' => isset($safe['code']) ? mb_substr((string) $safe['code'], 0, 80) : null,
                'message' => isset($safe['message']) ? mb_substr((string) $safe['message'], 0, 500) : null,
                'checks' => array_slice(array_values((array) ($safe['checks'] ?? [])), 0, 50),
                'details' => array_diff_key($safe, array_flip(['ok', 'step', 'code', 'message', 'checks', 'by', 'version', 'durationMs', 'provider'])) ?: null,
                'provider' => isset($safe['provider']) ? mb_substr((string) $safe['provider'], 0, 40) : (isset($safe['transport']) ? mb_substr((string) $safe['transport'], 0, 40) : null),
                'duration_ms' => isset($safe['durationMs']) && is_numeric($safe['durationMs']) ? (int) $safe['durationMs'] : null,
                'setting_version' => $setting->version, 'actor_id' => $by->id, 'actor_name' => $by->name, 'correlation_id' => Correlation::id(), 'created_at' => now(),
            ]);
            AuditLogger::record('settings.validated', 'app_setting', $setting->id, ['setting' => $type->key(), 'ok' => $ok, 'code' => $result['code'] ?? null, 'step' => $result['step'] ?? null], null, $by,
                outcome: $ok ? 'success' : 'failure', context: ['object_name' => $type->label()]);
            $this->forget($type);

            return $setting;
        });
    }

    private function activateRaw(SettingType $type, User $by): AppSetting
    {
        return DB::transaction(function () use ($type, $by) {
            $setting = AppSetting::where('key', $type->key())->lockForUpdate()->firstOrFail();
            $setting->update(['activated_at' => now()]);
            AuditLogger::record('settings.activated', 'app_setting', $setting->id, ['setting' => $type->key(), 'version' => $setting->version], null, $by, context: ['object_name' => $type->label()]);
            $this->forget($type);

            return $setting;
        });
    }

    private function deactivateRaw(SettingType $type, User $by): AppSetting
    {
        return DB::transaction(function () use ($type, $by) {
            $setting = AppSetting::where('key', $type->key())->lockForUpdate()->firstOrFail();
            $setting->update(['activated_at' => null]);
            AuditLogger::record('settings.disabled', 'app_setting', $setting->id, ['setting' => $type->key()], null, $by, context: ['object_name' => $type->label()]);
            $this->forget($type);

            return $setting;
        });
    }

    private function forgetRaw(SettingType $type): void
    {
        Cache::forget(TenantCache::prefix().'bpm:setting:'.$type->key());
        if ($type instanceof EntraAuthSettings) {
            EntraAuthConfig::forget();
        }
        if ($type instanceof GoogleAuthSettings) {
            GoogleAuthConfig::forget();
        }
        if ($type instanceof IdentityProviderSettings) {
            AuthMethods::forgetProvider();
        }
    }
}
