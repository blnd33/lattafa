/**
 * Ordering from the menu: a shop picks sizes, says who they are, and sends it. It is a request, not a sale —
 * no prices are agreed here; the delegate takes the order and settles the money when the goods are handed over.
 * The basket is kept on the phone so a reload (or a slow signal) never loses it.
 */
import { useSyncExternalStore } from 'react'
import type { I18nText, Lang } from '@/data/types'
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

/* ───────── asking about one perfume on WhatsApp ───────── */

/**
 * The WhatsApp message for a single perfume: the customer's own language first, then the same line in Arabic,
 * because the shop answers in Arabic whoever is asking. A customer already reading Arabic gets the one line.
 *
 * `priceIQD` is null when the shop has chosen not to show prices — then the message asks without naming one.
 * `photo` is appended as a plain address so WhatsApp shows the bottle under the message; it is left out when the
 * picture is attached to the message itself instead (see `photoFile`).
 */
export function orderMessage(
  { lang, name, label, priceIQD }: { lang: Lang; name: I18nText; label: string; priceIQD: number | null },
  photo?: string | null,
): string {
  const line = (l: Lang) => [
    `${menuWord(l, 'wa_hello')} ${name[l] || name.en || name.ar || name.ku}`,
    label,
    priceIQD === null ? null : `${fmt(priceIQD)} ${menuWord(l, 'iqd')}`,
  ].filter(Boolean).join(' — ')

  const said = lang === 'ar' ? [line('ar')] : [line(lang), line('ar')]
  return photo ? `${said.join('\n')}\n\n${photo}` : said.join('\n')
}

/** The product picture as a whole address, which is what WhatsApp needs to show it. */
export function photoUrl(image: string | null): string | null {
  if (!image) return null
  try { return new URL(image, location.origin).href } catch { return null }
}

/**
 * Whether the picture can be put *in* the message on this device.
 *
 * `wa.me` carries nothing but text, so the only way to attach the bottle is the phone's own share sheet, which
 * hands WhatsApp the file with the message as its caption. A desktop share sheet has no WhatsApp in it, so there
 * the link is left to do what it always did. Answered without waiting, so the fallback still counts as the tap
 * that opened WhatsApp.
 */
export function canSharePhotos(): boolean {
  try {
    if (!matchMedia('(any-pointer: coarse)').matches) return false
    return !!navigator.canShare?.({ files: [new File([], 'perfume.jpg', { type: 'image/jpeg' })] })
  } catch { return false }
}

/** The picture as a file to attach. `null` when it cannot be read or WhatsApp would not take it — send the link instead. */
export async function photoFile(image: string, name: string): Promise<File | null> {
  try {
    const r = await fetch(image)
    if (!r.ok) return null
    const blob = await r.blob()
    if (!blob.type.startsWith('image/')) return null
    const ext = blob.type.slice('image/'.length).replace('jpeg', 'jpg')
    const file = new File([blob], `${name.replace(/[^\p{L}\p{N} ]/gu, '').trim() || 'perfume'}.${ext}`, { type: blob.type })
    return navigator.canShare?.({ files: [file] }) ? file : null
  } catch { return null }
}

/* ───────── sending the whole basket to the shop ───────── */

export interface OrderSender { shopName: string; phone: string; note: string }

/**
 * Sends the order. Returns its number, which the shop can quote on the phone.
 * Throws `'busy'` when too many orders came from here in the last hour, `'gone'` when something is no longer on sale.
 */
export async function placeOrder(who: OrderSender): Promise<number> {
  const items = lines.filter((l) => l.qty > 0)
  if (!items.length) throw new Error('empty')
  const r = await fetch('/api/v1/orders', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ shopName: who.shopName.trim(), phone: who.phone.trim(), note: who.note.trim(), items }),
  })
  if (r.status === 429) throw new Error('busy')
  if (!r.ok) {
    const code = await r.json().then((b: { error?: { code?: string } }) => b.error?.code).catch(() => undefined)
    throw new Error(code === 'product_unavailable' ? 'gone' : 'failed')
  }
  const { order } = (await r.json()) as { order: { number: number } }
  basket.clear()
  return order.number
}
