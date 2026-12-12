/**
 * Ordering from the menu: the guest picks sizes, says where it should go, and hands the whole order to their own
 * WhatsApp. It is a request, not a sale — the shop replies to confirm before anything is sent out. The basket and
 * the address are kept on the phone so a reload (or a slow signal) never loses either.
 */
import { useSyncExternalStore } from 'react'
import { fmt } from '@/lib/money'
import type { MenuProduct, MenuSize } from './api'
import { menuWord } from './i18n'

export interface BasketLine { variantId: string; qty: number }
const KEY = 'lattafa-menu-basket'
const MAX_LINES = 60
const MAX_QTY = 500

const read = (): BasketLine[] => {
  try {
    const raw: unknown = JSON.parse(localStorage.getItem(KEY) ?? '[]')
    if (!Array.isArray(raw)) return []
    return raw.filter((l): l is BasketLine => !!l && typeof (l as BasketLine).variantId === 'string' && Number.isFinite((l as BasketLine).qty)).slice(0, MAX_LINES)
  } catch { return [] }
}

let lines: BasketLine[] = read()
const listeners = new Set<() => void>()
const save = (next: BasketLine[]) => {
  lines = next
  try { localStorage.setItem(KEY, JSON.stringify(next)) } catch { /* private mode: the basket lives for this visit only */ }
  listeners.forEach((f) => f())
}

export const basket = {
  lines: () => lines,
  qtyOf: (variantId: string) => lines.find((l) => l.variantId === variantId)?.qty ?? 0,
  units: () => lines.reduce((n, l) => n + l.qty, 0),
  set(variantId: string, qty: number) {
    const q = Math.max(0, Math.min(MAX_QTY, Math.round(qty)))
    const without = lines.filter((l) => l.variantId !== variantId)
    save(q === 0 ? without : [...without, { variantId, qty: q }].slice(-MAX_LINES))
  },
  add(variantId: string, by = 1) { this.set(variantId, this.qtyOf(variantId) + by) },
  clear() { save([]) },
}

/* ───────── where the order is going ───────── */

/** Where the guest wants it delivered, and the number to call about it. */
export interface Delivery { city: string; address: string; phone: string }

const DELIVERY_KEY = 'lattafa-menu-delivery'
const NOWHERE: Delivery = { city: '', address: '', phone: '' }
const str = (v: unknown) => (typeof v === 'string' ? v : null)

/**
 * Kept on the guest's own phone, beside the basket, so a returning customer taps once instead of writing their
 * address again. Nothing about them is sent anywhere until they press send in WhatsApp themselves.
 */
export const delivery = {
  read(): Delivery {
    try {
      const raw: unknown = JSON.parse(localStorage.getItem(DELIVERY_KEY) ?? 'null')
      if (!raw || typeof raw !== 'object') return { ...NOWHERE }
      const { city, address, phone } = raw as Record<string, unknown>
      const [c, a, p] = [str(city), str(address), str(phone)]
      return c === null || a === null || p === null ? { ...NOWHERE } : { city: c, address: a, phone: p }
    } catch { return { ...NOWHERE } }
  },
  save(d: Delivery) {
    try { localStorage.setItem(DELIVERY_KEY, JSON.stringify(d)) } catch { /* private mode: this visit only */ }
  },
}

/** Re-renders the bar and the buttons whenever the basket changes. */
export function useBasket(): BasketLine[] {
  return useSyncExternalStore(
    (f) => { listeners.add(f); return () => listeners.delete(f) },
    () => lines,
    () => lines,
  )
}

/** What is in the basket, with the names to show — sizes that have since gone are dropped. */
export function basketItems(products: MenuProduct[]): { product: MenuProduct; size: MenuSize; qty: number }[] {
  const sizes = new Map(products.flatMap((p) => p.sizes.map((s) => [s.id, { product: p, size: s }] as const)))
  return lines.flatMap((l) => { const m = sizes.get(l.variantId); return m ? [{ ...m, qty: l.qty }] : [] })
}

/* ───────── the order, on its way to WhatsApp ───────── */

/**
 * The whole basket as one message, for the shop to read.
 *
 * Written in Arabic whatever language the guest was browsing in, because the shop reads Arabic — so the labels
 * below are plain text here rather than i18n keys. The perfume goes by its Arabic name where it has one.
 *
 * The bottle's picture only rides along when the order is a single perfume: WhatsApp draws a preview for one
 * address and there is nothing sensible for it to show when several are named.
 */
export function basketMessage(
  items: { product: MenuProduct; size: MenuSize; qty: number }[],
  who: Delivery,
  { showPrices, photo }: { showPrices: boolean; photo?: string | null },
): string {
  const iqd = menuWord('ar', 'iqd')
  const priced = showPrices ? items.filter((i) => i.size.priceIQD !== null) : []

  const lines = items.map(({ product, size, qty }) => {
    const name = product.name.ar || product.name.en || product.name.ku
    const money = showPrices && size.priceIQD !== null ? ` — ${fmt(size.priceIQD * qty)} ${iqd}` : ''
    return `• ${name} — ${size.label} × ${qty}${money}`
  })

  // A total is only a total when every line is in it: one "ask us for the price" size and the figure below
  // would read as the whole order while being short of it, which is the wrong thing to say on a money call.
  const whole = priced.length === items.length && priced.length > 0

  const blocks = [
    menuWord('ar', 'wa_hello'),
    lines.join('\n'),
    whole ? `المجموع: ${fmt(priced.reduce((n, i) => n + (i.size.priceIQD ?? 0) * i.qty, 0))} ${iqd}` : null,
    // the mark before the number keeps its groups in the order they were typed: an Arabic line would otherwise
    // lay 0750 123 4567 out right-to-left, and the shop would copy the number down backwards
    [`المدينة: ${who.city}`, `العنوان: ${who.address}`, `الهاتف: ‎${who.phone}`].join('\n'),
    items.length === 1 ? photo || null : null,
  ]
  return blocks.filter(Boolean).join('\n\n')
}

/** The product picture as a whole address, which is what WhatsApp needs to show it. */
export function photoUrl(image: string | null): string | null {
  if (!image) return null
  try { return new URL(image, location.origin).href } catch { return null }
}

/*
 * The menu used to post the basket to `/api/v1/orders` for a delegate to work. Since 12 December the whole order
 * goes to the shop's WhatsApp instead, at the owner's choosing, so nothing here reaches the server. The route and
 * the orders already in it are untouched.
 */
