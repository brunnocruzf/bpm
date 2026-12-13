<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Auth\AuthMethods;
use App\Auth\EntraAuthConfig;
use App\Auth\GoogleAuthConfig;
use App\Auth\GoogleLoginValidator;
use App\Authorization\Permissions;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\AppSetting;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\SettingType;
use App\Settings\Types\GoogleAuthSettings;
use App\Settings\Types\IdentityProviderSettings;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Configurações → Autenticação (ADR-0039): escolha do provedor de identidade da organização (Entra ID, Google Workspace
 * ou nenhum) e validação/ativação do login Google. Toda rota exige settings.manage. A escolha só é aceita quando o
 * provedor já foi validado e ativado, e nunca deixa quem a faz sem acesso sem aviso.
 */
class AuthProviderController extends ApiController
{
    public function __construct(private readonly SettingsRepository $settings) {}

    private function authorizeSettings(): void
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
    }

    private function show(SettingType $type): JsonResponse
    {
        return response()->json($type->describe($this->settings->get($type->key())));
    }

    // ------------------------------------------------------------------ escolha do provedor

    public function updateProvider(Request $request, EntraAuthConfig $entra): JsonResponse
    {
        $this->authorizeSettings();
        $data = $request->validate(['provider' => ['required', 'string', 'in:entra,google,none'], 'acknowledgeLockout' => ['sometimes', 'boolean']]);
        $type = app(IdentityProviderSettings::class);
        $target = (string) $data['provider'];
        $current = AuthMethods::identityProvider();
        $actor = $this->user();

        if ($target === $current && AuthMethods::providerChosen()) {
            return $this->show($type);
        }
        if ($target === AuthMethods::GOOGLE && ! GoogleAuthConfig::ready()) {
            throw ApiProblem::conflict('Valide e ative o login do Google Workspace (client ID e domínio) antes de usá-lo.', 'provider_not_ready');
        }
        if ($target === AuthMethods::ENTRA && ! AuthMethods::entraConfigured($entra)) {
            throw ApiProblem::conflict('Valide e ative o login do Microsoft Entra ID antes de usá-lo.', 'provider_not_ready');
        }

        // quem muda de provedor estando logado pelo provedor que sai perde a sessão: avisa ou preserva o acesso
        $losesAccess = $target !== $current && $actor->auth_source === $current && in_array($current, [AuthMethods::ENTRA, AuthMethods::GOOGLE], true);
        $preRegister = false;
        if ($losesAccess) {
            if ($target === AuthMethods::GOOGLE) {
                $domain = substr((string) strrchr((string) $actor->email, '@'), 1);
                if ($actor->email === null || ! in_array(mb_strtolower($domain), GoogleAuthConfig::effective()['allowed_domains'], true)) {
                    throw ApiProblem::conflict('Seu e-mail não pertence aos domínios do Workspace permitidos: você perderia o acesso. Faça a troca com uma conta local ou SuperAdmin, ou inclua o domínio.', 'actor_would_lose_access');
                }
                $preRegister = true;
            } elseif (! (bool) ($data['acknowledgeLockout'] ?? false)) {
                throw ApiProblem::conflict('Você está logado pelo provedor que será desligado e perderá a sessão. Confirme que tem conta local ou SuperAdmin, ou outra forma de entrar.', 'lockout_confirmation_required');
            }
        }

        if ($preRegister) {
            $this->preRegisterActor($actor);
        }
        $this->settings->update($type, ['provider' => $target], $actor);
        AuditLogger::record('identity.provider_changed', 'app_setting', IdentityProviderSettings::KEY, ['from' => $current, 'to' => $target, 'actorPreRegistered' => $preRegister], null, $actor, context: ['object_name' => $type->label()]);

        return $this->show($type);
    }

    /** O administrador que troca para o Google continua com o mesmo acesso: cadastra o e-mail dele como conta Google (sem fundir contas). */
    private function preRegisterActor(User $actor): void
    {
        $email = mb_strtolower((string) $actor->email);
        if (User::whereRaw('LOWER(email) = ?', [$email])->where('auth_source', User::SOURCE_GOOGLE)->exists()) {
            return;
        }
        $copy = new User([
            'auth_source' => User::SOURCE_GOOGLE, 'name' => $actor->name, 'email' => $email, 'upn' => $email, 'is_active' => true,
            'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => [],
            'manual_roles' => array_values((array) $actor->roles), 'manual_groups' => array_values((array) $actor->groups),
        ]);
        $copy->recomputeEffectiveAccess();
        $copy->save();
        AuditLogger::record('identity.google_user_created', 'user', $copy->id, ['method' => AuthMethods::GOOGLE, 'channel' => 'provider_switch'], null, $actor, context: ['object_name' => $copy->name]);
    }

    // ------------------------------------------------------------------ login Google: validação e ativação

    public function validateGoogle(GoogleLoginValidator $validator): JsonResponse
    {
        $this->authorizeSettings();
        $type = app(GoogleAuthSettings::class);
        $setting = $this->settings->get($type->key());
        $cfg = $this->settings->value($type);
        if ($missing = $type->missing($cfg)) {
            throw ApiProblem::validation(['config' => ['Configuração incompleta: '.implode(', ', $missing).'.']]);
        }
        $result = $validator->discover($cfg);
        $this->settings->recordValidation($type, (bool) $result['ok'], $result, $this->user(), $setting->version);

        return $this->show($type);
    }

    public function googleTokenTest(Request $request, GoogleLoginValidator $validator): JsonResponse
    {
        $this->authorizeSettings();
        $data = $request->validate(['credential' => ['required', 'string', 'max:4096']]);
        $type = app(GoogleAuthSettings::class);
        $setting = $this->settings->get($type->key());
        $cfg = $this->settings->value($type);
        if ($missing = $type->missing($cfg)) {
            throw ApiProblem::validation(['config' => ['Configuração incompleta: '.implode(', ', $missing).'.']]);
        }
        $result = $validator->testToken($cfg, (string) $data['credential']);
        $this->settings->recordValidation($type, (bool) $result['ok'], $result, $this->user(), $setting->version);

        return $this->show($type);
    }

    public function activateGoogle(): JsonResponse
    {
        $this->authorizeSettings();
        $type = app(GoogleAuthSettings::class);
        $setting = $this->settings->get($type->key());
        if ($setting->status !== AppSetting::CONFIGURED || ($setting->last_validation['code'] ?? null) !== 'token_ok' || ($setting->last_validation['version'] ?? null) !== $setting->version) {
            throw ApiProblem::conflict('Ative somente após a descoberta OIDC e o teste de login bem-sucedidos nesta versão da configuração.', 'validation_required');
        }
        $this->settings->activate($type, $this->user());

        return $this->show($type);
    }

    public function deactivateGoogle(): JsonResponse
    {
        $this->authorizeSettings();
        $type = app(GoogleAuthSettings::class);
        if (AuthMethods::identityProvider() === AuthMethods::GOOGLE && AuthMethods::providerChosen()) {
            throw ApiProblem::conflict('O Google Workspace é o provedor em uso. Escolha outro provedor antes de desativar a configuração.', 'provider_in_use');
        }
        $this->settings->deactivate($type, $this->user());

        return $this->show($type);
    }
}
