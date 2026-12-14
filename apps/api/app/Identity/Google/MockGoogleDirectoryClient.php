<?php

namespace App\Identity\Google;

/**
 * Diretório FICTÍCIO do Google Workspace para desenvolvimento e demonstração (domínio mock.example). Proibido em produção
 * (a configuração e o serviço recusam). Dados determinísticos: 10 pessoas, 1 suspensa, 3 grupos.
 */
final class MockGoogleDirectoryClient implements GoogleDirectoryClient
{
    public const DOMAIN = 'mock.example';

    public const GROUP_IDS = ['gmock-compras', 'gmock-financeiro', 'gmock-ti'];

    public static function isFictitiousGroup(string $key): bool
    {
        return in_array(mb_strtolower($key), [...self::GROUP_IDS, 'compras@'.self::DOMAIN, 'financeiro@'.self::DOMAIN, 'ti@'.self::DOMAIN], true);
    }

    /** @return list<array<string,mixed>> */
    private function users(): array
    {
        $rows = [
            ['gmock-u01', 'ana.souza', 'Ana Souza', 'Compras', '1001', null, false],
            ['gmock-u02', 'bruno.lima', 'Bruno Lima', 'Compras', '1002', 'ana.souza', false],
            ['gmock-u03', 'carla.dias', 'Carla Dias', 'Financeiro', '1003', null, false],
            ['gmock-u04', 'daniel.reis', 'Daniel Reis', 'Financeiro', '1004', 'carla.dias', false],
            ['gmock-u05', 'elisa.prado', 'Elisa Prado', 'TI', '1005', null, false],
            ['gmock-u06', 'fabio.nunes', 'Fábio Nunes', 'TI', '1006', 'elisa.prado', false],
            ['gmock-u07', 'gisele.melo', 'Gisele Melo', 'Compras', '1007', 'ana.souza', false],
            ['gmock-u08', 'hugo.farias', 'Hugo Farias', 'Financeiro', '1008', 'carla.dias', true],
            ['gmock-u09', 'ines.cardoso', 'Inês Cardoso', 'RH', '1009', null, false],
            ['gmock-u10', 'jorge.alves', 'Jorge Alves', 'RH', '1010', 'ines.cardoso', false],
        ];

        return array_map(fn (array $r) => [
            'id' => $r[0], 'primaryEmail' => $r[1].'@'.self::DOMAIN, 'name' => ['fullName' => $r[2]], 'suspended' => $r[6], 'archived' => false,
            'organizations' => [['department' => $r[3], 'primary' => true]],
            'externalIds' => [['type' => 'organization', 'value' => $r[4]]],
            'relations' => $r[5] ? [['type' => 'manager', 'value' => $r[5].'@'.self::DOMAIN]] : [],
        ], $rows);
    }

    /** @return array<string,array<string,mixed>> */
    private function groups(): array
    {
        return [
            'gmock-compras' => ['id' => 'gmock-compras', 'email' => 'compras@'.self::DOMAIN, 'name' => 'Compras', 'description' => 'Equipe de compras (fictício)', 'members' => ['gmock-u01', 'gmock-u02', 'gmock-u07']],
            'gmock-financeiro' => ['id' => 'gmock-financeiro', 'email' => 'financeiro@'.self::DOMAIN, 'name' => 'Financeiro', 'description' => 'Equipe financeira (fictício)', 'members' => ['gmock-u03', 'gmock-u04', 'gmock-u08']],
            'gmock-ti' => ['id' => 'gmock-ti', 'email' => 'ti@'.self::DOMAIN, 'name' => 'TI', 'description' => 'Tecnologia da informação (fictício)', 'members' => ['gmock-u05', 'gmock-u06']],
        ];
    }

    public function usersPages(): iterable
    {
        yield $this->users();
    }

    public function groupsPages(): iterable
    {
        yield array_values(array_map(fn ($g) => array_diff_key($g, ['members' => 1]), $this->groups()));
    }

    public function group(string $key): array
    {
        foreach ($this->groups() as $g) {
            if (mb_strtolower($key) === $g['id'] || mb_strtolower($key) === $g['email']) {
                return array_diff_key($g, ['members' => 1]);
            }
        }
        throw new GoogleDirectoryException('not_found', 'Grupo não encontrado no diretório fictício.', false, 404);
    }

    public function membersPages(string $groupKey): iterable
    {
        $group = $this->group($groupKey);
        $byId = array_column($this->users(), null, 'id');
        yield array_map(fn (string $id) => ['id' => $id, 'email' => $byId[$id]['primaryEmail'], 'type' => 'USER', 'status' => $byId[$id]['suspended'] ? 'SUSPENDED' : 'ACTIVE'], $this->groups()[$group['id']]['members']);
    }

    public function probe(): array
    {
        return [
            ['name' => 'Leitura de usuários', 'ok' => true, 'detail' => 'Diretório fictício.'],
            ['name' => 'Leitura de grupos', 'ok' => true, 'detail' => 'Diretório fictício.'],
            ['name' => 'Leitura de membros', 'ok' => true, 'detail' => 'Diretório fictício.'],
        ];
    }
}
