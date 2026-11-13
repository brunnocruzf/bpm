<?php

namespace App\Settings\Types;

use App\Models\User;
use App\Packages\FormPackages;
use App\Settings\SettingType;
use App\Support\ApiProblem;

/**
 * Pacotes de formulário ativos na organização (M05). Guardado como mapa chave → ativo; a API recebe a lista de chaves
 * ativas e devolve cada pacote com o uso atual, para a confirmação ao desativar.
 */
class FormPackagesSettings extends SettingType
{
    public const KEY = 'forms.packages';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Pacotes de formulário';
    }

    public function defaults(): array
    {
        return ['active' => FormPackages::defaultActive()];
    }

    public function normalize(array $input, array $current, User $by): array
    {
        $active = $input['active'] ?? null;
        if (! is_array($active) || ! array_is_list($active)) {
            throw ApiProblem::validation(['active' => ['Informe a lista de pacotes ativos.']]);
        }
        $unknown = array_diff($active, FormPackages::keys());
        if ($unknown !== []) {
            throw ApiProblem::validation(['active' => ['Pacote desconhecido: '.implode(', ', array_map('strval', $unknown)).'.']]);
        }

        return ['active' => array_map(fn (string $k) => in_array($k, $active, true), array_combine(FormPackages::keys(), FormPackages::keys()))];
    }

    public function statusAfterSave(array $value): array
    {
        return ['configured', null];
    }

    public function present(array $value): array
    {
        $usage = FormPackages::usage();
        $packages = [];
        foreach (FormPackages::definitions() as $key => $def) {
            $packages[] = [
                'key' => $key,
                'title' => $def['title'],
                'description' => $def['description'],
                'active' => ! empty($value['active'][$key]),
                'usage' => $usage[$key],
            ];
        }

        return ['packages' => $packages];
    }
}
