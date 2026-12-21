# Plano de correções e gaps — conformidade BPMN 2.0.2

**Produto:** BPM Btech  
**Base:** auditoria `docs/compliance/BPMN_2.0.2_AUDIT_REPORT.md` (2026-12-21) e inventário `RELATORIO_TECNICO_BPMN.md`.  
**Escopo:** correções necessárias para a claim pretendida ("baseado em BPMN 2.0.2" com subset delimitado); melhorias que ampliam cobertura BPMN são separadas.  
**Sem alteração de semântica de processos existentes sem migração/versionamento** (ADR-0009:12 — migração de instâncias entre versões fora do MVP de uso).

Legenda de esforço: P = pequeno, M = médio, G = grande.  
Status das correções: ainda não iniciadas (pendente de decisão do usuário e dos responsáveis técnicos).

---

## 1. Correções necessárias para a claim pretendida (bloqueadoras da categoria "conformidade técnica delimitada")

| ID | GAP | Problema | Norma (ref.) | Componente | Severidade | Esforço | Owner técnico sugerido | Dependências |
|---|---|---|---|---|---|---|---|---|
| C1 | GAP-06 | Não há schema XSD normativo (BPMN20.xsd etc.) versionado no repositório; validação só estrutural, não contra XSD | 2 Conformance | — | baixa | P | Dev Back-end | Verificar licença de redistribuição da OMG antes de versionar |
| C2 | GAP-03 | Descarte silencioso de construções padrão não reconhecidas (`standardLoopCharacteristics`, `message`, `messageFlow`, `participant` extra) | boas prática / conformidade | `BpmnImporter.php` | média | M | Dev Back-end | Testes de recusa existentes (`Bpmn202ConformanceTest.php:318-334`) |
| C3 | GAP-01 / GAP-02 | Condições e semântica de execução dependem de extensões Flowable/Btech (`candidateGroups`, `external-worker`, `${vars:...}`, `tmsa:*`) — não portável | semântica execução | `BpmnGenerator.php`, `FlowableRestClient.php`, `ExternalJobWorker.php` | alta | G | Dev Back-end | Limitar claim ao subset executável; documentar dependência |
| C4 | M17 / seção 6 do inventário | Testes de execução ponta-a-ponta contra Flowable real não executados (sem engine dedicado) | 2 Conformance (execução) | suíte Integration (`Po159EndToEndTest` etc.) | alta | M | Dev Back-end / QA | Provisionar Flowable dedicado (`FLOWABLE_IT_URL/USER/PASSWORD`) |
| C5 | GAP-04 | Config de etapa não serializada no BPMN se perde (`slaUnit=hours`, `allowReturn`) | round-trip | `BpmnGenerator` / `BpmnImporter` | média | M | Dev Back-end | Testes de round-trip existentes |
| C6 | GAP-05 | Layout DI regenerado; posições manuais do editor não preservadas | BPMN DI | `BpmnLayout` | média | M | Dev Front-end | `Bpmn202ConformanceTest.php:355-365` |
| C7 | GAP-07 | Round-trip não idempotente no XML (modelo de e-mail vazio materializado com texto padrão) | round-trip | `BpmnGenerator` / `BpmnImporter` | baixa | P | Dev Back-end | `Bpmn202ConformanceTest.php:250-262` |

---

## 2. Melhorias que ampliam cobertura BPMN (não bloqueiam a claim atual)

| ID | Melhoria | Escopo | Esforço | Nota |
|---|---|---|---|---|
| B1 | Suportar `boundaryEvent` (timer/erro/sinal) no editor e importador | modelagem / execução | G | Fora do subset ADR-0009; requer decisão de escopo |
| B2 | Suportar `subProcess` / `callActivity` | modelagem / execução | G | Fora do subset ADR-0009 |
| B3 | Versionar XSD normativo no repositório (se licença OMG permitir) | validação | P | `docs/standards/BPMN-2.0.2.xsd` com atribuição, hash SHA-256 |
| B4 | Terceiro consumidor real de interoperabilidade (outro engine BPMN) | interoperabilidade | G | Registrar ferramenta + versão; falha restringe a claim |

---

## 3. Fases propostas

| Fase | Objetivo | Correções | Saída |
|---|---|---|---|
| 1 | Fechar validação estrutural e round-trip | C1, C5, C6, C7 | XSD (ou documento de ausência), importador com erro explicativo, config serializada, DI preservado |
| 2 | Completar evidência de execução | C4 | Testes Integration rodando contra Flowable dedicado; relatório de resultados |
| 3 | Documentar limites e reauditar | C2, C3 | Claim limitada ao subset executável; dependências Flowable/Btech documentadas; reauditoria |

---

## 4. Requisitos não funcionais fora do escopo BPMN normativo

Registro explícito (conforme prompt de execução #4): RBAC, tenancy, logging, monitoramento, SLA, provisioning de usuários, formulários visuais, outbox de e-mail/notificação, backup/recuperação, integrações REST/ERP. Estas funções devem ser auditadas por seus próprios requisitos, não contabilizadas como prova de conformidade BPMN. Fontes: `BPM_PROJECT_CONTEXT.md §10`, ADR-0010 a 0028.

---

**Próximo passo:** revisão e aprovação deste plano pelo responsável técnico (Dev Back-end) e pelo usuário, antes de iniciar a Fase 1.
