<?php

use App\Http\Controllers\Api\V1\Admin\AiAgentSettingsController;
use App\Http\Controllers\Api\V1\Admin\AuditController;
use App\Http\Controllers\Api\V1\Admin\AuthProviderController;
use App\Http\Controllers\Api\V1\Admin\BackupController;
use App\Http\Controllers\Api\V1\Admin\CatalogAreaController;
use App\Http\Controllers\Api\V1\Admin\DecisionTableController;
use App\Http\Controllers\Api\V1\Admin\DirectoryController;
use App\Http\Controllers\Api\V1\Admin\GoogleDirectoryController;
use App\Http\Controllers\Api\V1\Admin\GroupMembershipController;
use App\Http\Controllers\Api\V1\Admin\IntegrationCatalogController;
use App\Http\Controllers\Api\V1\Admin\IntegrationLogController;
use App\Http\Controllers\Api\V1\Admin\NotificationController;
use App\Http\Controllers\Api\V1\Admin\PlatformTenantController;
use App\Http\Controllers\Api\V1\Admin\PublicAccessController;
use App\Http\Controllers\Api\V1\Admin\RoleMembershipController;
use App\Http\Controllers\Api\V1\Admin\SettingsController;
use App\Http\Controllers\Api\V1\Admin\UserManagementController;
use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\AiAgentController;
use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BusinessCalendarController;
use App\Http\Controllers\Api\V1\DefinitionController;
use App\Http\Controllers\Api\V1\DirectoryPeopleController;
use App\Http\Controllers\Api\V1\DocsAdminController;
use App\Http\Controllers\Api\V1\DocsController;
use App\Http\Controllers\Api\V1\DraftEditLockController;
use App\Http\Controllers\Api\V1\DraftHistoryController;
use App\Http\Controllers\Api\V1\DraftTestController;
use App\Http\Controllers\Api\V1\FlowController;
use App\Http\Controllers\Api\V1\FlowDocAccessController;
use App\Http\Controllers\Api\V1\FlowDocController;
use App\Http\Controllers\Api\V1\FlowDocEditLockController;
use App\Http\Controllers\Api\V1\FlowDocHistoryController;
use App\Http\Controllers\Api\V1\FlowDocRevisionController;
use App\Http\Controllers\Api\V1\FormPeopleController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InstanceCommentController;
use App\Http\Controllers\Api\V1\InstanceController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\MaintenanceController;
use App\Http\Controllers\Api\V1\MigrationController;
use App\Http\Controllers\Api\V1\NotificationCenterController;
use App\Http\Controllers\Api\V1\PackageController;
use App\Http\Controllers\Api\V1\PublicController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReportScheduleController;
use App\Http\Controllers\Api\V1\ResultsController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\ServiceApiController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\StageNotificationController;
use App\Http\Controllers\Api\V1\StartDraftController;
use App\Http\Controllers\Api\V1\TaskBatchController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TaskPassController;
use App\Http\Controllers\Api\V1\TaskReturnController;
use App\Http\Controllers\Api\V1\TestScenarioController;
use App\Http\Controllers\Api\V1\TourController;
use App\Http\Controllers\Api\V1\UserPhotoController;
use App\Http\Controllers\Api\V1\UserViewController;
use App\Http\Controllers\Api\V1\VersionDiffController;
use App\Http\Middleware\RequireIdentityProvider;
use App\Http\Middleware\SafeModeGate;
use App\Http\Middleware\ServiceAccountAuth;
use Illuminate\Support\Facades\Route;

/*
| API pública do produto (única superfície exposta). Base: /api/v1
| O Flowable REST nunca é exposto: somente Laravel/worker o acessam em rede interna.
*/
Route::prefix('v1')->group(function () {
    Route::get('health', [HealthController::class, 'live']);
    Route::get('ready', [HealthController::class, 'ready']);
    // Progresso da restauração: sem login, sem limite (o limitador usa o banco) e sem tocar no banco
    Route::get('maintenance', [MaintenanceController::class, 'show']);
    Route::get('dev/users', [SessionController::class, 'devUsers'])->middleware('throttle:30,1');
    // Contrato público com a versão da release em info.version (ADR-0023); fora de um build de release, a do arquivo
    Route::get('openapi.yaml', function () {
        $yaml = (string) file_get_contents(base_path('openapi.yaml'));
        $version = (string) config('bpm.version');
        if ($version !== 'dev') {
            $yaml = (string) preg_replace('/^(info:\R(?:[ \t]+.*\R)*?[ \t]+version:[ \t]*).*$/m', '${1}'.$version, $yaml, 1);
        }

        return response($yaml, 200, ['Content-Type' => 'application/yaml; charset=UTF-8']);
    });

    // Público (antes do login): identidade visual aplicada e parâmetros públicos do login. Sem segredos.
    Route::middleware('throttle:120,1')->group(function () {
        Route::get('public/branding', [PublicController::class, 'branding']);
        Route::get('public/branding/assets/{id}', [PublicController::class, 'brandingAsset'])->whereUuid('id');
        Route::get('public/auth-config', [PublicController::class, 'authConfig']);
        // Base de conhecimento (/docs): leitura pública, sem login. As rotas fixas vêm antes de {collection}.
        Route::prefix('docs')->controller(DocsController::class)->group(function () {
            Route::get('', 'home');
            Route::get('search', 'search');
            Route::get('assets/{id}', 'asset')->whereUuid('id');
            Route::get('{collection}', 'collection')->where('collection', '[a-z0-9-]+');
            Route::get('{collection}/{slug}', 'page')->where(['collection' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+']);
        });
    });

    // Login SuperAdmin (acesso de emergência): limite por rota + limite/bloqueio por usuário e IP no serviço.
    Route::post('auth/superadmin/login', [AuthController::class, 'superAdminLogin'])->middleware('throttle:20,1');
    Route::post('auth/google/login', [AuthController::class, 'googleLogin'])->middleware('throttle:20,1');
    Route::post('auth/google/logout', [AuthController::class, 'googleLogout'])->middleware('throttle:20,1');
    Route::post('auth/local/login', [AuthController::class, 'localLogin'])->middleware('throttle:20,1');
    Route::post('auth/local/logout', [AuthController::class, 'localCookieLogout'])->middleware('throttle:20,1');
    Route::post('auth/local/forgot-password', [AuthController::class, 'requestLocalPasswordReset'])->middleware('throttle:10,1');
    Route::post('auth/local/activate', [AuthController::class, 'activateLocalAccount'])->middleware('throttle:10,1');
    Route::post('auth/local/reset-password', [AuthController::class, 'resetLocalPassword'])->middleware('throttle:10,1');

    // Download por URL assinada de curta duração (sem bearer).
    Route::get('files/{attachment}', [AttachmentController::class, 'download'])->middleware('signed')->name('attachments.download');

    Route::get('public/openapi.json', fn () => response(file_get_contents(resource_path('public-api/openapi.json')), 200, [
        'Content-Type' => 'application/json',
        'X-Content-Type-Options' => 'nosniff',
    ]))->middleware('throttle:60,1');

    Route::prefix('public')->middleware(ServiceAccountAuth::class)
        ->controller(ServiceApiController::class)->group(function () {
            Route::post('flows/{key}/instances', 'start');
            Route::get('instances/{id}', 'show')->whereUuid('id');
            Route::get('instances/{id}/timeline', 'timeline')->whereUuid('id');
            Route::post('attachments', 'attach');
            Route::post('tasks/{id}/complete', 'complete')->whereUuid('id');
        });

    Route::middleware(['auth:api', 'throttle:api', SafeModeGate::class])->group(function () {
        Route::prefix('admin/api-access')->middleware('can:settings.manage')
            ->controller(PublicAccessController::class)->group(function () {
                Route::get('service-accounts', 'accounts');
                Route::post('service-accounts', 'createAccount');
                Route::patch('service-accounts/{id}', 'updateAccount')->whereUuid('id');
                Route::post('service-accounts/{id}/revoke', 'revokeAccount')->whereUuid('id');
                Route::get('webhook-subscriptions', 'subscriptions');
                Route::post('webhook-subscriptions', 'createSubscription');
                Route::patch('webhook-subscriptions/{id}', 'updateSubscription')->whereUuid('id');
                Route::get('webhook-deliveries', 'deliveries');
                Route::post('webhook-deliveries/{id}/retry', 'retryDelivery')->whereUuid('id');
            });
        Route::get('me', [SessionController::class, 'me']);
        Route::get('me/views', [UserViewController::class, 'index']);
        Route::post('me/views', [UserViewController::class, 'store']);
        Route::put('me/views/default', [UserViewController::class, 'setDefault']);
        Route::patch('me/views/{id}', [UserViewController::class, 'update'])->whereUuid('id');
        Route::delete('me/views/{id}', [UserViewController::class, 'destroy'])->whereUuid('id');
        Route::get('me/notifications', [NotificationCenterController::class, 'index']);
        Route::get('me/notifications/summary', [NotificationCenterController::class, 'summary']);
        Route::post('me/notifications/read', [NotificationCenterController::class, 'read']);
        // Tour guiado (ADR-0031): só a própria pessoa; nenhuma rota age em dado real
        Route::get('me/tour', [TourController::class, 'show']);
        Route::put('me/tour/progress', [TourController::class, 'progress'])->middleware('throttle:120,1');
        Route::post('me/tour/snooze', [TourController::class, 'snooze']);
        Route::post('me/tour/dismiss', [TourController::class, 'dismiss']);
        Route::post('me/tour/reset', [TourController::class, 'reset'])->middleware('throttle:20,1');
        Route::post('me/tour/example', [TourController::class, 'createExample'])->middleware('throttle:20,1');
        Route::delete('me/tour/example', [TourController::class, 'removeExample'])->middleware('throttle:20,1');
        Route::get('ai-agent/availability', [AiAgentController::class, 'generalAvailability']);
        Route::get('me/ai-agent/consent', [AiAgentController::class, 'consent']);
        Route::post('me/ai-agent/consent', [AiAgentController::class, 'accept']);
        Route::get('me/ai-agent/preferences', [AiAgentController::class, 'preferences']);
        Route::put('me/ai-agent/preferences', [AiAgentController::class, 'savePreferences']);
        Route::get('me/photo', [UserPhotoController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('meta', [SessionController::class, 'meta']);
        Route::get('business-calendars', [BusinessCalendarController::class, 'index']);
        Route::post('business-calendars', [BusinessCalendarController::class, 'store']);
        Route::put('business-calendars/default', [BusinessCalendarController::class, 'setDefault']);
        Route::patch('business-calendars/{id}', [BusinessCalendarController::class, 'update'])->whereUuid('id');
        Route::delete('business-calendars/{id}', [BusinessCalendarController::class, 'destroy'])->whereUuid('id');

        // Catálogo e fluxos
        Route::get('catalog/instance-flows', [FlowController::class, 'instanceFlows']);
        Route::get('catalog/processes', [FlowController::class, 'catalog']);
        Route::post('flows', [FlowController::class, 'store']);
        Route::post('flows/import/preview', [PackageController::class, 'preview'])->middleware('throttle:20,1');
        Route::post('flows/import/apply', [PackageController::class, 'apply'])->middleware('throttle:10,1');
        Route::post('flows/{key}/archive', [FlowController::class, 'archive']);
        Route::post('flows/{key}/unarchive', [FlowController::class, 'unarchive']);
        Route::put('flows/{key}/pin', [FlowController::class, 'pin']);
        Route::delete('flows/{key}/pin', [FlowController::class, 'unpin']);
        Route::get('flows/{key}', [FlowController::class, 'show']);
        Route::patch('flows/{key}', [FlowController::class, 'update']);
        Route::delete('flows/{key}', [FlowController::class, 'destroy'])->middleware('throttle:20,1');
        Route::get('flows/{key}/start-form', [InstanceController::class, 'startForm']);
        Route::get('flows/{key}/start-draft', [StartDraftController::class, 'show']);
        Route::put('flows/{key}/start-draft', [StartDraftController::class, 'save'])->middleware('throttle:60,1');
        Route::delete('flows/{key}/start-draft', [StartDraftController::class, 'destroy']);
        Route::get('flows/{key}/submissions', [ResultsController::class, 'index']);
        Route::get('form-library', [DefinitionController::class, 'formLibrary']);

        // Documentação de processos (N37): nunca publica, executa nem implanta no engine.
        Route::get('doc-flows', [FlowDocController::class, 'index']);
        Route::post('doc-flows', [FlowDocController::class, 'store']);
        Route::prefix('doc-flows/{key}')->group(function () {
            Route::get('/', [FlowDocController::class, 'show']);
            Route::patch('/', [FlowDocController::class, 'update']);
            Route::delete('/', [FlowDocController::class, 'destroy'])->middleware('throttle:20,1');
            Route::post('archive', [FlowDocController::class, 'archive']);
            Route::post('unarchive', [FlowDocController::class, 'unarchive']);
            Route::put('pin', [FlowDocController::class, 'pin']);
            Route::delete('pin', [FlowDocController::class, 'unpin']);
            Route::get('draft', [FlowDocController::class, 'draft']);
            Route::patch('draft', [FlowDocController::class, 'saveDraft']);
            Route::get('validation', [FlowDocController::class, 'validation']);
            Route::delete('orphans/{elementId}', [FlowDocController::class, 'discardOrphan']);
            Route::get('current', [FlowDocRevisionController::class, 'current']);
            Route::get('revisions', [FlowDocRevisionController::class, 'index']);
            Route::post('revisions', [FlowDocRevisionController::class, 'store'])->middleware('throttle:30,1');
            Route::get('revisions/{number}', [FlowDocRevisionController::class, 'show'])->whereNumber('number');
            Route::post('revisions/{number}/approve', [FlowDocRevisionController::class, 'approve'])->whereNumber('number')->middleware('throttle:30,1');
            Route::post('revisions/{number}/return', [FlowDocRevisionController::class, 'returnRevision'])->whereNumber('number')->middleware('throttle:30,1');
            Route::post('revisions/{number}/withdraw', [FlowDocRevisionController::class, 'withdraw'])->whereNumber('number')->middleware('throttle:30,1');
            Route::post('revisions/{number}/draft', [FlowDocRevisionController::class, 'draftFromRevision'])->whereNumber('number')->middleware('throttle:30,1');
            Route::get('compare', [FlowDocRevisionController::class, 'compare']);
            Route::get('pdf', [FlowDocRevisionController::class, 'pdf'])->middleware('throttle:20,1');
            Route::get('access', [FlowDocAccessController::class, 'show']);
            Route::put('access', [FlowDocAccessController::class, 'update'])->middleware('throttle:30,1');
            Route::get('edit-lock', [FlowDocEditLockController::class, 'show'])->defaults('v', '1');
            Route::post('edit-lock', [FlowDocEditLockController::class, 'acquire'])->defaults('v', '1');
            Route::delete('edit-lock', [FlowDocEditLockController::class, 'destroy'])->defaults('v', '1');
            Route::post('edit-lock/watch', [FlowDocEditLockController::class, 'watch'])->defaults('v', '1');
            Route::post('edit-lock/renew', [FlowDocEditLockController::class, 'renew'])->defaults('v', '1');
            Route::post('edit-lock/release', [FlowDocEditLockController::class, 'release'])->defaults('v', '1');
            Route::get('people/{userId}/photo', [FlowDocEditLockController::class, 'photo'])->defaults('v', '1')->whereUuid('userId');
            Route::get('history', [FlowDocHistoryController::class, 'index'])->defaults('v', '1');
            Route::get('history/undo-state', [FlowDocHistoryController::class, 'undoState'])->defaults('v', '1');
            Route::get('history/{id}', [FlowDocHistoryController::class, 'showDoc'])->whereUuid('id');
            Route::get('history/{id}/restore-preview', [FlowDocHistoryController::class, 'restorePreviewDoc'])->whereUuid('id');
            Route::post('history/{id}/undo', [FlowDocHistoryController::class, 'undoDoc'])->whereUuid('id');
            Route::post('history/{id}/restore', [FlowDocHistoryController::class, 'restoreDoc'])->whereUuid('id');
        });

        // Definições / versões (designer)
        Route::get('definitions/{key}/versions', [DefinitionController::class, 'versions']);
        Route::post('definitions/{key}/versions', [DefinitionController::class, 'createDraft']);
        Route::get('definitions/{key}/migrations', [MigrationController::class, 'index']);
        Route::get('definitions/{key}/migrations/{id}', [MigrationController::class, 'show'])->whereUuid('id');
        Route::post('definitions/{key}/migrations/{id}/undo', [MigrationController::class, 'undo'])->whereUuid('id')->middleware('throttle:10,1');
        Route::post('definitions/{key}/migrations/{id}/retry', [MigrationController::class, 'retry'])->whereUuid('id')->middleware('throttle:10,1');
        Route::get('definitions/{key}/test-scenarios', [TestScenarioController::class, 'index']);
        Route::post('definitions/{key}/test-scenarios', [TestScenarioController::class, 'store'])->middleware('throttle:30,1');
        Route::post('definitions/{key}/test-scenarios/run', [TestScenarioController::class, 'run'])->middleware('throttle:10,1');
        Route::post('definitions/{key}/test-scenarios/{id}/accept', [TestScenarioController::class, 'accept'])->whereUuid('id');
        Route::delete('definitions/{key}/test-scenarios/{id}', [TestScenarioController::class, 'destroy'])->whereUuid('id');
        Route::prefix('definitions/{key}/versions/{version}')->whereNumber('version')->group(function () {
            Route::get('/', [DefinitionController::class, 'show']);
            Route::patch('settings', [DefinitionController::class, 'updateSettings']);
            Route::get('package', [PackageController::class, 'export'])->middleware('throttle:20,1');
            Route::get('migration-check', [MigrationController::class, 'check']);
            Route::get('diff', [VersionDiffController::class, 'show']);
            Route::get('diff.pdf', [VersionDiffController::class, 'pdf'])->middleware('throttle:20,1');
            Route::get('edit-lock', [DraftEditLockController::class, 'show']);
            Route::post('edit-lock', [DraftEditLockController::class, 'acquire']);
            Route::delete('edit-lock', [DraftEditLockController::class, 'destroy']);
            Route::post('edit-lock/watch', [DraftEditLockController::class, 'watch']);
            Route::post('edit-lock/renew', [DraftEditLockController::class, 'renew']);
            Route::post('edit-lock/release', [DraftEditLockController::class, 'release']);
            Route::get('people/{userId}/photo', [DraftEditLockController::class, 'photo'])->whereUuid('userId');
            Route::get('tests', [DraftTestController::class, 'index']);
            Route::post('tests', [DraftTestController::class, 'store'])->middleware('throttle:20,1');
            Route::delete('tests', [DraftTestController::class, 'destroyAll']);
            Route::get('history', [DraftHistoryController::class, 'index']);
            Route::get('history/undo-state', [DraftHistoryController::class, 'undoState']);
            Route::get('history/{id}', [DraftHistoryController::class, 'show'])->whereUuid('id');
            Route::get('history/{id}/restore-preview', [DraftHistoryController::class, 'restorePreview'])->whereUuid('id');
            Route::post('history/{id}/undo', [DraftHistoryController::class, 'undo'])->whereUuid('id');
            Route::post('history/{id}/restore', [DraftHistoryController::class, 'restore'])->whereUuid('id');
            // Agente de BPMN (ADR-0030, F2): conversa e proposta; só o autor vê a própria conversa
            Route::get('ai-agent/availability', [AiAgentController::class, 'availability']);
            Route::get('ai-agent/conversations', [AiAgentController::class, 'index']);
            Route::post('ai-agent/conversations', [AiAgentController::class, 'store'])->middleware('throttle:30,1');
            Route::get('ai-agent/conversations/{id}', [AiAgentController::class, 'show'])->whereUuid('id');
            Route::delete('ai-agent/conversations/{id}', [AiAgentController::class, 'cancel'])->whereUuid('id');
            Route::post('ai-agent/conversations/{id}/apply', [AiAgentController::class, 'apply'])->whereUuid('id');
            Route::post('ai-agent/conversations/{id}/discard', [AiAgentController::class, 'discard'])->whereUuid('id');
            Route::delete('/', [DefinitionController::class, 'discardDraft'])->middleware('throttle:20,1');
            Route::post('stages', [DefinitionController::class, 'addStage']);
            Route::put('stages-order', [DefinitionController::class, 'reorderStages']);
            Route::patch('stages/{stageKey}', [DefinitionController::class, 'updateStage']);
            Route::delete('stages/{stageKey}', [DefinitionController::class, 'deleteStage']);
            Route::put('stages/{stageKey}/transitions', [DefinitionController::class, 'setTransitions']);
            Route::get('forms/{formKey}', [DefinitionController::class, 'showForm']);
            Route::put('forms/{formKey}', [DefinitionController::class, 'saveForm']);
            Route::post('forms/{formKey}/copy-from', [DefinitionController::class, 'copyForm']);
            Route::get('bpmn', [DefinitionController::class, 'bpmn']);
            Route::post('bpmn/import', [DefinitionController::class, 'importBpmn']);
            Route::post('validate', [DefinitionController::class, 'validateVersion']);
            Route::post('publish', [DefinitionController::class, 'publish']);
            Route::get('stages/{stageKey}/notification-preview', [StageNotificationController::class, 'preview']);
            Route::post('stages/{stageKey}/notification-test', [StageNotificationController::class, 'test'])->middleware('throttle:10,1');
        });

        // Testar rascunho (solicitações is_test, isoladas das reais)
        Route::prefix('draft-tests/{id}')->whereUuid('id')->group(function () {
            Route::get('/', [DraftTestController::class, 'show']);
            Route::delete('/', [DraftTestController::class, 'destroy']);
            Route::post('start', [DraftTestController::class, 'start'])->middleware('throttle:30,1');
            Route::post('tasks/{taskId}/complete', [DraftTestController::class, 'complete'])->whereUuid('taskId');
            Route::post('stop', [DraftTestController::class, 'stop']);
            Route::get('emails/{emailId}', [DraftTestController::class, 'email'])->whereUuid('emailId');
            Route::post('ax/{jobId}/resolve', [DraftTestController::class, 'resolveIntegration'])->where('jobId', '[A-Za-z0-9\-_.:]{1,80}');
            Route::post('ax/{jobId}/fail', [DraftTestController::class, 'failIntegration'])->where('jobId', '[A-Za-z0-9\-_.:]{1,80}');
            Route::post('advance-timer', [DraftTestController::class, 'advanceTimer']);
        });

        // Instâncias
        Route::post('process-instances', [InstanceController::class, 'store'])->middleware('throttle:30,1');
        Route::get('process-instances', [InstanceController::class, 'index']);
        Route::get('process-instances/metrics', [InstanceController::class, 'metrics']);
        Route::get('process-instances/performance', [InstanceController::class, 'performance']);
        Route::get('process-instances/{id}', [InstanceController::class, 'show'])->whereUuid('id');
        Route::get('process-instances/{id}/timeline', [InstanceController::class, 'timeline'])->whereUuid('id');
        Route::get('process-instances/{id}/approvals', [InstanceController::class, 'approvals'])->whereUuid('id');
        Route::get('process-instances/{id}/comments', [InstanceCommentController::class, 'index'])->whereUuid('id');
        Route::post('process-instances/{id}/comments', [InstanceCommentController::class, 'store'])->whereUuid('id')->middleware('throttle:30,1');
        Route::post('process-instances/{id}/comments/{commentId}/hide', [InstanceCommentController::class, 'hide'])->whereUuid('id')->whereUuid('commentId');
        Route::post('process-instances/{id}/cancel', [InstanceController::class, 'cancel'])->whereUuid('id')->middleware('throttle:20,1');
        Route::get('submissions/{id}', [ResultsController::class, 'show'])->whereUuid('id');
        Route::post('process-instances/{id}/reports', [ReportController::class, 'storeForInstance'])->whereUuid('id')->middleware('throttle:20,1');

        // Relatórios (geração assíncrona; download sempre autorizado pelo Laravel)
        Route::get('reports/catalog', [ReportController::class, 'catalog']);
        Route::get('reports', [ReportController::class, 'index']);
        Route::post('reports', [ReportController::class, 'store'])->middleware('throttle:20,1');
        Route::get('reports/{id}', [ReportController::class, 'show'])->whereUuid('id');
        Route::get('reports/{id}/download', [ReportController::class, 'download'])->whereUuid('id')->middleware('throttle:60,1');

        // Relatórios agendados (M16): reports.operational; edita quem criou ou o administrador
        Route::prefix('report-schedules')->controller(ReportScheduleController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('recipients', 'recipients');
            Route::post('/', 'store')->middleware('throttle:20,1');
            Route::put('{id}', 'update')->whereUuid('id')->middleware('throttle:30,1');
            Route::post('{id}/pause', 'pause')->whereUuid('id');
            Route::post('{id}/resume', 'resume')->whereUuid('id');
            Route::get('{id}/runs', 'runs')->whereUuid('id');
        });

        // Busca global (M11): só o que a pessoa pode ver
        Route::get('search', [SearchController::class, 'index'])->middleware('throttle:60,1');

        // Tarefas
        Route::get('tasks', [TaskController::class, 'index']);
        Route::post('tasks/batch', [TaskBatchController::class, 'store'])->middleware('throttle:20,1');
        Route::prefix('tasks/{id}')->whereUuid('id')->group(function () {
            Route::get('/', [TaskController::class, 'show']);
            Route::post('claim', [TaskController::class, 'claim']);
            Route::post('release', [TaskController::class, 'release']);
            Route::post('reassign', [TaskController::class, 'reassign']);
            Route::get('colleagues', [TaskPassController::class, 'colleagues']);
            Route::post('pass', [TaskPassController::class, 'pass'])->middleware('throttle:30,1');
            Route::get('return-targets', [TaskReturnController::class, 'targets']);
            Route::post('return', [TaskReturnController::class, 'store'])->middleware('throttle:20,1');
            Route::put('draft', [TaskController::class, 'saveDraft']);
            Route::post('complete', [TaskController::class, 'complete']);
            Route::post('actions/{actionId}/complete', [TaskController::class, 'completeAction'])->whereUuid('actionId');
        });

        // Anexos e consultas AX
        Route::post('attachments', [AttachmentController::class, 'store'])->middleware('throttle:60,1');
        Route::get('attachments/{id}/url', [AttachmentController::class, 'url'])->whereUuid('id');
        Route::get('lookups/{source}', [LookupController::class, 'show'])->middleware('throttle:120,1');
        Route::get('form-people', [FormPeopleController::class, 'index'])->middleware('throttle:120,1');
        Route::get('directory/people', [DirectoryPeopleController::class, 'index'])->middleware('throttle:120,1'); // editor de fluxos: visibilidade da etapa (ADR-0029) e controle de acesso de documentos (N37)

        // Administração
        Route::get('admin/integrations', [AdminController::class, 'integrations']);

        // Catálogo de integrações REST (settings.manage): conexões, importação OpenAPI, endpoints, vínculos, execuções
        Route::prefix('admin/integrations')->controller(IntegrationCatalogController::class)->group(function () {
            Route::get('connections', 'connections');
            Route::post('connections', 'storeConnection')->middleware('throttle:20,1');
            Route::put('connections/{id}', 'updateConnection')->whereUuid('id')->middleware('throttle:30,1');
            Route::post('connections/{id}/test', 'testConnection')->whereUuid('id')->middleware('throttle:10,1');
            Route::post('connections/{id}/openapi/preview', 'openApiPreview')->whereUuid('id')->middleware('throttle:10,1');
            Route::post('connections/{id}/openapi/apply', 'openApiApply')->whereUuid('id')->middleware('throttle:10,1');
            Route::get('endpoints', 'endpoints');
            Route::post('endpoints', 'storeEndpoint')->middleware('throttle:30,1');
            Route::post('endpoints/infer', 'inferResponse')->middleware('throttle:30,1');
            Route::get('endpoints/{id}', 'showEndpoint')->whereUuid('id');
            Route::put('endpoints/{id}', 'updateEndpoint')->whereUuid('id')->middleware('throttle:60,1');
            Route::delete('endpoints/{id}', 'deleteEndpoint')->whereUuid('id');
            Route::post('endpoints/{id}/test', 'testEndpoint')->whereUuid('id')->middleware('throttle:20,1');
            Route::get('bindings', 'bindings');
            Route::post('bindings', 'storeBinding')->middleware('throttle:30,1');
            Route::put('bindings/{operation}', 'saveBinding')->where('operation', '[A-Za-z][A-Za-z0-9_.:]{1,59}')->middleware('throttle:60,1');
            Route::delete('bindings/{operation}', 'deleteBinding')->where('operation', '[A-Za-z][A-Za-z0-9_.:]{1,59}');
            Route::get('executions', 'executions');
            Route::get('executions/{id}', 'execution')->whereUuid('id');
            Route::post('executions/{id}/reconcile', 'reconcileExecution')->whereUuid('id');
        });
        Route::get('admin/engine-commands', [AdminController::class, 'commands']);
        Route::post('admin/engine-commands/{id}/retry', [AdminController::class, 'retryCommand'])->whereUuid('id');
        // Console da plataforma (só SuperAdmin): tenants e domínios pela interface
        Route::get('platform/exports/{exportId}/download', [PlatformTenantController::class, 'downloadExport'])->whereUuid('exportId');
        Route::post('platform/purge/{purgeId}/approve', [PlatformTenantController::class, 'approvePurge'])->whereUuid('purgeId');
        Route::post('platform/purge/{purgeId}/execute', [PlatformTenantController::class, 'executePurge'])->whereUuid('purgeId');
        Route::prefix('platform/support-access')->controller(PlatformTenantController::class)->group(function () {
            Route::get('/', 'supportIndex');
            Route::post('{accessId}/approve', 'supportApprove')->whereUuid('accessId');
            Route::post('{accessId}/reject', 'supportReject')->whereUuid('accessId');
            Route::post('{accessId}/revoke', 'supportRevoke')->whereUuid('accessId');
        });
        Route::prefix('platform/tenants')->controller(PlatformTenantController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('{id}', 'show')->whereUuid('id');
            Route::patch('{id}', 'update')->whereUuid('id');
            Route::post('{id}/status', 'status')->whereUuid('id');
            Route::post('{id}/domains', 'storeDomain')->whereUuid('id');
            Route::patch('{id}/domains/{domainId}', 'updateDomain')->whereUuid(['id', 'domainId']);
            Route::post('{id}/domains/{domainId}/release', 'releaseDomain')->whereUuid(['id', 'domainId']);
            Route::get('{id}/domains/{domainId}/dns', 'dns')->whereUuid(['id', 'domainId']);
            Route::post('{id}/domains/{domainId}/ingress', 'ingress')->whereUuid(['id', 'domainId']);
            Route::get('{id}/usage', 'usage')->whereUuid('id');
            Route::get('{id}/exports', 'exports')->whereUuid('id');
            Route::post('{id}/exports', 'storeExport')->whereUuid('id');
            Route::get('{id}/purge', 'purgeRequests')->whereUuid('id');
            Route::post('{id}/purge', 'requestPurge')->whereUuid('id');
            Route::post('{id}/support-access', 'supportRequest')->whereUuid('id');
            Route::post('{id}/first-admin', 'storeFirstAdmin')->whereUuid('id');
            Route::get('{id}/integration', 'integration')->whereUuid('id');
            Route::put('{id}/integration', 'saveIntegration')->whereUuid('id');
            Route::get('{id}/identity-providers', 'identityProviders')->whereUuid('id');
            Route::post('{id}/identity-providers', 'storeIdentityProvider')->whereUuid('id');
            Route::delete('{id}/identity-providers/{providerId}', 'destroyIdentityProvider')->whereUuid(['id', 'providerId']);
        });

        Route::get('admin/groups', [AdminController::class, 'groups']);
        Route::post('admin/groups', [AdminController::class, 'storeGroup']);
        Route::patch('admin/groups/{key}', [AdminController::class, 'updateGroup']);
        Route::delete('admin/groups/{key}', [AdminController::class, 'deleteGroup']);
        Route::post('admin/groups/{key}/archive', [AdminController::class, 'archiveGroup']);
        Route::post('admin/groups/{key}/unarchive', [AdminController::class, 'unarchiveGroup']);
        Route::get('admin/users', [AdminController::class, 'users']);
        Route::get('admin/managed-users/{id}/photo', [UserPhotoController::class, 'show'])->whereUuid('id');
        Route::post('admin/managed-users/{id}/photo/refresh', [UserPhotoController::class, 'refresh'])->whereUuid('id')->middleware('throttle:20,1');
        Route::get('admin/managed-users/facets', [UserManagementController::class, 'facets']);
        Route::get('admin/managed-users/{id}/activity', [UserManagementController::class, 'activity'])->whereUuid('id');
        Route::get('admin/managed-users', [UserManagementController::class, 'index']);
        Route::post('admin/managed-users', [UserManagementController::class, 'store']);
        Route::get('admin/managed-users/{id}', [UserManagementController::class, 'show'])->whereUuid('id');
        Route::patch('admin/managed-users/{id}', [UserManagementController::class, 'update'])->whereUuid('id');
        Route::post('admin/managed-users/{id}/invitation', [UserManagementController::class, 'resendInvitation'])->whereUuid('id');
        Route::get('admin/roles', [UserManagementController::class, 'roles']);
        Route::get('admin/roles/{roleKey}/users', [RoleMembershipController::class, 'index']);
        Route::post('admin/roles/{roleKey}/users', [RoleMembershipController::class, 'store']);
        Route::delete('admin/roles/{roleKey}/users/{userId}', [RoleMembershipController::class, 'destroy'])->whereUuid('userId');
        Route::get('admin/groups/{key}/members', [GroupMembershipController::class, 'index']);
        Route::post('admin/groups/{key}/members', [GroupMembershipController::class, 'store']);
        Route::delete('admin/groups/{key}/members/{userId}', [GroupMembershipController::class, 'destroy'])->whereUuid('userId');
        Route::get('admin/groups/{key}/entra-members', [GroupMembershipController::class, 'entraMembers'])->middleware(RequireIdentityProvider::class.':entra');
        Route::post('admin/groups/{key}/members/import-entra', [GroupMembershipController::class, 'importEntra'])->middleware(['throttle:10,1', RequireIdentityProvider::class.':entra']);
        Route::put('admin/groups/{key}/exclusions/{userId}', [GroupMembershipController::class, 'exclude'])->whereUuid('userId');
        Route::delete('admin/groups/{key}/exclusions/{userId}', [GroupMembershipController::class, 'restore'])->whereUuid('userId');

        Route::get('admin/catalog/areas', [CatalogAreaController::class, 'index']);
        Route::get('admin/catalog/areas/{area}/flows', [CatalogAreaController::class, 'flows']);
        Route::delete('admin/catalog/areas/{area}', [CatalogAreaController::class, 'destroy']);
        Route::patch('admin/catalog/areas/{area}', [CatalogAreaController::class, 'update']);

        // Configurações (settings.manage). Segredos são somente escrita.
        Route::prefix('admin/settings')->group(function () {
            $slug = 'branding|entra/auth|entra/directory-sync|identity/provider|google/auth|google/directory|email|audit-retention|reports|attachments-storage|categories|backups|publishing|form-packages|teams';
            // Autenticação (ADR-0043): escolha do provedor (só aceita provedor validado e ativado) e login Google
            Route::put('identity/provider', [AuthProviderController::class, 'updateProvider'])->middleware('throttle:10,1');
            Route::post('google/auth/validate', [AuthProviderController::class, 'validateGoogle'])->middleware('throttle:10,1');
            Route::post('google/auth/token-test', [AuthProviderController::class, 'googleTokenTest'])->middleware('throttle:10,1');
            Route::post('google/auth/activate', [AuthProviderController::class, 'activateGoogle']);
            Route::post('google/auth/deactivate', [AuthProviderController::class, 'deactivateGoogle']);
            Route::post('google/directory/test', [GoogleDirectoryController::class, 'testConnection'])->middleware('throttle:10,1');
            Route::get('/', [SettingsController::class, 'index']);
            Route::post('branding/assets', [SettingsController::class, 'uploadAsset'])->middleware('throttle:20,1');
            Route::get('branding/assets/{id}', [SettingsController::class, 'previewAsset'])->whereUuid('id');
            Route::post('branding/reset', [SettingsController::class, 'resetBranding']);
            Route::post('teams/test', [SettingsController::class, 'testTeams'])->middleware('throttle:10,1');
            // Agente de BPMN (ADR-0030, F1): contrato próprio, sem o envelope genérico das outras configurações
            Route::get('ai-agent', [AiAgentSettingsController::class, 'get']);
            Route::put('ai-agent', [AiAgentSettingsController::class, 'update'])->middleware('throttle:30,1');
            Route::post('ai-agent/test', [AiAgentSettingsController::class, 'test'])->middleware('throttle:10,1');
            Route::get('ai-agent/usage', [AiAgentSettingsController::class, 'usage']);
            Route::get('ai-agent/metrics', [AiAgentSettingsController::class, 'metrics']);
            Route::post('entra/auth/validate', [SettingsController::class, 'validateEntraAuth'])->middleware('throttle:10,1');
            Route::post('entra/auth/token-test', [SettingsController::class, 'tokenTest'])->middleware('throttle:10,1');
            Route::post('entra/auth/activate', [SettingsController::class, 'activateEntraAuth']);
            Route::post('entra/auth/deactivate', [SettingsController::class, 'deactivateEntraAuth']);
            Route::post('entra/directory-sync/test', [SettingsController::class, 'testDirectory'])->middleware('throttle:10,1');
            Route::post('email/test-connection', [SettingsController::class, 'testEmailConnection'])->middleware('throttle:10,1');
            Route::post('email/preview-template', [SettingsController::class, 'previewEmailTemplate'])->middleware('throttle:30,1');
            Route::post('email/test', [SettingsController::class, 'sendTestEmail'])->middleware('throttle:10,1');
            Route::get('email/test/{id}', [SettingsController::class, 'testEmailStatus'])->whereUuid('id');
            Route::post('attachments-storage/test', [SettingsController::class, 'testAttachmentStorage'])->middleware('throttle:10,1');
            Route::post('attachments-storage/activate', [SettingsController::class, 'activateAttachmentStorage']);
            Route::post('attachments-storage/deactivate', [SettingsController::class, 'deactivateAttachmentStorage']);
            Route::get('attachments-storage/usage', [SettingsController::class, 'attachmentStorageUsage']);
            Route::post('backups/test', [SettingsController::class, 'testBackupDestination'])->middleware('throttle:10,1');
            Route::post('reports/carbone-health', [SettingsController::class, 'carboneHealth'])->middleware('throttle:10,1');
            // log das integrações: testes, configuração, entregas de e-mail, importação e acessos Entra
            Route::get('logs/{area}', [IntegrationLogController::class, 'index'])->where('area', 'email|entra|storage|backup')->middleware('throttle:60,1');
            Route::get('{slug}', [SettingsController::class, 'get'])->where('slug', $slug);
            Route::put('{slug}', [SettingsController::class, 'update'])->where('slug', $slug)->middleware('throttle:30,1');
        });

        // Backup e recuperação (settings.manage). O servidor executa pelo agente; aqui só entram pedidos de tipo fixo.
        Route::prefix('admin/backups')->group(function () {
            $backup = '\d{8}T\d{6}Z-[a-z0-9]{8}';
            Route::get('/', [BackupController::class, 'index']);
            Route::post('/', [BackupController::class, 'store'])->middleware('throttle:10,1');
            Route::get('status', [BackupController::class, 'status']);
            Route::get('jobs', [BackupController::class, 'jobs']);
            Route::get('jobs/{id}', [BackupController::class, 'job'])->whereUuid('id');
            Route::post('catalog/sync', [BackupController::class, 'syncCatalog'])->middleware('throttle:10,1');
            Route::post('recovery-key', [BackupController::class, 'generateKey'])->middleware('throttle:10,1');
            Route::post('recovery-key/confirm', [BackupController::class, 'confirmKey'])->middleware('throttle:10,1');
            Route::get('safe-mode', [BackupController::class, 'safeMode']);
            Route::post('safe-mode/release', [BackupController::class, 'release'])->middleware('throttle:10,1');
            Route::post('safe-mode/undo', [BackupController::class, 'undo'])->middleware('throttle:10,1');
            Route::post('{id}/restore', [BackupController::class, 'restore'])->where('id', $backup)->middleware('throttle:10,1');
            Route::post('{id}/restore-test', [BackupController::class, 'restoreTest'])->where('id', $backup)->middleware('throttle:10,1');
            Route::post('{id}/copy-to-azure', [BackupController::class, 'copyToAzure'])->where('id', $backup)->middleware('throttle:10,1');
            Route::delete('{id}', [BackupController::class, 'destroy'])->where('id', $backup)->middleware('throttle:10,1');
        });

        // Importação do diretório Google Workspace (ADR-0044; execução no worker, nunca no browser): só com o Google como provedor
        Route::prefix('admin/google')->middleware(RequireIdentityProvider::class.':google')->group(function () {
            Route::post('sync/preview', [GoogleDirectoryController::class, 'preview'])->middleware('throttle:10,1');
            Route::post('sync/run', [GoogleDirectoryController::class, 'run'])->middleware('throttle:10,1');
            Route::get('sync/runs', [GoogleDirectoryController::class, 'runs']);
            Route::get('sync/runs/{id}', [GoogleDirectoryController::class, 'showRun'])->whereUuid('id');
            Route::get('groups', [GoogleDirectoryController::class, 'groups']);
            Route::get('mappings', [GoogleDirectoryController::class, 'mappings']);
            Route::post('mappings', [GoogleDirectoryController::class, 'storeMapping']);
            Route::patch('mappings/{id}', [GoogleDirectoryController::class, 'updateMapping'])->whereUuid('id');
            Route::delete('mappings/{id}', [GoogleDirectoryController::class, 'deleteMapping'])->whereUuid('id');
        });

        // Sincronização do diretório Entra (execução no worker, nunca no browser)
        Route::prefix('admin/entra')->middleware(RequireIdentityProvider::class.':entra')->group(function () {
            Route::post('sync/preview', [DirectoryController::class, 'preview'])->middleware('throttle:10,1');
            Route::post('sync/run', [DirectoryController::class, 'run'])->middleware('throttle:10,1');
            Route::get('sync/runs', [DirectoryController::class, 'runs']);
            Route::get('sync/runs/{id}', [DirectoryController::class, 'showRun'])->whereUuid('id');
            Route::get('groups', [DirectoryController::class, 'groups']);
            Route::get('mappings', [DirectoryController::class, 'mappings']);
            Route::post('mappings', [DirectoryController::class, 'storeMapping']);
            Route::patch('mappings/{id}', [DirectoryController::class, 'updateMapping'])->whereUuid('id');
            Route::delete('mappings/{id}', [DirectoryController::class, 'deleteMapping'])->whereUuid('id');
        });

        // Auditoria (audit.read / audit.export). Não há rotas de alteração ou exclusão.
        Route::get('admin/audit-events', [AuditController::class, 'index']);
        Route::get('admin/audit-events/catalog', [AuditController::class, 'catalog']);
        Route::get('admin/audit-events/export', [AuditController::class, 'export'])->middleware('throttle:5,1');
        Route::get('admin/audit-events/{id}', [AuditController::class, 'show'])->whereUuid('id');

        // Notificações (processes.manage): entregas, dead-letter e reprocessamento
        Route::get('admin/notifications', [NotificationController::class, 'index']);
        Route::post('admin/notifications/{id}/retry', [NotificationController::class, 'retry'])->whereUuid('id');

        // Base de conhecimento (/docs): escrita só para Bpm.Admin (docs.manage); a leitura é pública, acima
        Route::prefix('docs')->controller(DocsAdminController::class)->middleware('throttle:60,1')->group(function () {
            Route::post('collections', 'createCollection');
            Route::patch('collections/{collection}', 'updateCollection');
            Route::delete('collections/{collection}', 'deleteCollection');
            Route::post('assets', 'uploadAsset');
            Route::put('shortcuts', 'saveShortcuts');
            Route::post('{collection}/pages', 'createPage');
            Route::patch('{collection}/{slug}', 'movePage');
            Route::delete('{collection}/{slug}', 'deletePage');
            Route::get('{collection}/{slug}/draft', 'draft');
            Route::put('{collection}/{slug}/draft', 'saveDraft')->middleware('throttle:240,1');
            Route::delete('{collection}/{slug}/draft', 'discardDraft');
            Route::post('{collection}/{slug}/publish', 'publish');
            Route::get('{collection}/{slug}/versions', 'versions');
            Route::get('{collection}/{slug}/versions/{n}', 'version')->whereNumber('n');
            Route::post('{collection}/{slug}/versions/{n}/restore', 'restore')->whereNumber('n');
        });

        // Regras de decisão editáveis (N13, processes.manage)
        Route::prefix('admin/decision-tables')->controller(DecisionTableController::class)->group(function () {
            Route::get('', 'index');
            Route::post('', 'store')->middleware('throttle:30,1');
            Route::get('{id}', 'show')->whereUuid('id');
            Route::put('{id}/draft', 'saveDraft')->whereUuid('id')->middleware('throttle:120,1');
            Route::delete('{id}/draft', 'discardDraft')->whereUuid('id');
            Route::delete('{id}', 'destroy')->whereUuid('id');
            Route::post('{id}/test', 'test')->whereUuid('id')->middleware('throttle:120,1');
            Route::get('{id}/publish-diff', 'publishDiff')->whereUuid('id');
            Route::post('{id}/publish', 'publish')->whereUuid('id')->middleware('throttle:20,1');
            Route::get('{id}/versions', 'versions')->whereUuid('id');
            Route::get('{id}/versions/{version}', 'version')->whereUuid('id')->whereNumber('version');
            Route::get('{id}/usages', 'usages')->whereUuid('id');
        });

        // Modelos de relatório (reports.templates)
        Route::get('admin/report-templates', [ReportController::class, 'templates']);
        Route::post('admin/report-templates', [ReportController::class, 'storeTemplate'])->middleware('throttle:10,1');
        Route::post('admin/report-templates/{id}/activate', [ReportController::class, 'activateTemplate'])->whereUuid('id');
    });
});
