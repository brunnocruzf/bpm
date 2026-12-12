/**
 * Google Identity Services (ADR-0033). O botão "Entrar com Google" devolve um ID token que serve só para provar quem é
 * a pessoa: o SPA o envia UMA vez a POST /auth/google/login e esquece. A sessão é um cookie HttpOnly emitido pela API;
 * o ID token nunca é guardado nem usado como bearer. Nenhum client secret no frontend (o client ID é público).
 */
export interface GoogleSpaConfig { clientId: string; hostedDomain: string | null }

interface CredentialResponse { credential?: string }
interface GsiId {
  initialize(cfg: { client_id: string; callback: (r: CredentialResponse) => void; auto_select?: boolean; cancel_on_tap_outside?: boolean }): void
  renderButton(el: HTMLElement, opts: { type?: string; theme?: string; size?: string; text?: string; shape?: string; logo_alignment?: string; width?: number; locale?: string }): void
  disableAutoSelect(): void
}
declare global { interface Window { google?: { accounts?: { id?: GsiId } } } }

const GSI_SRC = 'https://accounts.google.com/gsi/client'
let loading: Promise<GsiId> | null = null

function loadGsi(): Promise<GsiId> {
  const ready = window.google?.accounts?.id
  if (ready) return Promise.resolve(ready)
  loading ??= new Promise<GsiId>((resolve, reject) => {
    const script = document.createElement('script')
    script.src = GSI_SRC
    script.async = true
    script.onload = () => {
      const id = window.google?.accounts?.id
      if (id) resolve(id)
      else reject(new Error('Biblioteca do Google carregada sem o módulo de identidade.'))
    }
    script.onerror = () => { loading = null; reject(new Error('Não foi possível carregar o login do Google. Verifique a rede ou o bloqueio de scripts.')) }
    document.head.appendChild(script)
  })
  return loading
}

/** Desenha o botão oficial do Google em `el`. `onCredential` recebe o ID token (uma vez por clique). */
export async function renderGoogleButton(el: HTMLElement, cfg: GoogleSpaConfig, onCredential: (credential: string) => void): Promise<void> {
  const gsi = await loadGsi()
  gsi.initialize({
    client_id: cfg.clientId,
    callback: (r) => { if (r.credential) onCredential(r.credential) },
    auto_select: false, // nunca reentra sozinho: a pessoa escolhe a conta a cada acesso
    cancel_on_tap_outside: true,
  })
  gsi.renderButton(el, { type: 'standard', theme: 'outline', size: 'large', text: 'signin_with', shape: 'rectangular', logo_alignment: 'left', width: Math.min(360, Math.max(240, el.clientWidth || 320)), locale: 'pt-BR' })
}

/** Ao sair, evita que o Google reentre automaticamente com a mesma conta. */
export function disableGoogleAutoSelect(): void {
  window.google?.accounts?.id?.disableAutoSelect()
}
