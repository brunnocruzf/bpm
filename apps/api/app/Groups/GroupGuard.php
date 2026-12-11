<?php

namespace App\Groups;

use App\Models\BpmGroup;
use App\Models\User;
use App\Support\ApiProblem;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Bloqueio da remoção de associação (membro, vínculo do Entra ou mapeamento) que deixaria uma etapa em operação
 * sem ninguém para executar a tarefa (409 group_last_responsible).
 *
 * Uso: dentro de uma transação, guarded() trava as linhas dos grupos, conta quem está apto antes, executa a mudança
 * e confere depois. Assim valem todas as origens de associação (manual, importação do Entra, token, sincronização e
 * mapeamento), porque a conferência lê o acesso efetivo já recalculado; e a recusa desfaz a mudança inteira.
 *
 * Apto (D2 da revisão de produto) segue o critério do motor ao atribuir: conta ativa e habilitada, com o papel de
 * executar tarefas e no grupo (AssignmentResolver::hasOtherWorker).
 */
final class GroupGuard
{
    public function __construct(private readonly GroupUsage $usage) {}

    /**
     * @template T
     *
     * @param  list<string>|null  $keys  grupos afetados; null = todos (mapeamento, que pode mexer em vários)
     * @param  Closure(): T  $change
     * @param  Closure(BpmGroup, array<string,mixed>): string  $message  texto da recusa para o grupo e o primeiro uso em operação
     * @return T
     */
    public function guarded(?array $keys, Closure $change, Closure $message): mixed
    {
        return DB::transaction(function () use ($keys, $change, $message) {
            BpmGroup::query()->when($keys !== null, fn ($q) => $q->whereIn('key', $keys))->orderBy('key')->lockForUpdate()->get(['id']);
            $before = $this->aptCounts($keys);
            $result = $change();
            $after = $this->aptCounts($keys === null ? array_keys($before) : $keys);
            foreach ($before as $key => $count) {
                if ($count === 0 || ($after[$key] ?? 0) > 0) {
                    continue;
                }
                $operational = $this->usage->operational($key);
                if ($operational === []) {
                    continue;
                }
                $group = BpmGroup::query()->where('key', $key)->firstOrFail();
                throw new ApiProblem(409, 'Conflito', $message($group, $operational[0]), 'group_last_responsible', [], [
                    'group' => ['key' => $group->key, 'name' => $group->name],
                    'usos' => ['total' => count($operational), 'items' => $operational],
                ]);
            }

            return $result;
        });
    }

    /**
     * Quem pode executar tarefas, por grupo.
     *
     * @param  list<string>|null  $keys
     * @return array<string,int>
     */
    public function aptCounts(?array $keys = null): array
    {
        $counts = [];
        foreach ($keys ?? [] as $key) {
            $counts[$key] = 0;
        }
        $users = User::query()->where('is_active', true)
            ->when($keys !== null, fn ($q) => $q->where(function ($w) use ($keys) {
                foreach ($keys as $key) {
                    $w->orWhereJsonContains('groups', $key);
                }
            }))
            ->get(['id', 'roles', 'groups', 'account_enabled']);
        foreach ($users as $user) {
            if ($user->account_enabled === false || ! $user->hasRole('task_worker')) {
                continue;
            }
            foreach ((array) ($user->groups ?? []) as $group) {
                if ($keys === null || array_key_exists($group, $counts)) {
                    $counts[$group] = ($counts[$group] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /** "Não é possível remover {pessoa} do grupo…" (g05). @param array<string,mixed> $item */
    public static function memberMessage(string $person, array $item): string
    {
        return "Não é possível remover {$person} do grupo. Este grupo é o único responsável ".GroupUsage::responsibility($item)
            .' e ficaria sem ninguém que possa executar a tarefa. Adicione outra pessoa ao grupo antes de remover.';
    }

    /** Mapeamento do Entra que tiraria o último membro apto. @param array<string,mixed> $item */
    public static function mappingMessage(string $verb, BpmGroup $group, array $item): string
    {
        return "Não é possível {$verb} este mapeamento. O grupo {$group->name} é o único responsável ".GroupUsage::responsibility($item)
            .' e ficaria sem ninguém que possa executar a tarefa. Adicione outra pessoa ao grupo antes.';
    }
}
