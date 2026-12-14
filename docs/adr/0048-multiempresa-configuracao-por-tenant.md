# ADR-0048 — Multiempresa: configuração da plataforma × do cliente (D3)

- **Status:** proposto (2026-12-14). Parte da ADR-0047.

## Decisão
1. Cada uma das 16 chaves de configuração tem dono, declarado em `App\Settings\SettingScope`: **plataforma** (`backups`, a única, porque o agente de backup e o agendador são da instância e rodam sem contexto de tenant) ou **cliente** (as outras 15). Um teste falha para tipo de configuração sem dono.
2. Continua a tabela `app_setting`, já escopada por tenant (`tenant_id`, chave única `(tenant_id, key)`), com histórico de revisões e validação. Não houve renomeação para `tenant_setting`: o nome da tabela não muda o isolamento, e a renomeação quebraria o agente de backup e as migrações em andamento sem ganho. A classificação é que fecha a decisão do roadmap.
3. A configuração da plataforma vive no tenant da instância (o legado) e `SettingsRepository` a lê e grava nele (`runAs`) mesmo sem contexto de tenant; as do cliente seguem o contexto. Desligada a multiempresa nada muda.
4. **Nada é herdado da plataforma:** um tenant novo nasce com os padrões neutros do tipo. O Entra do ambiente e o remetente de e-mail já eram só do legado (ADR-0038/0039); agora a identidade visual (nome da organização), o remetente (`fromName`) e o rodapé de relatório usam o **nome do tenant**, e o produto aparece como "BPM", não "BPM TMSA".

## Consequências
Telas de configuração por tenant são o MT-11; o cadastro do IdP é o MT-04.
