<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pedido de exclusão definitiva dos dados de um tenant arquivado: exige DOIS operadores diferentes (quem pede e quem aprova) e uma exportação
 * verificada. As linhas de tenant e tenant_domain e o audit_event nunca são apagados.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $status pending | approved | executed | cancelled
 */
class TenantPurgeRequest extends Model
{
    use HasUuids;

    protected $table = 'tenant_purge_request';

    protected $guarded = [];

    protected $casts = ['approved_at' => 'datetime', 'executed_at' => 'datetime'];
}
