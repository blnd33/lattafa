// @vitest-environment jsdom
/**
 * The WhatsApp order a customer sends about one perfume: what it says, in which languages, and how the bottle's
 * picture travels with it.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { I18nText } from '@/data/types'
import { delivery, orderMessage, photoUrl } from './order'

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
