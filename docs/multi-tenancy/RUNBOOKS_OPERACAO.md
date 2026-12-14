# Runbooks de operação multiempresa (MT-17)

Todos os procedimentos de cliente são feitos **pelo console** (`/admin/tenants`, só SuperAdmin). Nada exige SSH ou docker, exceto o
que está marcado "plataforma".

## 1. Provisionar um cliente
1. Console → **Novo tenant** (nome, identificador, endereço sob o domínio base). Nasce em `provisioning`.
2. **DNS/certificado** do endereço (curinga já cobre `*.<base>`); no console, **Verificar DNS** e **Ativar** o endereço.
3. Aba **Identidade**: cadastrar o tenant Entra do **cliente** (GUID, aplicativo, domínios de e-mail). Só com autorização escrita do cliente.
4. Aba **Identidade → Primeiro administrador**: criar o usuário; enviar o **link de ativação (uso único, aparece uma vez)** por canal seguro.
5. Aba **Integrações**: allowlist de endereços (dentro do teto da plataforma) e legal entity do AX (`DataAreaId`).
6. Importar fluxos/templates; teste de envio **somente em ambiente aprovado**.
7. **Ativar tenant**. Conferir a aba **Uso** e o registro de auditoria (`tenant.*`).

## 2. Suspender / reativar
Console → **Suspender**: login bloqueado (erro genérico), instâncias congeladas, timers param, e-mail suspenso; histórico preservado.
**Ativar tenant** reverte. Suspender é a resposta padrão a abuso, inadimplência ou suspeita de incidente.

## 3. Encerrar um cliente
1. **Suspender** → **Iniciar encerramento** (`decommissioning`).
2. Aba **Ciclo de vida → Exportar para entrega** (sem segredos). Baixar, conferir o `sha256` e entregar ao cliente.
3. **Exportar para restauração** (backup completo) e guardar conforme o contrato/prazo legal.
4. **Arquivar** (exige exportação concluída **e verificada**): libera os endereços (quarentena de 30 dias).
5. **Exclusão definitiva** é separada: *Pedir exclusão* → **outro operador aprova** → *Executar*. Apaga dados e arquivos
   (a trilha de auditoria permanece). Não há volta.

## 4. Restaurar um tenant (plataforma)
`php artisan bpm:tenancy import --target=<pasta do pacote> ` confere o pacote (hashes, contagens); com `--apply` restaura **sem tocar nos
outros tenants**; `--replace` limpa antes as tabelas do tenant (menos a auditoria). Ensaiar antes em cópia. Pacote de **restauração**
traz os segredos cifrados com a chave do próprio tenant: guarde-o como segredo.

## 5. Acesso de suporte (break-glass)
Operador **não** entra nos dados do cliente por padrão. Aba **Suporte → Pedir acesso** (justificativa, duração); **outro operador**
aprova (a autoaprovação só existe se `BPM_SUPPORT_SELF_APPROVAL=true`, só para homologação). O acesso expira sozinho, pode ser
revogado e cada uso é auditado.

## 6. Incidente de vazamento entre clientes (categoria nova)
**Severidade máxima.** Suspeita = alguém viu dado de outro cliente.
1. **Conter**: suspender os tenants envolvidos pelo console; se a causa é código/configuração desconhecida, apontar o DNS dos clientes
   de volta às stacks da ADR-0019 ([RUNBOOK_ATIVACAO.md §4](RUNBOOK_ATIVACAO.md)).
2. **Preservar evidências**: não reiniciar nada ainda; exportar logs da API (têm o `tenant_id` pseudonimizado e o `X-Correlation-Id`),
   a trilha de auditoria e o `bpm:tenancy rls-status`/`status`.
3. **Escopo**: quais tenants, quais tabelas/rotas, desde quando (deploy/migration/config recente).
4. **Causa raiz**: rodar a suíte de isolamento no PostgreSQL; conferir RLS forçado e papel sem BYPASSRLS (G6); procurar `DB::` cru novo.
5. **Notificar**: encarregado de dados (LGPD, D9) e os clientes afetados nos prazos contratuais/legais.
6. **Corrigir e provar** com um teste de regressão em `TenantNegativeIsolationTest`/`TenantRouteIsolationTest` antes de reativar.
7. **Pós-incidente**: relatório, ação preventiva, revisão do threat model.

## 7. Rotação de credenciais
- **Entra do cliente**: o cliente gera novo segredo/credencial; atualizar em Configurações do tenant (cofre por tenant). Revogar o antigo.
- **Chave do cofre do tenant** (derivada por HMAC da chave mestra): a rotação da mestra recifra todos os segredos — fazer em janela, com backup.
- **Papel de runtime do banco**: trocar a senha em `deploy/docker/rls/create-runtime-role.sql` e no `.env`; recriar os serviços.
- **SuperAdmin**: `php artisan bpm:superadmin set-password` (plataforma); a conta nunca é compartilhada.
- **Reverb/Graph/SMTP**: por tenant, mesma tela de configurações.

## 8. DNS e certificado
- Curinga `*.<base>` terminando no **ingress**; **alarme de expiração** (um certificado curinga vencido derruba todos os clientes — D7).
- Endereço novo: cadastrar → DNS → **Verificar DNS** → **Ativar**. Endereço liberado fica 30 dias em quarentena.
- Host desconhecido, domínio pendente e tenant suspenso respondem **de forma idêntica** (404 genérico): não dá para enumerar clientes.
