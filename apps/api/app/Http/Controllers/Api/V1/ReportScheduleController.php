<?php

namespace App\Http\Controllers\Api\V1;

use App\Authorization\Permissions;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Reports\ReportScheduler;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M16: relatórios agendados (reports.operational). Cada um vê e edita os que criou; o administrador, todos. */
class ReportScheduleController extends ApiController
{
    public function __construct(private readonly ReportScheduler $scheduler) {}

    public function index(): JsonResponse
    {
        $user = $this->authorized();
        $list = ReportSchedule::query()->when(! $user->isAdmin(), fn ($q) => $q->where('created_by', $user->id))->orderBy('name')->get();

        return response()->json(['data' => $list->map(fn ($s) => $this->scheduler->present($s, $user))->all()]);
    }

    /** Quem pode receber: contas ativas com reports.operational. */
    public function recipients(): JsonResponse
    {
        $this->authorized();
        $people = User::where('is_active', true)->orderBy('name')->get()->filter(fn (User $u) => ReportScheduler::eligible($u));

        return response()->json(['data' => $people->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'area' => $u->area])->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authorized();

        return response()->json($this->scheduler->present($this->scheduler->create($user, (array) $request->json()->all()), $user), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $this->authorized();

        return response()->json($this->scheduler->present($this->scheduler->update($user, $this->editable($id, $user), (array) $request->json()->all()), $user));
    }

    public function pause(string $id): JsonResponse
    {
        $user = $this->authorized();

        return response()->json($this->scheduler->present($this->scheduler->pause($user, $this->editable($id, $user), true), $user));
    }

    public function resume(string $id): JsonResponse
    {
        $user = $this->authorized();

        return response()->json($this->scheduler->present($this->scheduler->pause($user, $this->editable($id, $user), false), $user));
    }

    public function runs(string $id): JsonResponse
    {
        $user = $this->authorized();
        $schedule = $this->editable($id, $user);

        return response()->json([
            'schedule' => $this->scheduler->present($schedule, $user),
            'data' => $schedule->runs()->orderByDesc('scheduled_for')->limit(50)->get()->map(fn ($r) => $this->scheduler->presentRun($r))->all(),
        ]);
    }

    private function authorized(): User
    {
        $user = $this->user();
        if (! Permissions::allows($user, Permissions::REPORTS_OPERATIONAL)) {
            throw ApiProblem::forbidden('Agendar relatórios exige a permissão de relatórios operacionais.');
        }

        return $user;
    }

    private function editable(string $id, User $user): ReportSchedule
    {
        $schedule = ReportSchedule::find($id);
        if (! $schedule || ! ReportScheduler::canEdit($user, $schedule)) {
            throw ApiProblem::notFound('Agendamento não encontrado.');
        }

        return $schedule;
    }
}
