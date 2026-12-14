<?php

namespace App\Http\Middleware;

use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Tenancy\TenancyConfig;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O tenant vem SEMPRE do Host (ResolveTenant), nunca do cliente. Com a multiempresa ligada, qualquer tenant informado em query, corpo ou
 * cabeçalho que divirja do contexto é recusado com resposta genérica e vira evento de auditoria de severidade alta: a tentativa é sinal,
 * não é "corrigida em silêncio" (roadmap, seção 10).
 */
class RejectForeignTenantInput
{
    private const FIELDS = ['tenant_id', 'tenantId'];

    private const HEADERS = ['X-Tenant-Id', 'X-Tenant'];

    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! TenancyConfig::fromConfig()->enabled || ! $this->context->has()) {
            return $next($request);
        }
        $own = $this->context->id();
        $sent = [];
        foreach (self::FIELDS as $field) {
            $value = $request->input($field);
            if (is_string($value) && $value !== '') {
                $sent[$field] = $value;
            }
        }
        foreach (self::HEADERS as $header) {
            $value = $request->header($header);
            if (is_string($value) && $value !== '') {
                $sent[$header] = $value;
            }
        }
        foreach ($sent as $name => $value) {
            if (strcasecmp($value, $own) !== 0) {
                AuditLogger::record('security.tenant_mismatch', 'tenant', $own, ['field' => $name, 'path' => '/'.ltrim($request->path(), '/')], outcome: 'denied');
                throw ApiProblem::forbidden();
            }
        }

        return $next($request);
    }
}
