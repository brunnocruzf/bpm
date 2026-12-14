<?php

namespace App\Http\Controllers\Api\V1;

use App\Forms\FieldCatalog;
use App\Forms\FormioSchema;
use App\Identity\EmployeeDirectory;
use App\Integrations\IntegrationUnavailable;
use App\Integrations\LookupAmbiguous;
use App\Integrations\LookupRunner;
use App\Support\ApiProblem;
use App\Support\SystemLabel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Consultas sob demanda para os formulários (AX e endpoints publicados no catálogo; o servidor reconsulta ao salvar). */
class LookupController extends ApiController
{
    use AuthorizesFormContext;

    public function show(Request $request, string $source, LookupRunner $lookups): JsonResponse
    {
        $def = FieldCatalog::lookupSources()[$source] ?? throw ApiProblem::notFound('Fonte de consulta inexistente.');
        $value = trim((string) $request->query('value', ''));
        if ($value === '' || mb_strlen($value) > 60) {
            throw ApiProblem::validation(['value' => ['Informe o valor a consultar.']]);
        }
        $instanceId = $this->authorizeContext($request, fn (array $components) => FormioSchema::usesLookupSource($components, $source));
        try {
            $result = $lookups->run($source, $value, $instanceId);
        } catch (LookupAmbiguous $e) {
            throw ApiProblem::validation(['value' => [$e->getMessage()]]);
        } catch (IntegrationUnavailable $e) {
            if ($e->reason === 'not_configured') {
                throw ApiProblem::unavailable("A consulta \"{$def['label']}\" não está ativa no momento. Avise o administrador das integrações; seus dados não foram perdidos.");
            }
            throw ApiProblem::unavailable(ucfirst(SystemLabel::the((string) ($def['system'] ?? SystemLabel::API))).' não respondeu. Tente novamente; seus dados não foram perdidos.');
        }

        return response()->json([
            'found' => $result !== null,
            'data' => $result !== null ? EmployeeDirectory::withoutUserRefs($source, $result) : (object) [],
            'source' => $source,
            'transport' => $lookups->transportName($source),
            'at' => now('UTC')->toIso8601String(),
        ]);
    }
}
