// @vitest-environment jsdom
/**
 * Ordering from the menu: the guest builds a basket, says where it is going, and hands the whole thing to
 * their own WhatsApp. Nothing is sent to the shop's server — the guest presses send themselves.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useUI } from '@/store/ui'
import { PREVIEW, type MenuData, type MenuProduct } from './api'
import { MenuApp } from './MenuApp'
import { basket, delivery } from './order'

const perfume = (id: string, en: string, ar: string, priceIQD: number): MenuProduct => ({
  id, name: { en, ar, ku: '' }, description: { en: '', ar: '', ku: '' },
  brand: 'Lattafa', category: 'perfume', gender: 'unisex', concentration: 'EDP',
  scentFamilies: [], notes: { top: [], heart: [], base: [] }, season: 'all', longevity: 3, sillage: 3,
  image: null, art: { c1: '#111', c2: '#222', shape: 'rect' }, featured: false, isNew: false,
  sizes: [{ id: `${id}-100`, label: '100 ml', size: 100, unit: 'ml', ml: 100, priceIQD, available: true }],
})
const KHAMRAH = perfume('k', 'Khamrah', 'خمرة', 45000)
const ASAD = perfume('a', 'Asad', 'اسد', 35000)

const data = (o: Partial<MenuData> = {}): MenuData => ({
  store: { name: 'Lattafa', tagline: '', phone: '0750 111 2222', address: '', city: 'Duhok' },
  currency: { rate: 1460, usdEnabled: true },
  menu: { showPrices: true, hideSoldOut: false, whatsapp: '', heroDim: 45, hero: [] },
  products: [KHAMRAH, ASAD], updatedAt: 1, ...o,
})
const send = (d: MenuData, lang: 'en' | 'ar' = 'ar') => act(() => {
  window.dispatchEvent(new MessageEvent('message', { origin: location.origin, source: window.parent, data: { type: PREVIEW.data, data: d, lang } }))
})
const put = (variantId: string, qty = 1) => act(() => basket.set(variantId, qty))
/** The bar along the bottom, which opens the order panel. */
const openPanel = async () => userEvent.click(screen.getByRole('button', { name: /الطلب ·/ }))
const panel = () => screen.getByRole('dialog', { name: 'طلبك' })
const box = (label: string) => within(panel()).getByLabelText(label)
const fillAndSend = async (who = { city: 'دهوك', address: 'مزي مول', phone: '0750 123 4567' }) => {
  await userEvent.type(box('المدينة'), who.city)
  await userEvent.type(box('العنوان'), who.address)
  await userEvent.type(box('رقم الهاتف'), who.phone)
  await userEvent.click(within(panel()).getByRole('button', { name: 'إرسال الطلب' }))
}
const sentText = () => decodeURIComponent(String((window.open as ReturnType<typeof vi.fn>).mock.calls[0][0]).split('text=')[1])

describe('the order panel', () => {
  beforeEach(() => {
    localStorage.clear()
    basket.clear()
    useUI.setState({ lang: 'ar' })
    window.history.replaceState(null, '', '/menu/?preview=1')
    vi.stubGlobal('open', vi.fn())
  })
  afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState(null, '', '/') })

  it('asks for the city, the address and the phone, in that order, and opens WhatsApp with them', async () => {
    render(<MenuApp />)
    send(data())
    put('k-100'); put('a-100', 2)
    await openPanel()

    const labels = [...panel().querySelectorAll('label')].map((l) => l.textContent?.trim())
    expect(labels).toEqual(['المدينة', 'العنوان', 'رقم الهاتف'])

    await fillAndSend()
    expect(window.open).toHaveBeenCalledTimes(1)
    expect(String((window.open as ReturnType<typeof vi.fn>).mock.calls[0][0])).toMatch(/^https:\/\/wa\.me\/9647501112222\?text=/)
    const text = sentText()
    expect(text).toContain('• خمرة — 100 ml × 1 — 45,000')
    expect(text).toContain('• اسد — 100 ml × 2 — 70,000')
    expect(text).toContain('المدينة: دهوك')
    expect(text).toContain('العنوان: مزي مول')
    expect(text).toContain('الهاتف: ‎0750 123 4567')
  })

  it('refuses to send with a blank city or address, saying which', async () => {
    render(<MenuApp />)
    send(data())
    put('k-100')
    await openPanel()

    await userEvent.click(within(panel()).getByRole('button', { name: 'إرسال الطلب' }))
    expect(within(panel()).getByRole('alert')).toHaveTextContent('يرجى كتابة المدينة.')
    expect(window.open).not.toHaveBeenCalled()

    await userEvent.type(box('المدينة'), 'دهوك')
    await userEvent.click(within(panel()).getByRole('button', { name: 'إرسال الطلب' }))
    expect(within(panel()).getByRole('alert')).toHaveTextContent('يرجى كتابة العنوان الذي نوصل إليه.')
    expect(window.open).not.toHaveBeenCalled()
  })

  it('takes a phone written in Arabic-Indic digits', async () => {
    render(<MenuApp />)
    send(data())
    put('k-100')
    await openPanel()
    await fillAndSend({ city: 'دهوك', address: 'مزي مول', phone: '٠٧٥٠١٢٣٤٥٦٧' })
    expect(within(panel()).queryByRole('alert')).toBeNull()
    expect(window.open).toHaveBeenCalledTimes(1)
    expect(sentText()).toContain('الهاتف: ‎٠٧٥٠١٢٣٤٥٦٧')
  })

  it('keeps the basket after sending, and empties it only when asked', async () => {
    render(<MenuApp />)
    send(data())
    put('k-100', 3)
    await openPanel()
    await fillAndSend()
    expect(basket.units()).toBe(3) // WhatsApp may not have opened; nothing is lost yet

    await userEvent.click(within(panel()).getByRole('button', { name: 'إفراغ السلة' }))
    expect(basket.units()).toBe(0)
  })

  it('cannot send when every size in the basket has left the menu', async () => {
    render(<MenuApp />)
    send(data())
    put('k-100')
    send(data({ products: [ASAD] })) // Khamrah withdrawn while it sat in the basket
    await openPanel()
    expect(within(panel()).getByRole('button', { name: 'إرسال الطلب' })).toBeDisabled()
    expect(within(panel()).getByText('لم تختر شيئاً بعد. اضغط «أضف» على أي عطر.')).toBeInTheDocument()
  })

  it('fills the three boxes from last time', async () => {
    delivery.save({ city: 'أربيل', address: 'عنكاوا', phone: '0751 000 1111' })
    render(<MenuApp />)
    send(data())
    put('k-100')
    await openPanel()
    expect(box('المدينة')).toHaveValue('أربيل')
    expect(box('العنوان')).toHaveValue('عنكاوا')
    expect(box('رقم الهاتف')).toHaveValue('0751 000 1111')
  })

  it('names the perfumes and sizes but no prices when the shop has hidden them', async () => {
    render(<MenuApp />)
    send(data({ menu: { showPrices: false, hideSoldOut: false, whatsapp: '', heroDim: 45, hero: [] } }))
    put('k-100')
    await openPanel()
    await fillAndSend()
    const text = sentText()
    expect(text).toContain('• خمرة — 100 ml × 1')
    expect(text).not.toContain('المجموع')
    expect(text).not.toMatch(/45,000/)
  })
})

describe('the WhatsApp button on a perfume', () => {
  beforeEach(() => {
    localStorage.clear()
    basket.clear()
    useUI.setState({ lang: 'ar' })
    window.history.replaceState(null, '', '/menu/?preview=1')
    vi.stubGlobal('open', vi.fn())
  })
  afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState(null, '', '/') })

  it('puts the perfume in the basket and opens the order panel, instead of leaving for WhatsApp', async () => {
    render(<MenuApp />)
    send(data())
    await userEvent.click(screen.getAllByRole('button', { name: 'خمرة' })[0])
    const sheet = screen.getByRole('dialog', { name: 'خمرة' })
    expect(within(sheet).queryByRole('link', { name: /اطلب عبر واتساب/ })).toBeNull() // no longer a way out of the page

    await userEvent.click(within(sheet).getByRole('button', { name: /اطلب عبر واتساب/ }))
    expect(basket.qtyOf('k-100')).toBe(1)
    expect(within(panel()).getByLabelText('المدينة')).toBeInTheDocument()
    expect(window.open).not.toHaveBeenCalled() // nothing leaves until the address is given
  })
})

describe('when the order cannot actually reach the shop', () => {
  beforeEach(() => {
    localStorage.clear()
    basket.clear()
    useUI.setState({ lang: 'ar' })
    window.history.replaceState(null, '', '/menu/?preview=1')
    vi.stubGlobal('open', vi.fn())
  })
  afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState(null, '', '/') })

  it('offers no way to order at all when the shop has no usable WhatsApp number', async () => {
    render(<MenuApp />)
    send(data({ store: { name: 'Lattafa', tagline: '', phone: '', address: '', city: 'Duhok' } }))
    put('k-100')
    expect(screen.queryByRole('button', { name: /الطلب ·/ })).toBeNull() // no bar promising an order it cannot send
    await userEvent.click(screen.getAllByRole('button', { name: 'خمرة' })[0])
    expect(within(screen.getByRole('dialog', { name: 'خمرة' })).queryByRole('button', { name: /اطلب عبر واتساب/ })).toBeNull()
  })

  it('leaves a link to tap when the browser refused to open WhatsApp', async () => {
    render(<MenuApp />)
    send(data())
    put('k-100')
    await openPanel()
    await fillAndSend()
    const again = within(panel()).getByRole('link', { name: /لم يفتح/ })
    expect(again.getAttribute('href')).toMatch(/^https:\/\/wa\.me\/9647501112222\?text=/)
    expect(decodeURIComponent(again.getAttribute('href')!.split('text=')[1])).toContain('المدينة: دهوك')
  })

  it('does not send the guest to an empty panel from a size that is sold out', async () => {
    const twoSizes: MenuProduct = {
      ...KHAMRAH,
      sizes: [
        { id: 'k-50', label: '50 ml', size: 50, unit: 'ml', ml: 50, priceIQD: 30000, available: false },
        { id: 'k-100', label: '100 ml', size: 100, unit: 'ml', ml: 100, priceIQD: 45000, available: true },
      ],
    }
    render(<MenuApp />)
    send(data({ products: [twoSizes] }))
    await userEvent.click(screen.getAllByRole('button', { name: 'خمرة' })[0])
    const sheet = screen.getByRole('dialog', { name: 'خمرة' })
    await userEvent.click(within(sheet).getByRole('radio', { name: /50 ml/ }))
    expect(within(sheet).queryByRole('button', { name: /اطلب عبر واتساب/ })).toBeNull()
    expect(basket.units()).toBe(0)
  })

  it('lets the guest empty a basket whose sizes have all left the menu', async () => {
    render(<MenuApp />)
    send(data())
    put('k-100')
    send(data({ products: [ASAD] }))
    await openPanel()
    await userEvent.click(within(panel()).getByRole('button', { name: 'إفراغ السلة' }))
    expect(basket.units()).toBe(0)
  })
})
