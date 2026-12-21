/**
 * Só http e https viram link clicável. O servidor guarda o texto do link como veio (só barra `<`), então um `javascript:`
 * no `href` seria XSS armazenado: quem lê o documento rodaria o script na sessão dele.
 */
export function safeHttpUrl(ref: string | null | undefined): string | null {
  const value = (ref ?? '').trim()
  if (!/^https?:\/\//i.test(value)) return null
  try {
    return new URL(value).toString()
  } catch {
    return null
  }
}
