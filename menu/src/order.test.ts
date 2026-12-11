// @vitest-environment jsdom
/**
 * The WhatsApp order a customer sends about one perfume: what it says, in which languages, and how the bottle's
 * picture travels with it.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { I18nText } from '@/data/types'
import { basketMessage, delivery, orderMessage, photoUrl } from './order'
import type { MenuProduct, MenuSize } from './api'

const eternal: I18nText = { en: 'Eternal Oud', ar: 'عود الأبدية', ku: 'عودی هەمیشەیی' }
const ask = { lang: 'en' as const, name: eternal, label: '100 ml', priceIQD: 55_000 }

describe('the WhatsApp order for one perfume', () => {
  it('says itself in the customer’s language and again in Arabic, which the shop reads', () => {
    expect(orderMessage(ask)).toBe(
      'Hello Lattafa, I would like to order: Eternal Oud — 100 ml — 55,000 IQD\n'
      + 'مرحباً لطافة، أود طلب: عود الأبدية — 100 ml — 55,000 د.ع',
    )
  })

  it('is one line for a customer already reading Arabic', () => {
    expect(orderMessage({ ...ask, lang: 'ar' })).toBe('مرحباً لطافة، أود طلب: عود الأبدية — 100 ml — 55,000 د.ع')
  })

  it('keeps Kurdish and adds the Arabic underneath', () => {
    const lines = orderMessage({ ...ask, lang: 'ku' }).split('\n')
    expect(lines).toHaveLength(2)
    expect(lines[0]).toBe('سڵاو لەتافە، دەمەوێت داوا بکەم: عودی هەمیشەیی — 100 ml — 55,000 دینار')
    expect(lines[1]).toContain('عود الأبدية')
  })

  it('names no price when the shop keeps its prices off the menu', () => {
    const message = orderMessage({ ...ask, priceIQD: null })
    expect(message).toBe('Hello Lattafa, I would like to order: Eternal Oud — 100 ml\nمرحباً لطافة، أود طلب: عود الأبدية — 100 ml')
    expect(message).not.toMatch(/55|IQD|د\.ع/)
  })

  it('falls back to the name it has when a perfume has no Arabic one', () => {
    expect(orderMessage({ ...ask, name: { en: 'Asad', ar: '', ku: '' } })).toContain('مرحباً لطافة، أود طلب: Asad')
  })

  it('ends with the picture’s address, after a blank line, so WhatsApp shows the bottle', () => {
    expect(orderMessage(ask, 'https://lattafa-system.com/storage/p/eternal.jpg'))
      .toBe(`${orderMessage(ask)}\n\nhttps://lattafa-system.com/storage/p/eternal.jpg`)
  })

  it('writes the picture’s address in full, since a relative one shows nothing in WhatsApp', () => {
    expect(photoUrl('/storage/products/eternal.jpg')).toBe(`${location.origin}/storage/products/eternal.jpg`)
    expect(photoUrl('https://cdn.example/eternal.jpg')).toBe('https://cdn.example/eternal.jpg')
    expect(photoUrl(null)).toBeNull() // a perfume with no photograph: the message goes on its own
  })
})

describe('the delivery details the guest gave last time', () => {
  beforeEach(() => localStorage.clear())

  it('starts empty, and comes back as it was saved', () => {
    expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
    delivery.save({ city: 'دهوك', address: 'مزي مول', phone: '0750 123 4567' })
    expect(delivery.read()).toEqual({ city: 'دهوك', address: 'مزي مول', phone: '0750 123 4567' })
  })

  it('ignores a stored value it cannot use', () => {
    localStorage.setItem('lattafa-menu-delivery', '{"city":42}')
    expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
    localStorage.setItem('lattafa-menu-delivery', 'not json')
    expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
  })

  it('survives a phone that refuses to store anything', () => {
    const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('denied') })
    const getItem = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('denied') })
    try {
      expect(() => delivery.save({ city: 'a', address: 'b', phone: 'c' })).not.toThrow()
      expect(delivery.read()).toEqual({ city: '', address: '', phone: '' })
    } finally { setItem.mockRestore(); getItem.mockRestore() }
  })
})

describe('the whole basket, written out for WhatsApp', () => {
  const who = { city: 'دهوك', address: 'مزي مول', phone: '0750 123 4567' }
  const line = (en: string, ar: string, label: string, priceIQD: number | null, qty: number) => ({
    product: { name: { en, ar, ku: '' } } as MenuProduct,
    size: { label, priceIQD } as MenuSize,
    qty,
  })

  it('names every perfume with its size, quantity and price, then the total and where it goes', () => {
    const m = basketMessage([line('Khamrah', 'خمرة', '100 ml', 45000, 1), line('Asad', 'اسد', '100 ml', 35000, 2)], who, { showPrices: true })
    expect(m).toContain('• خمرة — 100 ml × 1 — 45,000')
    expect(m).toContain('• اسد — 100 ml × 2 — 70,000')
    expect(m).toContain('المجموع: 115,000')
    expect(m).toContain('المدينة: دهوك')
    expect(m).toContain('العنوان: مزي مول')
    expect(m).toContain('الهاتف: 0750 123 4567')
  })

  it('leaves prices out when the shop has hidden them', () => {
    const m = basketMessage([line('Khamrah', 'خمرة', '100 ml', null, 2)], who, { showPrices: false })
    expect(m).toContain('• خمرة — 100 ml × 2')
    expect(m).not.toContain('المجموع')
    expect(m).not.toMatch(/\d{2},\d{3}/)
    expect(m).toContain('المدينة: دهوك')
  })

  it('uses the Arabic name, and falls back to English when there is none', () => {
    expect(basketMessage([line('Mystery', '', '50 ml', 1000, 1)], who, { showPrices: true })).toContain('• Mystery — 50 ml')
  })

  it('carries the bottle photo only when the order is one perfume', () => {
    const one = [line('Khamrah', 'خمرة', '100 ml', 45000, 1)]
    expect(basketMessage(one, who, { showPrices: true, photo: 'https://x/a.webp' })).toContain('https://x/a.webp')
    const two = [...one, line('Asad', 'اسد', '100 ml', 35000, 1)]
    expect(basketMessage(two, who, { showPrices: true, photo: 'https://x/a.webp' })).not.toContain('https://x/a.webp')
  })

  it('survives a long order and a long address through a wa.me link', () => {
    const many = Array.from({ length: 40 }, (_, i) => line(`P${i}`, `ع${i}`, '100 ml', 45000, 3))
    const m = basketMessage(many, { ...who, address: 'ا'.repeat(400) }, { showPrices: true })
    const url = `https://wa.me/9647501112222?text=${encodeURIComponent(m)}`
    expect(() => new URL(url)).not.toThrow()
    expect(decodeURIComponent(url.split('text=')[1])).toBe(m)
  })
})
