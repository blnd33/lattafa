import { useState } from 'react'
import { Tag } from 'lucide-react'
import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Field'
import { pick, useT } from '@/i18n'
import { useUI } from '@/store/ui'
import { setMyPrice } from '../field'
import { useAct, useMeta } from '../hooks'
import { Modal } from '@/components/ui/Modal'
import type { Product, Variant } from '@/data/types'

/**
 * Pricing what you sell. The stock is the shop's own (one stock for the shop and its delegates), so there is no
 * stocking up here. A price needs a connection, because the next sync replaces the phone's prices with the
 * server's — a price typed on a dead connection would quietly vanish, so the delegate is told to try again instead.
 */
export function MyPriceSheet({ item, onClose, onDone }: {
  item: { variant: Variant; product: Product; ownCents: number | null } | null
  onClose: () => void
  onDone: () => void
}) {
  const t = useT()
  const lang = useUI((s) => s.lang)
  const { data: meta } = useMeta()
  const [text, setText] = useState(item?.ownCents != null ? (item.ownCents / 100).toFixed(2) : '')

  const shopCents = item?.variant.wholesaleUSDCents ?? 0
  const save = useAct(async () => {
    if (!item) return
    const clean = text.replace(/[^\d.]/g, '')
    await setMyPrice(item.variant.id, clean === '' ? null : Math.round(Number(clean) * 100))
    onDone()
    onClose()
  }, t('dl.price_saved'))

  if (!item) return null

  return (
    <Modal open onClose={onClose} title={pick(item.product.name, lang)} size="lg">
      <div className="space-y-3">
        <p className="text-sm text-fg-2">{t('dl.my_price_hint')}</p>

        <Input type="text" inputMode="decimal" dir="ltr" value={text} onChange={(e) => setText(e.target.value)}
          aria-label={t('dl.my_price')} placeholder={shopCents > 0 ? (shopCents / 100).toFixed(2) : '0.00'} big />

        <p className="num text-xs text-fg-2">
          {shopCents > 0
            ? t('dl.shop_price_is', { amount: `$${(shopCents / 100).toFixed(2)}` })
            : t('dl.shop_has_no_price', { rate: String(meta?.settings?.currency.rate ?? 1460) })}
        </p>

        <Button variant="primary" size="lg" block icon={<Tag className="size-5" />} disabled={save.busy} onClick={() => void save()}>
          {text.trim() === '' ? t('dl.use_shop_price') : t('common.save')}
        </Button>
      </div>
    </Modal>
  )
}
