// @vitest-environment jsdom
/**
 * What the browser remembers about the interface: the language, the theme, the sidebar.
 *
 * The language outlives the picker, so taking a language away is not enough on its own — whoever had chosen it
 * would go on reading it with no way back shown. These cover the way out.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

const saved = (state: Record<string, unknown>, version?: number) =>
  localStorage.setItem('lattafa-ui', JSON.stringify(version === undefined ? { state } : { state, version }))

const freshStore = async () => {
  vi.resetModules()
  const { useUI } = await import('./ui')
  return useUI
}

describe('the remembered interface settings', () => {
  beforeEach(() => { localStorage.clear() })

  it('starts in English with nothing saved', async () => {
    const useUI = await freshStore()
    expect(useUI.getState().lang).toBe('en')
  })

  it('carries a till left on Kurdish back to English', async () => {
    saved({ lang: 'ku', theme: 'dark', sidebarOpen: false })
    const useUI = await freshStore()
    expect(useUI.getState().lang).toBe('en')
    expect(useUI.getState().theme).toBe('dark')       // nothing else about them is disturbed
    expect(useUI.getState().sidebarOpen).toBe(false)
  })

  /**
   * The settings already in the shop's browsers were written before the store kept a version, so they carry no
   * version number at all. That is the shape that matters, and the one a `migrate` would have walked past.
   */
  it('carries them back whether or not the saved settings carry a version', async () => {
    for (const version of [undefined, 0, 1]) {
      localStorage.clear()
      saved({ lang: 'ku', theme: 'system', sidebarOpen: true }, version)
      expect((await freshStore()).getState().lang, `version ${version}`).toBe('en')
    }
  })

  it('leaves English and Arabic as they were', async () => {
    saved({ lang: 'ar', theme: 'system', sidebarOpen: true })
    expect((await freshStore()).getState().lang).toBe('ar')
    localStorage.clear()
    saved({ lang: 'en', theme: 'system', sidebarOpen: true })
    expect((await freshStore()).getState().lang).toBe('en')
  })
})
