# Áreas do catálogo

As áreas organizam os fluxos e os documentos de processo no catálogo. Elas não concedem acesso nem mudam os responsáveis pelas tarefas. Só quem tem permissão para administrar configurações pode gerenciá-las.

No menu da área ou em **Gerenciar áreas**, é possível renomear ou excluir uma área. Renomear atualiza o nome em todos os fluxos e documentos dela, inclusive arquivados. Ao excluir uma área com fluxos ou documentos, escolha outra área ou **Outros** como destino. Uma área vazia pode ser excluída sem destino. Deve permanecer ao menos uma área cadastrada.

**Todas** é um filtro. **Outros** reúne fluxos e documentos sem uma área cadastrada. Esses nomes são reservados e não podem ser renomeados nem excluídos. Fluxos legados com áreas fora da lista são normalizados para Outros na atualização; a importação de um pacote com área desconhecida também usa Outros.

Excluir ou renomear uma área preserva versões, revisões, solicitações, números, formulários e histórico. O exemplo do tour fica fora das contagens e dos movimentos. A trilha de auditoria registra a operação e quais fluxos foram movidos, sem reescrever eventos antigos. Documentos de processo têm contagem própria e nunca entram nas contagens de publicados ou em construção.

Se alguém mudar a área ou seus fluxos enquanto a confirmação estiver aberta, confira a lista atualizada e confirme novamente. Se um editor ainda mostrar uma área excluída, escolha uma área existente antes de salvar.

## Contrato e verificação técnica

Contrato: `apps/api/openapi.yaml`, rotas `/admin/catalog/areas`. As consultas devolvem um `snapshot` opaco, obrigatório ao renomear/excluir. Um token desatualizado recebe `409 area_changed`, com contagens, fluxos e token atuais. A API não repete a operação automaticamente.

Criação, edição de área do fluxo, importação de pacote e gravação da lista compartilham o bloqueio da configuração `catalog.categories`. A operação move os rótulos, altera a lista e grava auditoria na mesma transação. O endpoint antigo que grava a lista recusa remover uma área com fluxos (`409 area_has_flows`).

Regressões: `apps/api/tests/Feature/CatalogAreasTest.php`, `CategoriesSettingsTest.php`, `ProcessPackageTest.php` e `FlowAuthoringTest.php`. A migração `2026_12_09_000100_normalize_catalog_areas.php` é idempotente; a normalização não é revertida por `down()`, pois o rótulo legado original não fica disponível.
