/**
 * Versão da release (Versionamento Semântico 2.0.0; ADR-0023), gravada no build da imagem a partir da tag vX.Y.Z.
 * Fora de um build de release (desenvolvimento local ou "dev") não aparece.
 */
export function releaseVersion(version: string | undefined = import.meta.env.VITE_APP_VERSION): string {
  return version && version !== 'dev' ? version : ''
}
