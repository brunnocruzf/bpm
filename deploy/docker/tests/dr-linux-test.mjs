#!/usr/bin/env node
// Recuperação em Linux de verdade (ADR-0021): roda dr-restore.sh em um Docker vazio (docker:dind), com um operador sem root.
// backup-e2e.mjs usa o Docker da própria máquina, que já tem as imagens e, no Windows, não aplica dono nem modo de arquivo.
// Aqui nada disso ajuda: cada imagem vem do backup, e a API precisa abrir o cofre como www-data. Depois da recuperação, a
// stack faz um backup completo e uma restauração pela API, o que exercita o docker-gate contra o socket real do Linux.
//
// Precisa do Azurite que o ensaio deixa no ar, com os backups dele. O contêiner dind é privilegiado e descartável.
//
//   BPM_E2E_DIR=<pasta> node deploy/docker/tests/backup-e2e.mjs --keep
//   node deploy/docker/tests/dr-linux-test.mjs <pasta> 28          overlay2: o ID das imagens muda no docker load
//   node deploy/docker/tests/dr-linux-test.mjs <pasta> 29          containerd: recupera o backup feito pelo 28, em overlay2
//   node deploy/docker/tests/dr-linux-test.mjs <pasta> 28 --keep   mantém o contêiner no fim, para investigar
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const PROJECT = 'bpm-drtest'
const PORT = 18081
// chave pública documentada do Azurite
const AZURITE_KEY = 'Eby8vdM02xNOcqFlqUwJPLlmEtlCDXJ1OUzFT50uSRZ6IFsuFq2UVErCz4I6tq/K1SZFPTOtr/KBHBeksoGMGw=='
const deploy = join(dirname(fileURLToPath(import.meta.url)), '..')
const [work, version = '28'] = process.argv.slice(2).filter((a) => !a.startsWith('--'))
const keep = process.argv.includes('--keep')
const name = `bpm-drlinux-${version}`
const home = '/home/operador'

// Só com contagens: o valor dos segredos não sai do contêiner.
const VAULT_CHECK = `require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$store = app(App\\Settings\\SecretStore::class);
$entries = App\\Models\\SecretEntry::all();
$opened = $entries->filter(function ($e) use ($store) {
  try { return $store->get('db:'.$e->id) !== null; } catch (Throwable) { return false; }
});
echo json_encode(['user' => posix_getpwuid(posix_geteuid())['name'], 'readable' => is_readable('/run/secrets/bpm_secrets_key'), 'secrets' => $entries->count(), 'opened' => $opened->count()]);`

let checks = 0
function ok(condition, what) {
  checks++
  if (!condition) throw new Error(`Falhou: ${what}`)
  console.log(`  ok  ${what}`)
}
const step = (title) => console.log(`\n== ${title}`)
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, MSYS_NO_PATHCONV: '1' } }).trim()
const inside = (...args) => docker('exec', name, ...args)
const service = (svc, ...args) => inside('docker', 'exec', `${PROJECT}-${svc}-1`, ...args)

function api(path, { body, as = 'admin' } = {}) {
  const args = ['wget', '-qO-', '--header', 'Accept: application/json', '--header', `Authorization: Bearer dev:${as}`]
  if (body) args.push('--header', 'Content-Type: application/json', '--post-data', JSON.stringify(body))
  return JSON.parse(inside(...args, `http://127.0.0.1:${PORT}/api/v1${path}`))
}

async function until(what, fn, seconds = 180) {
  const deadline = Date.now() + seconds * 1000
  for (;;) {
    try {
      const value = await fn()
      if (value) return value
    } catch (e) {
      if (Date.now() > deadline) throw e
    }
    if (Date.now() > deadline) throw new Error(`Tempo esgotado: ${what}`)
    await sleep(2000)
  }
}

async function waitForJob(id, seconds = 300) {
  const job = await until(`pedido ${id}`, () => {
    const j = api(`/admin/backups/jobs/${id}`)
    return j.status === 'succeeded' || j.status === 'failed' ? j : null
  }, seconds)
  if (job.status !== 'succeeded') throw new Error(`Pedido ${job.kind} falhou: ${job.errorCode}: ${job.errorDetail}`)
  return job
}

const mode = () => api('/maintenance').mode
const agentOnline = () => until('agente online', () => api('/admin/backups/status').agent.online, 120)

async function release() {
  await agentOnline()
  const job = api('/admin/backups/safe-mode/release', { body: { notifications: 'discard' } })
  await until('modo normal', () => mode() === 'normal', 120)
  await waitForJob(job.id, 30)
}

async function main() {
  if (!work) throw new Error('Informe a pasta do ensaio (BPM_E2E_DIR de backup-e2e.mjs).')
  const azurite = docker('inspect', '-f', `{{(index .NetworkSettings.Networks "${PROJECT}_backend").IPAddress}}`, `${PROJECT}-azurite-1`)
  const endpoint = `http://${azurite}:10000/devstoreaccount1`

  step(`Docker ${version} vazio, com um operador sem root`)
  docker('rm', '-f', '-v', name)
  docker('run', '-d', '--privileged', '--name', name, '-e', 'DOCKER_TLS_CERTDIR=', `docker:${version}-dind`)
  // backend é uma rede interna: o dind continua saindo pela rede padrão, para baixar o contêiner auxiliar
  docker('network', 'connect', `${PROJECT}_backend`, name)
  const engine = await until('daemon', () => inside('docker', 'info', '--format', '{{.ServerVersion}} {{.Driver}}'), 60)
  ok(inside('docker', 'images', '-q') === '', `daemon ${engine}, sem nenhuma imagem`)
  // UID diferente a cada versão: rodando 28 e depois 29, o segundo recupera o backup feito no primeiro, com outro dono
  inside('sh', '-c', `addgroup docker 2>/dev/null; adduser -D -u 15${version} -G docker operador && chgrp docker /var/run/docker.sock`)
  docker('cp', join(deploy, 'dr-restore.sh'), `${name}:${home}/dr-restore.sh`)
  docker('cp', join(work, 'recovery.key'), `${name}:${home}/chave-recuperacao.txt`)
  inside('sh', '-c', `chown operador: ${home}/* && chmod 755 ${home}/dr-restore.sh && chmod 600 ${home}/chave-recuperacao.txt`)

  step('Recuperação com o exemplo do LEIA-ME')
  // a variável do shell vale mais do que o .env: a stack nova fala com o Azurite de fora, como falaria com o Azure
  execFileSync('docker', ['exec', '-u', 'operador', '-w', home, '-e', `AZURE_ACCOUNT_KEY=${AZURITE_KEY}`, '-e', `BPM_AZURITE_BLOB_ENDPOINT=${endpoint}`, name,
    './dr-restore.sh', '--org', 'tmsa', '--project', PROJECT, '--account', 'devstoreaccount1', '--container', 'anexos', '--path', 'bpm/backups',
    '--key-file', './chave-recuperacao.txt', '--dir', `${home}/bpm`, '--endpoint', endpoint], { stdio: 'inherit' })
  await until('modo seguro', () => mode() === 'safe', 300)
  ok(true, 'aplicação subiu em modo seguro')
  await until('engine', () => api('/ready'), 180)

  step('Dados e cofre')
  ok(Number(service('postgres', 'psql', '-U', 'postgres', '-d', 'bpm_app', '-tAc', 'select count(*) from process_instance')) > 0, 'dados do backup de volta')
  const vault = JSON.parse(service('api', 'php', '-r', VAULT_CHECK))
  ok(vault.user === 'www-data' && vault.readable, 'www-data lê a chave do cofre')
  ok(vault.secrets > 0 && vault.opened === vault.secrets, `www-data abre o cofre: ${vault.opened} de ${vault.secrets} segredos`)
  ok(inside('stat', '-c', '%a', `${home}/bpm/deploy/secrets`) === '700', 'a pasta da chave fica fechada no servidor')
  const recovered = JSON.parse(inside('cat', `${home}/bpm/dr-work/backup/manifest.json`))
  inside('su', 'operador', '-c', `rm -rf ${home}/bpm/dr-work ${home}/chave-recuperacao.txt`)
  ok(inside('sh', '-c', `test -e ${home}/bpm/dr-work || echo apagada`) === 'apagada', 'o operador apaga a pasta de trabalho, como pede o LEIA-ME')

  step('Liberação')
  await release()
  ok(mode() === 'normal', 'sistema liberado')

  step('Catálogo refeito do Azure')
  // O destino guarda o endereço do emulador visto na ativação (http://azurite:10000), e aqui os backups estão no Azurite
  // de fora. No Azure o endereço é o público da conta, igual nos dois servidores: só o teste precisa disto. Mudar
  // updated_at faz o agente trocar o cliente sem reiniciar.
  service('postgres', 'psql', '-U', 'postgres', '-d', 'bpm_app', '-c',
    `update storage_target set config = jsonb_set(config::jsonb, '{endpoint}', '"${endpoint}"')::json, updated_at = now() where status = 'active'`)
  await waitForJob(api('/admin/backups/catalog/sync', { body: {} }).id)
  ok(api('/admin/backups').data.some((e) => e.id === recovered.id && e.inAzure), `o backup recuperado (${recovered.id}) está no catálogo`)

  step('Backup de Aplicação inteira neste Docker, pelo docker-gate')
  const job = api('/admin/backups', { body: { scope: 'full', azure: true } })
  await waitForJob(job.id, 900)
  const [entry] = api('/admin/backups').data
  ok(entry.scope === 'full' && entry.inAzure && entry.inLocal, 'backup completo no servidor e no Azure')

  step('Restauração pela API, com serviços parados pelo docker-gate')
  const recoveryKey = readFileSync(join(work, 'recovery.key'), 'utf8').trim()
  const restore = api(`/admin/backups/${entry.id}/restore`, { body: { confirmation: 'tmsa', justification: 'Teste de recuperação em Linux', recoveryKey } })
  await until('modo seguro', () => mode() === 'safe', 300)
  await waitForJob(restore.id, 30)
  ok(true, 'restaurou e entrou em modo seguro')
  await release()
  ok(mode() === 'normal', 'sistema liberado de novo')

  console.log(`\nPassou: ${checks} verificações.`)
}

function cleanup() {
  if (!keep) docker('rm', '-f', '-v', name)
}

const started = Date.now()
main().then(cleanup).then(() => console.log(`Tempo total: ${Math.round((Date.now() - started) / 1000)}s`)).catch((e) => {
  console.error(`\n${e.stderr?.toString().trim() || e.message}`)
  console.error(`Contêiner mantido para investigar: docker exec -it ${name} sh`)
  process.exit(1)
})
