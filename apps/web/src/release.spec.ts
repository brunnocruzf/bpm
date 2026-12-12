import { describe, expect, it } from 'vitest'
import { releaseVersion } from './release'

describe('versão da release', () => {
  it('mostra a versão gravada no build, com pré-lançamento e metadados', () => {
    expect(releaseVersion('0.3.0')).toBe('0.3.0')
    expect(releaseVersion('0.4.0-rc.1')).toBe('0.4.0-rc.1')
    expect(releaseVersion('0.3.0+ims.24f9e74')).toBe('0.3.0+ims.24f9e74')
  })

  it('não aparece fora de um build de release', () => {
    expect(releaseVersion('dev')).toBe('')
    expect(releaseVersion('')).toBe('')
    expect(releaseVersion()).toBe('')
  })
})
