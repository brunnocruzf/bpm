<?php

namespace App\Packages;

use App\Packages\Ax2012\Ax2012Package;

/** Pacotes de integração conhecidos pelo núcleo e o que cada um oferece (M17). */
final class IntegrationPackages
{
    /** @return list<IntegrationPackage> */
    public static function all(): array
    {
        return [new Ax2012Package];
    }

    /** Pacotes ativos na organização (os que aparecem nos catálogos do editor). @return list<IntegrationPackage> */
    public static function active(): array
    {
        $active = FormPackages::active();

        return array_values(array_filter(self::all(), fn (IntegrationPackage $p) => in_array($p->key(), $active, true)));
    }

    /** Pacote dono de uma operação fixa, ativo ou não (a execução nunca deixa de resolver). */
    public static function owning(string $operation): ?IntegrationPackage
    {
        foreach (self::all() as $package) {
            if ($package->owns($operation)) {
                return $package;
            }
        }

        return null;
    }

    /**
     * @return array<string, array{label:string, operation:string, fields:array<string,string>}>
     */
    public static function lookupSources(bool $onlyActive = false): array
    {
        $out = [];
        foreach ($onlyActive ? self::active() : self::all() as $package) {
            $out += $package->lookupSources();
        }

        return $out;
    }

    /**
     * @return array<string, array{label:string, system:string, axOperation:string, inputs:list<string>, outputs:list<string>}>
     */
    public static function serviceOperations(bool $onlyActive = false): array
    {
        $out = [];
        foreach ($onlyActive ? self::active() : self::all() as $package) {
            $out += $package->serviceOperations();
        }

        return $out;
    }
}
