<?php

namespace App\Auth;

use App\Models\AuthSession;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Login Google Workspace (ADR-0033): troca única do ID token por uma sessão opaca emitida pelo BPM, no mesmo molde
 * da conta local (token com prefixo, só o hash no banco, cookie HttpOnly + CSRF, limite de sessões, expiração e ocioso).
 *
 * O Google não entrega papéis nem grupos no token: todo acesso vem da conta no BPM (papéis padrão, atribuições manuais
 * e, quando existir, o diretório importado). Por isso a pessoa precisa JÁ ter conta (cadastrada pelo administrador) —
 * a menos que BPM_GOOGLE_AUTO_PROVISION esteja ligado. Uma conta nunca é "assumida" por e-mail de outra origem.
 */
final class GoogleUserAuth
{
    public const TOKEN_PREFIX = 'bpmg_';

    public function __construct(private readonly GoogleIdTokenValidator $validator) {}

    /** @return array{token:string,expiresAt:string,idleMinutes:int,user:array{name:string,email:?string}} */
    public function attempt(string $credential, Request $request): array
    {
        $ip = (string) $request->ip();
        $ipKey = 'google-login-ip:'.sha1($ip);
        if (RateLimiter::tooManyAttempts($ipKey, (int) config('bpm.auth.google.max_attempts', 10))) {
            throw new ApiProblem(429, 'Muitas tentativas', 'Muitas tentativas de acesso. Aguarde alguns minutos e tente novamente.', 'login_throttled');
        }

        try {
            $claims = $this->validator->validate($credential);
        } catch (GoogleTokenException $e) {
            $this->fail($ipKey, null, $e->reason);
            throw new ApiProblem(401, 'Não autenticado', $this->message($e->reason), 'google_token_invalid', extra: ['reason' => $e->reason]);
        }

        [$user, $problem] = $this->resolveAccount($claims);
        if ($problem !== null) {
            $this->fail($ipKey, $user, $problem['reason'], $claims['hd']);
            throw new ApiProblem($problem['status'], $problem['title'], $problem['detail'], $problem['code'], extra: ['reason' => $problem['reason']]);
        }

        RateLimiter::clear($ipKey);
        $minutes = (int) config('bpm.auth.google.session_minutes', 480);

        return DB::transaction(function () use ($user, $ip, $minutes) {
            $token = self::TOKEN_PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $expires = now()->addMinutes($minutes);
            $active = AuthSession::active()->where('user_id', $user->id)->orderByDesc('created_at')->get();
            foreach ($active->slice(max(0, (int) config('bpm.auth.google.max_sessions', 3) - 1)) as $old) {
                $old->forceFill(['revoked_at' => now(), 'revoked_reason' => 'session_limit'])->save();
            }
            AuthSession::create(['user_id' => $user->id, 'method' => AuthMethods::GOOGLE, 'token_hash' => hash('sha256', $token), 'ip' => $ip, 'created_at' => now(), 'last_used_at' => now(), 'expires_at' => $expires]);
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
            AuditLogger::record('auth.login', 'user', $user->id, ['method' => AuthMethods::GOOGLE], null, $user, context: ['object_name' => $user->name]);

            return ['token' => $token, 'expiresAt' => $expires->toIso8601String(), 'idleMinutes' => (int) config('bpm.auth.google.idle_minutes', 30), 'user' => ['name' => $user->name, 'email' => $user->email]];
        });
    }

    public function resolve(string $token, Request $request): ?User
    {
        if (! str_starts_with($token, self::TOKEN_PREFIX) || ! AuthMethods::googleEnabled()) {
            return null;
        }
        $session = AuthSession::where('token_hash', hash('sha256', $token))->where('method', AuthMethods::GOOGLE)->whereNull('revoked_at')->first();
        if (! $session || $session->expires_at->isPast()) {
            return null;
        }
        $idle = (int) config('bpm.auth.google.idle_minutes', 30);
        $user = $session->user;
        if ($session->last_used_at->lt(now()->subMinutes($idle)) || $user->auth_source !== User::SOURCE_GOOGLE || $user->is_active !== true) {
            $session->forceFill(['revoked_at' => now(), 'revoked_reason' => $user->is_active === true ? 'idle_timeout' : 'account_disabled'])->save();

            return null;
        }
        if ($session->last_used_at->lt(now()->subMinute())) {
            $session->forceFill(['last_used_at' => now()])->save();
        }
        $request->attributes->set('bpm.auth', ['method' => AuthMethods::GOOGLE, 'expiresAt' => $session->expires_at->toIso8601String(), 'idleMinutes' => $idle]);

        return $user;
    }

    public function revokeToken(string $token, string $reason): void
    {
        AuthSession::where('token_hash', hash('sha256', $token))->where('method', AuthMethods::GOOGLE)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }

    /** Saída por cookie (sem exigir sessão válida): revoga e devolve a pessoa para a auditoria. */
    public function logoutCookie(string $token): ?User
    {
        $session = AuthSession::with('user')->where('token_hash', hash('sha256', $token))->where('method', AuthMethods::GOOGLE)->whereNull('revoked_at')->first();
        if (! $session) {
            return null;
        }
        $session->forceFill(['revoked_at' => now(), 'revoked_reason' => 'logout'])->save();

        return $session->user;
    }

    /**
     * Casa a pessoa do token com uma conta do BPM. A chave é o "sub" (estável), nunca o e-mail; o e-mail só serve para
     * "ativar" uma conta cadastrada pelo administrador que ainda não tem sub — e somente se ela for de origem Google.
     *
     * @param  array{sub:string,email:string,name:string,hd:string,picture:?string}  $claims
     * @return array{0:?User,1:?array{status:int,title:string,detail:string,code:string,reason:string}}
     */
    private function resolveAccount(array $claims): array
    {
        $user = User::where('auth_source', User::SOURCE_GOOGLE)->where('idp_subject', $claims['sub'])->first();

        if (! $user) {
            $byEmail = User::whereRaw('LOWER(email) = ?', [$claims['email']])->get();
            $pending = $byEmail->first(fn (User $u) => $u->auth_source === User::SOURCE_GOOGLE && $u->idp_subject === null);
            if ($pending) {
                $user = $pending;
            } elseif ($byEmail->isNotEmpty()) {
                // o e-mail pertence a uma conta de outra origem (ou já vinculada a outro sub): nunca fundir por e-mail
                return [null, ['status' => 403, 'title' => 'Acesso negado', 'detail' => 'Este e-mail já pertence a outra conta. Fale com o administrador.', 'code' => 'google_email_in_use', 'reason' => 'email_in_use']];
            } elseif ((bool) config('bpm.auth.google.auto_provision', false)) {
                $user = new User(['auth_source' => User::SOURCE_GOOGLE, 'is_active' => true, 'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => [], 'manual_roles' => User::defaultManualRoles()]);
            } else {
                return [null, ['status' => 403, 'title' => 'Conta não cadastrada', 'detail' => 'Sua conta Google foi reconhecida, mas ainda não foi cadastrada nesta plataforma. Peça ao administrador para liberar seu acesso.', 'code' => 'google_account_not_provisioned', 'reason' => 'not_provisioned']];
            }
        }
        if ($user->exists && $user->is_active === false) {
            return [$user, ['status' => 403, 'title' => 'Conta desativada', 'detail' => 'Sua conta está desativada. Fale com o administrador.', 'code' => 'account_inactive', 'reason' => 'inactive']];
        }

        $user->fill(['idp_subject' => $claims['sub'], 'idp_tenant' => $claims['hd'], 'email' => $claims['email'], 'upn' => $claims['email']]);
        if (! $user->exists || $user->name === '') {
            $user->name = $claims['name'];
        }
        $user->recomputeEffectiveAccess();
        $user->save();

        return [$user, null];
    }

    private function fail(string $ipKey, ?User $user, string $reason, ?string $domain = null): void
    {
        RateLimiter::hit($ipKey, (int) config('bpm.auth.google.attempt_window_seconds', 900));
        AuditLogger::record('auth.login_failed', 'user', $user?->id, array_filter(['method' => AuthMethods::GOOGLE, 'reason' => $reason, 'domain' => $domain]), null, outcome: 'failure', context: ['object_name' => $user instanceof User ? $user->name : 'Login Google']);
    }

    private function message(string $reason): string
    {
        return match ($reason) {
            'not_configured' => 'O login Google não está configurado neste ambiente.',
            'domain_not_allowed', 'not_workspace_account' => 'Use uma conta do Google Workspace da sua organização.',
            'email_not_verified' => 'O e-mail da conta Google não está verificado.',
            'token_expired' => 'A confirmação do Google expirou. Tente entrar novamente.',
            default => 'Não foi possível validar o login com o Google. Tente novamente.',
        };
    }
}
