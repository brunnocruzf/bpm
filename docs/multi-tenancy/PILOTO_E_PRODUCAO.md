# Piloto, produção, banco dedicado e upgrades (MT-18)

> Fases 6 e 7 do roadmap. **As stacks da ADR-0019 (TMSA, IMS, demonstração) continuam vivas durante toda esta etapa**: são a rede de
> segurança do rollback. Só se desmontam depois que a produção estiver concluída e aceita.
> **Este documento é o plano; a execução (duas semanas de piloto, clientes reais) é operacional e não se faz por código.**

## 1. Piloto em homologação
- Tenant legado + um segundo tenant controlado (a IMS é o candidato), chave ligada ([RUNBOOK_ATIVACAO.md](RUNBOOK_ATIVACAO.md)).
- Comparar com a instância atual: latência p50/p95, taxa de erro, fila (atraso), uso de banco (CPU, I/O), tamanho do dump.
- Rollback exercitado pelo menos uma vez (DNS de volta à stack da ADR-0019) com o tempo medido.
- Suporte preparado: runbooks ([RUNBOOKS_OPERACAO.md](RUNBOOKS_OPERACAO.md)), escala de plantão, canal de incidente.
- **Critério de saída:** 14 dias sem incidente de isolamento e sem regressão de desempenho (comparativo anexado).

## 2. Ativação gradual em produção
Um cliente por vez, **nunca todos juntos**. Para cada um: backup verificado → backfill validado (`verify-fks` = 0, `reconcile` = 0) →
janela combinada (D12) → ativação → smoke test → observação reforçada por 48 h → só então o próximo. O tenant volta à stack antiga
(DNS) se qualquer critério falhar.

## 3. SLO e operação
- Por cliente: disponibilidade, taxa de erro, atraso de fila, uso de cota (`TenantQuota`, `TenantObservability` com `tenant_id` pseudonimizado).
- Alertas por cliente e globais; escala de plantão; **certificado curinga com alarme de expiração** (um vencido derruba todos).
- Painel de uso por tenant no console (aba **Uso**).

## 4. Recuperação de desastre multi-tenant
Um incidente passa a afetar **todos** os clientes de uma vez. Revisar o plano da ADR-0021: o backup do ambiente continua sendo o dump
completo; a restauração **de um** tenant usa `bpm:tenancy export/import` (RUNBOOKS §4). RPO/RTO por tenant: **decisão pendente (D8)** —
sem número comprometido aqui; quem exigir restauração pontual vai para banco dedicado.

## 5. Rota de isolamento físico (banco dedicado)
Para o cliente que exigir (D5) ou que por desempenho justificar. Usa `tenant.strategy = dedicated` e `connection_ref` (já no modelo).

**Sinais para promover:** participação alta em I/O e CPU; tamanho do dump; exigência contratual; incidente de vizinho ruidoso.

**Procedimento (ensaiar primeiro em tenant de teste):**
1. Provisionar o banco/instância dedicada e o papel de runtime (sem BYPASSRLS); aplicar as migrations.
2. Suspender o tenant (congela instâncias e timers).
3. `bpm:tenancy export --target=<slug> --out=<pasta> --restore` na origem e `bpm:tenancy import --target=<pasta> --apply` no destino.
4. Conferir contagens/hashes do manifesto e `verify-fks`; apontar `tenant.strategy=dedicated` + `connection_ref` para o novo banco.
5. Reativar; validar; só então `purge` dos dados na origem (dupla aprovação).
6. Rollback: o tenant volta a `shared` reimportando o pacote de restauração.

## 6. Estratégia de upgrade
Uma migration passa a afetar todos os clientes de uma vez (perda real frente à ADR-0019):
- Mudanças de esquema **compatíveis em duas etapas** (adiciona → migra dados → remove), como foi feito com o `DEFAULT` de `tenant_id`.
- Janela negociada entre clientes (D12); ordem de release: homologação → tenant interno → clientes, com `migrate.sh` (papel dono).
- Fila e agendador pausados durante a migração; backup verificado antes.

## 7. O que depende de decisão ou de terceiros (não é código)
D1 (gatilho da ADR-0019), D5, D7, D8, D9, D10, D12 — ver [ADR-0047](../adr/0047-multiempresa-substitui-instancia-por-organizacao.md);
pentest externo; piloto de 14 dias; ensaio com cópia de produção; consentimento do cliente para o Entra dele.
