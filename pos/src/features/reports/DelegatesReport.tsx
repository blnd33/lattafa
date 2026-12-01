import { useQuery } from '@tanstack/react-query'
import { HandCoins } from 'lucide-react'
import { Avatar, Card, EmptyState, Spinner, Stat } from '@/components/ui/Controls'
import { Button } from '@/components/ui/Button'
import { useConfirm } from '@/components/ui/Modal'
import { useAction } from '@/hooks/queries'
import { useT } from '@/i18n'
import { fmt, fmtUSD } from '@/lib/money'
import { api } from '@/services/api'
import { toast } from '@/store/toast'

/** Money in the currency it was taken in: delegates sell in dollars, as a rule. */
export interface InCurrency { usd: number; iqd: number }
type Counted = InCurrency & { bills: number }
export interface DelegateSummaryRow {
  id: string; name: string; color: string
  bills: number; units: number; sold: InCurrency; received: Counted; waiting: Counted
  cashIQD: number; cashUSD: number
}
export interface DelegatesSummary {
  from: number; to: number
  delegates: DelegateSummaryRow[]
  totals: { bills: number; units: number; sold: InCurrency; received: Counted; waiting: Counted; cashIQD: number; cashUSD: number }
}

export const delegatesSummary = (from: number, to: number) => api<DelegatesSummary>('GET', `/delegates-summary?from=${from}&to=${to}`)
const receiveMoney = (id: string) => api<{ bills: number; sold: InCurrency; cashIQD: number; cashUSD: number }>('POST', `/delegates/${id}/receive-cash`, {})

/** "$1,240.50", "$1,240.50 + 25,000 IQD", or dinars alone when nothing was in dollars. */
export function money(m: InCurrency): string {
  if (m.usd === 0 && m.iqd !== 0) return `${fmt(m.iqd)} IQD`
  return `$${fmtUSD(m.usd)}${m.iqd !== 0 ? ` + ${fmt(m.iqd)} IQD` : ''}`
}

/**
 * POS → Reports → Delegates: what each delegate sold, in dollars, kept apart from the shop's sales. Receiving a
 * delegate's money adds his bills not received yet to the shop's sales, on the day it is received (today).
 */
export function DelegatesReport({ from, to }: { from: number; to: number }) {
  const t = useT()
  const confirm = useConfirm()
  const q = useQuery({ queryKey: ['delegates-summary', from, to], queryFn: () => delegatesSummary(from, to) })
  const receive = useAction(receiveMoney)

  const onReceive = async (d: DelegateSummaryRow) => {
    const cash = money({ usd: d.cashUSD, iqd: d.cashIQD })
    if (!(await confirm({ title: t('rep.dl_receive_title', { name: d.name }), message: t('rep.dl_receive_msg', { n: d.waiting.bills, amount: money(d.waiting), cash }), confirmLabel: t('rep.dl_receive') }))) return
    const r = await receive(d.id)
    if (r) toast.success(t('rep.dl_received_ok', { amount: money(r.sold), n: r.bills }))
  }

  if (q.isLoading || !q.data) return <div className="grid place-items-center py-16"><Spinner className="size-9" /></div>
  const { delegates, totals } = q.data
  return (
    <div className="space-y-4">
      <p className="text-sm text-fg-2">{t('rep.dl_hint')}</p>
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat tone="gold" label={t('rep.dl_sold')} value={<span className="num">{money(totals.sold)}</span>} sub={t('rep.dl_sold_sub', { n: totals.bills, u: totals.units })} />
        <Stat tone="ok" label={t('rep.dl_received')} value={<span className="num">{money(totals.received)}</span>} sub={t('rep.dl_bills_n', { n: totals.received.bills })} />
        <Stat label={t('rep.dl_waiting')} value={<span className="num">{money(totals.waiting)}</span>} sub={t('rep.dl_bills_n', { n: totals.waiting.bills })} />
        <Stat label={t('rep.dl_cash')} value={<span className="num">{money({ usd: totals.cashUSD, iqd: totals.cashIQD })}</span>} />
      </div>

      {!delegates.length ? <Card><EmptyState title={t('rep.dl_none')} className="py-8" /></Card> : (
        <ul className="space-y-2.5">
          {delegates.map((d) => {
            const nothing = d.waiting.bills === 0 && d.cashIQD === 0 && d.cashUSD === 0
            return (
              <li key={d.id}>
                <Card className="flex flex-wrap items-center gap-x-5 gap-y-3">
                  <div className="flex min-w-[12rem] flex-1 items-center gap-3">
                    <Avatar name={d.name} color={d.color} size={44} />
                    <div className="min-w-0">
                      <p className="truncate font-semibold">{d.name}</p>
                      <p className="text-xs text-fg-2">{t('rep.dl_sold_sub', { n: d.bills, u: d.units })}</p>
                    </div>
                  </div>
                  <Figure label={t('rep.dl_sold')} value={money(d.sold)} strong />
                  <Figure label={t('rep.dl_received')} value={money(d.received)} />
                  <Figure label={t('rep.dl_waiting')} value={money(d.waiting)} warn={d.waiting.bills > 0} />
                  <Figure label={t('rep.dl_cash')} value={money({ usd: d.cashUSD, iqd: d.cashIQD })} />
                  <Button variant={nothing ? 'secondary' : 'primary'} icon={<HandCoins className="size-5" />} disabled={nothing} loading={receive.busy}
                    onClick={() => void onReceive(d)}>{nothing ? t('rep.dl_nothing') : t('rep.dl_receive')}</Button>
                </Card>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}

function Figure({ label, value, strong, warn }: { label: string; value: string; strong?: boolean; warn?: boolean }) {
  return (
    <div className="min-w-[7.5rem]">
      <p className="text-xs text-fg-2">{label}</p>
      <p className={['num whitespace-nowrap', strong ? 'text-lg font-semibold' : 'font-medium', warn ? 'text-warn-fg' : ''].join(' ')}>{value}</p>
    </div>
  )
}
