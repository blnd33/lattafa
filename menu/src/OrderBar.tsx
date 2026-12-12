import { useState } from 'react'
import { Check, Minus, Plus, ShoppingBag, X } from 'lucide-react'
import { cn } from '@/components/ui/cn'
import { useMenuT } from './i18n'
import { basket, basketItems, basketMessage, delivery, photoUrl, useBasket, type Delivery } from './order'
import { menuSettings, orderNumber, type MenuData } from './api'

/** "− 2 +" next to a size, on the product sheet. */
export function AddSize({ variantId, disabled }: { variantId: string; disabled?: boolean }) {
  const t = useMenuT()
  useBasket()
  const qty = basket.qtyOf(variantId)
  if (disabled) return null
  if (qty === 0) {
    return (
      <button type="button" onClick={() => basket.add(variantId)}
        className="inline-flex min-h-11 items-center gap-1.5 rounded-2xl border border-gold/60 px-3 text-sm font-semibold text-gold-light transition hover:bg-gold/15">
        <Plus className="size-4" />{t('add')}
      </button>
    )
  }
  return (
    <div className="inline-flex min-h-11 items-center gap-1 rounded-2xl border border-gold bg-gold/15 px-1.5">
      <button type="button" aria-label={t('remove')} onClick={() => basket.add(variantId, -1)} className="grid size-9 place-items-center rounded-xl text-gold-light hover:bg-gold/20"><Minus className="size-4" /></button>
      <span className="num min-w-6 text-center text-sm font-semibold text-gold-light">{qty}</span>
      <button type="button" aria-label={t('add')} onClick={() => basket.add(variantId)} className="grid size-9 place-items-center rounded-xl text-gold-light hover:bg-gold/20"><Plus className="size-4" /></button>
    </div>
  )
}

/** The bar along the bottom once something is chosen, and the form behind it. */
export function OrderBar({ data, lang, open, onOpenChange }: { data: MenuData; lang: string; open: boolean; onOpenChange: (open: boolean) => void }) {
  const t = useMenuT()
  useBasket()
  const [sent, setSent] = useState<string | null>(null)
  const units = basket.units()
  const items = basketItems(data.products)
  const close = () => { setSent(null); onOpenChange(false) }
  // with no number to send to there is nothing to offer: the sheet already hides its button for the same reason
  if (!orderNumber(data)) return null
  if (!units && !open) return null
  return (
    <>
      {units > 0 && !open && (
        <div className="fixed inset-x-0 bottom-0 z-40 p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
          <button type="button" onClick={() => onOpenChange(true)}
            className="mx-auto flex min-h-14 w-full max-w-md items-center justify-center gap-2.5 rounded-2xl bg-gradient-to-b from-gold-light to-gold px-5 font-semibold text-ink shadow-lg hover:brightness-105">
            <ShoppingBag className="size-5" />{t('basket_n', { n: units })}
          </button>
        </div>
      )}
      {open && (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-ink/70 p-0 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-label={t('basket')}>
          <div dir={lang === 'en' ? 'ltr' : 'rtl'} className="max-h-[92dvh] w-full max-w-md overflow-y-auto rounded-t-3xl bg-surface p-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] shadow-xl sm:rounded-3xl">
            {sent
              ? <Sent link={sent} onClose={close} />
              : <Form items={items} data={data} onClose={close} onSent={setSent} />}
          </div>
        </div>
      )}
    </>
  )
}

/**
 * The order is now in the guest's own WhatsApp, waiting for them to press send — which may not happen, so the
 * basket is left exactly as it was. Emptying it is a tap of its own.
 *
 * `window.open` cannot tell us whether it worked — with `noopener` it returns null either way, and an in-app
 * browser (Instagram, TikTok) may refuse it outright. So the order is also offered here as a plain link: a guest
 * looking at a page that never opened has something to press rather than a false assurance.
 */
function Sent({ link, onClose }: { link: string; onClose: () => void }) {
  const t = useMenuT()
  return (
    <div className="py-4 text-center">
      <span className="mx-auto mb-3 grid size-14 place-items-center rounded-full bg-gold/20 text-gold-light"><Check className="size-7" /></span>
      <h2 className="font-serif text-2xl font-semibold">{t('sent_title')}</h2>
      <p className="mt-2 text-sm text-fg-2">{t('wa_opened')}</p>
      <a href={link} target="_blank" rel="noopener noreferrer" className="mt-3 inline-block text-sm font-medium text-gold-light underline underline-offset-4">{t('wa_retry')}</a>
      <button type="button" onClick={onClose} className="mt-5 min-h-12 w-full rounded-2xl bg-gradient-to-b from-gold-light to-gold font-semibold text-ink">{t('sent_done')}</button>
      <button type="button" onClick={() => { basket.clear(); onClose() }} className="mt-2 min-h-11 w-full rounded-2xl text-sm font-medium text-fg-2 hover:bg-surface-2">{t('empty_now')}</button>
    </div>
  )
}

/** Guests here write their number in either set of digits, so both count. */
const digits = (s: string) => (s.match(/[0-9٠-٩۰-۹]/g) ?? []).length

function Form({ items, data, onClose, onSent }: { items: ReturnType<typeof basketItems>; data: MenuData; onClose: () => void; onSent: (link: string) => void }) {
  const t = useMenuT()
  const [who, setWho] = useState<Delivery>(() => delivery.read())
  const [error, setError] = useState('')
  const field = 'mt-1 min-h-12 w-full rounded-2xl border border-line bg-surface-2 px-3.5 text-base outline-none focus:border-gold'
  const set = (k: keyof Delivery) => (e: { target: { value: string } }) => setWho((w) => ({ ...w, [k]: e.target.value }))

  const send = () => {
    if (!who.city.trim()) return setError(t('need_city'))
    if (!who.address.trim()) return setError(t('need_address'))
    if (digits(who.phone) < 6) return setError(t('need_phone'))
    setError('')
    delivery.save(who)
    const text = basketMessage(items, who, {
      showPrices: menuSettings(data).showPrices,
      photo: items.length === 1 ? photoUrl(items[0].product.image) : null,
    })
    const link = `https://wa.me/${orderNumber(data)}?text=${encodeURIComponent(text)}`
    try { window.open(link, '_blank', 'noopener') } catch { /* the link below is the way through */ }
    onSent(link)
  }

  return (
    <>
      <div className="mb-3 flex items-center justify-between gap-3">
        <h2 className="font-serif text-xl font-semibold">{t('basket')}</h2>
        <button type="button" aria-label={t('close')} onClick={onClose} className="grid size-10 place-items-center rounded-xl text-fg-2 hover:bg-surface-2"><X className="size-5" /></button>
      </div>

      {items.length === 0 ? (
        <div className="py-6 text-center">
          <p className="text-sm text-fg-2">{t('empty_basket')}</p>
          {/* a basket whose perfumes the shop has since withdrawn still counts on the bar: this is the way to be rid of it */}
          {basket.units() > 0 && (
            <button type="button" onClick={() => { basket.clear(); onClose() }} className="mt-4 min-h-11 rounded-2xl border border-line px-4 text-sm font-medium text-fg-2 hover:bg-surface-2">{t('empty_now')}</button>
          )}
        </div>
      ) : (
        <ul className="mb-4 divide-y divide-line rounded-2xl border border-line">
          {items.map(({ product, size, qty }) => (
            <li key={size.id} className="flex items-center gap-3 p-3">
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-semibold">{product.name.en || product.name.ar}</p>
                <p className="num text-xs text-fg-2">{size.label}</p>
              </div>
              <div className="inline-flex items-center gap-1">
                <button type="button" aria-label={t('remove')} onClick={() => basket.add(size.id, -1)} className="grid size-9 place-items-center rounded-xl bg-surface-2"><Minus className="size-4" /></button>
                <span className="num min-w-7 text-center text-sm font-semibold">{qty}</span>
                <button type="button" aria-label={t('add')} onClick={() => basket.add(size.id)} className="grid size-9 place-items-center rounded-xl bg-surface-2"><Plus className="size-4" /></button>
              </div>
            </li>
          ))}
        </ul>
      )}

      <label className="block text-sm font-medium">{t('city')}
        <input className={field} value={who.city} onChange={set('city')} placeholder={t('city_ph')} autoComplete="address-level2" />
      </label>
      <label className="mt-3 block text-sm font-medium">{t('address')}
        <textarea className={cn(field, 'min-h-20 py-2.5')} value={who.address} onChange={set('address')} placeholder={t('address_ph')} rows={2} autoComplete="street-address" />
      </label>
      <label className="mt-3 block text-sm font-medium">{t('your_phone')}
        <input className={cn(field, 'num')} dir="ltr" inputMode="tel" value={who.phone} onChange={set('phone')} placeholder={t('your_phone_ph')} autoComplete="tel" />
      </label>

      {error && <p role="alert" className="mt-3 rounded-xl bg-danger-bg px-3 py-2.5 text-sm text-danger-fg">{error}</p>}
      <button type="button" disabled={items.length === 0} onClick={send}
        className="mt-4 min-h-14 w-full rounded-2xl bg-gradient-to-b from-gold-light to-gold font-semibold text-ink disabled:opacity-60">
        {t('send_order')}
      </button>
    </>
  )
}
