<?php

namespace App\Identity\Google;

/**
 * Leitura do diretório do Google Workspace (Admin SDK Directory API v1). SOMENTE leitura: nenhuma operação de
 * escrita existe nesta interface. As páginas vêm uma a uma (generator) para nunca carregar um domínio inteiro de uma vez
 * além do que a rodada precisa.
 */
interface GoogleDirectoryClient
{
    /**
     * @return iterable<int,list<array<string,mixed>>> páginas de usuários (id, primaryEmail, name.fullName, suspended,
     *                                                 archived, organizations, relations, externalIds)
     */
    public function usersPages(): iterable;

    /** @return iterable<int,list<array<string,mixed>>> páginas de grupos (id, email, name, description) */
    public function groupsPages(): iterable;

    /**
     * @return array<string,mixed> grupo por e-mail, alias ou id
     *
     * @throws GoogleDirectoryException not_found quando não existe
     */
    public function group(string $key): array;

    /**
     * Membros do grupo, inclusive os herdados de grupos aninhados (includeDerivedMembership).
     *
     * @return iterable<int,list<array<string,mixed>>> páginas de membros (id, email, type USER|GROUP|CUSTOMER, status)
     */
    public function membersPages(string $groupKey): iterable;

    /**
     * Leituras mínimas, uma por escopo concedido.
     *
     * @return list<array{name:string,ok:bool,message?:string,detail?:string}>
     */
    public function probe(): array;
}
