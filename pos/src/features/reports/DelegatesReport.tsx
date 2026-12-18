import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { HandCoins, Undo2 } from 'lucide-react'
import { Avatar, Card, EmptyState, Spinner, Stat } from '@/components/ui/Controls'
import { Button } from '@/components/ui/Button'
import { Field, Input } from '@/components/ui/Field'
import { Modal, useConfirm } from '@/components/ui/Modal'
import { useAction } from '@/hooks/queries'
import { useT } from '@/i18n'
import { fmtDateTime } from '@/lib/date'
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
  /** part payments since the last "Receive all", and what is left of them as credit for his next bills (IQD) */
  paidIQD?: number; paidUSD?: number; creditIQD?: number
  /** the last time the shop took money from him (part, or all), which can be undone if it was a mistake */
  lastReceive?: { at: number; kind: 'part' | 'all' } | null
}
export interface DelegatesSummary {
  from: number; to: number; rate?: number
  delegates: DelegateSummaryRow[]
  totals: { bills: number; units: number; sold: InCurrency; received: Counted; waiting: Counted; cashIQD: number; cashUSD: number; paidIQD?: number; paidUSD?: number }
}
type Received = { bills: number; sold: InCurrency }

export const delegatesSummary = (from: number, to: number) => api<DelegatesSummary>('GET', `/delegates-summary?from=${from}&to=${to}`)
const receiveAll = (id: string) => api<Received & { cashIQD: number; cashUSD: number }>('POST', `/delegates/${id}/receive-cash`, {})
const undoReceive = (id: string) => api<Received & { at: number; kind: string }>('POST', `/delegates/${id}/undo-receive`, {})
const receivePart = (id: string, usd: number, iqd: number) => api<Received & { creditIQD: number }>('POST', `/delegates/${id}/receive-part`, { usd, iqd })

/** "$1,240.50", "$1,240.50 + 25,000 IQD", or dinars alone when nothing was in dollars. */
export function money(m: InCurrency): string {
  if (m.usd === 0 && m.iqd !== 0) return `${fmt(m.iqd)} IQD`
  return `$${fmtUSD(m.usd)}${m.iqd !== 0 ? ` + ${fmt(m.iqd)} IQD` : ''}`
}

/**
 * POS → Reports → Delegates: what each delegate sold, in dollars, kept apart from the shop's sales. Receiving a
 * delegate's money — all of it, or part — adds his bills to the shop's sales on the day it is received (today).
 */
export function DelegatesReport({ from, to }: { from: number; to: number }) {
  const t = useT()
  const q = useQuery({ queryKey: ['delegates-summary', from, to], queryFn: () => delegatesSummary(from, to) })
  const [receiving, setReceiving] = useState<DelegateSummaryRow | null>(null)
  const confirm = useConfirm()
  const undo = useAction(undoReceive)
  const onUndo = async (d: DelegateSummaryRow) => {
    if (!d.lastReceive) return
    const when = fmtDateTime(d.lastReceive.at)
    if (!(await confirm({ title: t('rep.dl_undo_title', { when }), message: t('rep.dl_undo_msg', { name: d.name }), confirmLabel: t('rep.dl_undo'), danger: true }))) return
    const r = await undo(d.id)
    if (r) toast.success(t('rep.dl_undone_ok', { n: r.bills, amount: money(r.sold) }))
  }

  if (q.isLoading || !q.data) return <div className="grid place-items-center py-16"><Spinner className="size-9" /></div>
  const { delegates, totals } = q.data
  const rate = q.data.rate || 1
  return (
    <div className="space-y-4">
      <p className="text-sm text-fg-2">{t('rep.dl_hint')}</p>
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat tone="gold" label={t('rep.dl_sold')} value={<span className="num">{money(totals.sold)}</span>} sub={t('rep.dl_sold_sub', { n: totals.bills, u: totals.units })} />
        <Stat tone="ok" label={t('rep.dl_received')} value={<span className="num">{money(totals.received)}</span>} sub={t('rep.dl_bills_n', { n: totals.received.bills })} />
        <Stat label={t('rep.dl_waiting')} value={<span className="num">{money(totals.waiting)}</span>} sub={t('rep.dl_bills_n', { n: totals.waiting.bills })} />
        <Stat label={t('rep.dl_cash')} value={<span className="num">{money({ usd: totals.cashUSD, iqd: totals.cashIQD })}</span>}
          sub={totals.paidUSD || totals.paidIQD ? t('rep.dl_paid_part', { amount: money({ usd: totals.paidUSD ?? 0, iqd: totals.paidIQD ?? 0 }) }) : undefined} />
      </div>

      {!delegates.length ? <Card><EmptyState title={t('rep.dl_none')} className="py-8" /></Card> : (
        <ul className="space-y-2.5">
          {delegates.map((d) => {
            const nothing = d.waiting.bills === 0 && d.cashIQD === 0 && d.cashUSD === 0
            const paid = (d.paidUSD ?? 0) > 0 || (d.paidIQD ?? 0) > 0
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
                  <Figure label={t('rep.dl_cash')} value={money({ usd: d.cashUSD, iqd: d.cashIQD })}
                    sub={paid ? t('rep.dl_paid_part', { amount: money({ usd: d.paidUSD ?? 0, iqd: d.paidIQD ?? 0 }) }) : undefined} />
                  <div className="flex flex-col items-stretch gap-1">
                    <Button variant={nothing ? 'secondary' : 'primary'} icon={<HandCoins className="size-5" />} disabled={nothing}
                      onClick={() => setReceiving(d)}>{nothing ? t('rep.dl_nothing') : t('rep.dl_receive')}</Button>
                    {d.lastReceive && (
                      <button type="button" disabled={undo.busy} onClick={() => void onUndo(d)}
                        className="inline-flex items-center justify-center gap-1 text-xs font-semibold text-fg-2 underline hover:text-danger disabled:opacity-50">
                        <Undo2 className="size-3.5" />{t('rep.dl_undo')} · <span className="num">{fmtDateTime(d.lastReceive.at)}</span>
                      </button>
                    )}
                  </div>
                </Card>
              </li>
            )
          })}
        </ul>
      )}
      {receiving && <ReceiveModal d={receiving} rate={rate} onClose={() => setReceiving(null)} />}
    </div>
  )
}

/** Receive all of a delegate's money, or type the part he handed over (dollars, dinars, or both). */
function ReceiveModal({ d, rate, onClose }: { d: DelegateSummaryRow; rate: number; onClose: () => void }) {
  const t = useT()
  const [usd, setUsd] = useState('')
  const [iqd, setIqd] = useState('')
  const all = useAction(receiveAll)
  const part = useAction(receivePart)
  const u = Number(usd) || 0
  const i = Math.round(Number(iqd) || 0)
  const credit = d.creditIQD ?? 0

  const takeAll = async () => {
    const r = await all(d.id)
    if (r) { toast.success(t('rep.dl_received_ok', { amount: money(r.sold), n: r.bills })); onClose() }
  }
  const takePart = async () => {
    if (!(u > 0 || i > 0)) return
    const r = await part(d.id, u, i)
    if (!r) return
    const left = r.creditIQD > 0 ? ` ${t('rep.dl_credit_left', { amount: `$${fmtUSD(r.creditIQD / rate)}` })}` : ''
    toast.success(t('rep.dl_part_ok', { paid: money({ usd: u, iqd: i }), n: r.bills, amount: money(r.sold) }) + left)
    onClose()
  }

  return (
    <Modal open onClose={onClose} title={t('rep.dl_receive_title', { name: d.name })} size="md">
      <div className="space-y-4">
        <dl className="grid grid-cols-2 gap-2 text-sm">
          <dt className="text-fg-2">{t('rep.dl_cash')}</dt><dd className="num text-end font-semibold">{money({ usd: d.cashUSD, iqd: d.cashIQD })}</dd>
          <dt className="text-fg-2">{t('rep.dl_waiting')}</dt><dd className="num text-end font-semibold">{money(d.waiting)} · {t('rep.dl_bills_n', { n: d.waiting.bills })}</dd>
          {credit > 0 && <><dt className="text-fg-2">{t('rep.dl_credit')}</dt><dd className="num text-end">${fmtUSD(credit / rate)}</dd></>}
        </dl>

        <div className="rounded-2xl border border-line p-3">
          <p className="font-semibold">{t('rep.dl_all_title')}</p>
          <p className="mt-0.5 text-sm text-fg-2">{t('rep.dl_all_hint')}</p>
          <Button className="mt-3" block variant="primary" icon={<HandCoins className="size-5" />} loading={all.busy} disabled={part.busy} onClick={() => void takeAll()}>{t('rep.dl_receive_all')}</Button>
        </div>

        <div className="rounded-2xl border border-line p-3">
          <p className="font-semibold">{t('rep.dl_part_title')}</p>
          <p className="mt-0.5 text-sm text-fg-2">{t('rep.dl_part_hint')}</p>
          <div className="mt-3 grid grid-cols-2 gap-2">
            <Field label={t('rep.dl_part_usd')}>{(k) => <Input id={k} inputMode="decimal" dir="ltr" className="num" value={usd} onChange={(e) => setUsd(e.target.value.replace(/[^\d.]/g, ''))} />}</Field>
            <Field label={t('rep.dl_part_iqd')}>{(k) => <Input id={k} inputMode="numeric" dir="ltr" className="num" value={iqd} onChange={(e) => setIqd(e.target.value.replace(/[^\d]/g, ''))} />}</Field>
          </div>
          <Button className="mt-3" block variant="secondary" loading={part.busy} disabled={!(u > 0 || i > 0) || all.busy} onClick={() => void takePart()}>
            {u > 0 || i > 0 ? t('rep.dl_receive_amount', { amount: money({ usd: u, iqd: i }) }) : t('rep.dl_receive_part')}
          </Button>
        </div>
      </div>
    </Modal>
  )
}

function Figure({ label, value, sub, strong, warn }: { label: string; value: string; sub?: string; strong?: boolean; warn?: boolean }) {
  return (
    <div className="min-w-[7.5rem]">
      <p className="text-xs text-fg-2">{label}</p>
      <p className={['num whitespace-nowrap', strong ? 'text-lg font-semibold' : 'font-medium', warn ? 'text-warn-fg' : ''].join(' ')}>{value}</p>
      {sub && <p className="num text-[11px] text-fg-2">{sub}</p>}
    </div>
  )
}
