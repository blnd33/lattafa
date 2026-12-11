// @vitest-environment jsdom
/**
 * The note names come from Fragrantica in English and are held that way in the database — one list per perfume,
 * not one per language. The Arabic reader still has to read them in Arabic, so the menu carries the translation.
 */
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { act, cleanup, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useUI } from '@/store/ui'
import { PREVIEW, type MenuData, type MenuProduct } from './api'
import { MenuApp } from './MenuApp'
import { NOTES_AR, noteWord } from './notes'

const khamrah: MenuProduct = {
  id: 'p-khamrah', name: { en: 'Khamrah', ar: 'خمرة', ku: '' }, description: { en: '', ar: '', ku: '' },
  brand: 'Lattafa', category: 'perfume', gender: 'unisex', concentration: 'EDP',
  scentFamilies: ['sweet', 'oriental'],
  notes: { top: ['Cinnamon', 'Nutmeg'], heart: ['Dates', 'Praline'], base: ['Vanilla', 'Tonka Bean'] },
  season: 'winter', longevity: 4, sillage: 4, image: null, art: { c1: '#111', c2: '#222', shape: 'rect' },
  featured: false, isNew: false,
  sizes: [{ id: 'p-khamrah-100', label: '100 ml', size: 100, unit: 'ml', ml: 100, priceIQD: 45000, available: true }],
}
const data: MenuData = {
  store: { name: 'Lattafa Test', tagline: '', phone: '0750 730 8005', address: '', city: 'Duhok' },
  currency: { rate: 1460, usdEnabled: true },
  menu: { showPrices: true, hideSoldOut: false, whatsapp: '', heroDim: 45, hero: [] },
  products: [khamrah], updatedAt: 1,
}
const send = (lang: 'en' | 'ar') => act(() => {
  window.dispatchEvent(new MessageEvent('message', { origin: location.origin, source: window.parent, data: { type: PREVIEW.data, data, lang } }))
})

describe('note names in the reader\'s language', () => {
  it('answers in Arabic for an Arabic reader, and in English otherwise', () => {
    expect(noteWord('ar', 'Vanilla')).toBe('فانيليا')
    expect(noteWord('ar', 'Agarwood Oud')).toBe('عود')
    expect(noteWord('en', 'Vanilla')).toBe('Vanilla')
  })

  it('keeps a note it has never seen rather than dropping it', () => {
    // a perfume added later may carry a note this dictionary predates: show it as written, do not blank it
    expect(noteWord('ar', 'Szechuan Pepper')).toBe('Szechuan Pepper')
    expect(noteWord('ar', '')).toBe('')
  })

  it('matches however the note is spaced or cased', () => {
    expect(noteWord('ar', 'vanilla')).toBe('فانيليا')
    expect(noteWord('ar', '  Pink Pepper  ')).toBe('فلفل وردي')
  })

  it('leaves no English behind in the Arabic dictionary', () => {
    const latin = Object.entries(NOTES_AR).filter(([, v]) => /[A-Za-z]/.test(v))
    expect(latin).toEqual([])
  })

  it('gives every note a translation of its own', () => {
    const seen = new Map<string, string>()
    const clashes: string[] = []
    for (const [en, ar] of Object.entries(NOTES_AR)) {
      if (seen.has(ar)) clashes.push(`${seen.get(ar)} and ${en} both read "${ar}"`)
      else seen.set(ar, en)
    }
    expect(clashes).toEqual([])
  })
})

describe('the perfume sheet in Arabic', () => {
  beforeEach(() => {
    localStorage.clear()
    useUI.setState({ lang: 'en' })
    window.history.replaceState(null, '', '/menu/?preview=1')
  })
  afterEach(() => { cleanup(); window.history.replaceState(null, '', '/') })

  it('writes the notes in Arabic, and back in English when the reader switches', async () => {
    render(<MenuApp />)
    send('ar')
    await userEvent.click(screen.getAllByRole('button', { name: 'خمرة' })[0])
    const sheet = screen.getByRole('dialog', { name: 'خمرة' })
    expect(within(sheet).getByText('قرفة')).toBeInTheDocument()      // Cinnamon
    expect(within(sheet).getByText('تمر')).toBeInTheDocument()       // Dates
    expect(within(sheet).getByText('حبة التونكا')).toBeInTheDocument() // Tonka Bean
    expect(within(sheet).queryByText('Cinnamon')).toBeNull()
    expect(within(sheet).queryByText('Tonka Bean')).toBeNull()

    send('en')
    expect(within(screen.getByRole('dialog')).getByText('Cinnamon')).toBeInTheDocument()
    expect(within(screen.getByRole('dialog')).queryByText('قرفة')).toBeNull()
  })

  it('finds a perfume by its Arabic note', async () => {
    render(<MenuApp />)
    send('ar')
    const box = screen.getByRole('searchbox')
    await userEvent.type(box, 'فانيليا')
    expect(screen.getAllByRole('button', { name: 'خمرة' })).not.toHaveLength(0)

    await userEvent.clear(box)
    await userEvent.type(box, 'زعفران') // saffron: not one of Khamrah's notes
    expect(screen.queryByRole('button', { name: 'خمرة' })).toBeNull()
  })
})
