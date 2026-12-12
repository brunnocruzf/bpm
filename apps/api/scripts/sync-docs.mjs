// Copia os guias de docs/ (fonte única) para apps/api/resources/docs (cópia versionada que a imagem da API leva).
// Uso (a partir do repositório completo): node scripts/sync-docs.mjs   (ou: composer docs:sync)
// A imagem Docker só recebe apps/api; por isso a cópia é commitada. `php artisan docs:import` lê esta pasta.
import { copyFileSync, existsSync, mkdirSync, readFileSync, readdirSync, rmSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const apiRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const repoDocs = resolve(apiRoot, '..', '..', 'docs')
const target = resolve(apiRoot, 'resources', 'docs')
const manifest = JSON.parse(readFileSync(join(target, 'manifest.json'), 'utf8'))

if (!existsSync(repoDocs)) {
  console.error(`docs/ não encontrado em ${repoDocs}. Rode a partir do repositório completo.`)
  process.exit(1)
}

const files = manifest.collections.flatMap((c) => c.pages.map((p) => p.file))
const folders = [...new Set(files.map((f) => dirname(f)))]
for (const folder of folders) {
  const to = join(target, folder)
  mkdirSync(to, { recursive: true })
  const wanted = files.filter((f) => dirname(f) === folder).map((f) => f.slice(folder.length + 1))
  // remove cópias que saíram do manifesto, para não sobrar página órfã
  for (const f of readdirSync(to)) if (f.endsWith('.md') && !wanted.includes(f)) rmSync(join(to, f))
}
for (const f of files) copyFileSync(join(repoDocs, f), join(target, f))
for (const folder of manifest.images ?? []) {
  const from = join(repoDocs, folder)
  const to = join(target, folder)
  rmSync(to, { recursive: true, force: true })
  if (!existsSync(from)) continue
  mkdirSync(to, { recursive: true })
  for (const img of readdirSync(from)) if (/\.(png|jpe?g)$/i.test(img)) copyFileSync(join(from, img), join(to, img))
}
console.log(`${files.length} guia(s) e as imagens copiados de docs/ para apps/api/resources/docs`)
