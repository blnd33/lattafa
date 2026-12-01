import { useCallback, useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Ban, Pencil, Undo2 } from 'lucide-react'
import { Amt } from '@/components/ui/Amt'
import { Badge, EmptyState, PageHeader, Segmented, Spinner } from '@/components/ui/Controls'
import { Button } from '@/components/ui/Button'
import { Field, Input, SearchInput, Select } from '@/components/ui/Field'
import { Modal } from '@/components/ui/Modal'
import { useApproval } from '@/components/ApprovalProvider'
import { useT } from '@/i18n'
import { APP } from '@/data/app'
import type { Sale, SaleStatus } from '@/data/types'
import { fmtDateTime } from '@/lib/date'
import { fmt, fmtUSD } from '@/lib/money'
import { isServer } from '@/services/mode'
import { endOfDay, startOfDay } from '@/services/reports'
import { keptOf, listReturns } from '@/services/returns'
import { CorrectModal } from './CorrectModal'
import { findSaleByNumber, listSales, voidSale } from '@/services/sales'
import { useAction, useUsers } from '@/hooks/queries'
import { useActor, useCan } from '@/hooks/useAuth'
import { useScanner } from '@/hooks/useScanner'
import { toast } from '@/store/toast'
import { ReceiptModal } from '@/features/sell/Receipt'
import { ReturnModal } from './ReturnModal'

type Range = 'today' | '7d' | '30d' | 'all'
const DAY = 86_400_000

const STATUS_TONE: Record<SaleStatus, 'ok' | 'danger' | 'warn' | 'neutral'> = { completed: 'ok', voided: 'danger', partially_returned: 'warn', returned: 'neutral' }

/**
 * What this bill came to, and what the shop was left with. A refunded or cancelled bill shows the old figure struck
 * through, so a glance at the list says how much really stayed in the till.
 */
/** A delegate's bill in the currency it was made in (dollars, as a rule); a shop bill in dinars. */
function inDollars(s: Sale): number | null {
  return s.channel === 'delegate' && s.currency === 'USD' && s.exchangeRate > 0 ? keptOf(s) / s.exchangeRate : null
}

function Kept({ sale }: { sale: Sale }) {
  const usd = inDollars(sale)
  if (usd !== null) return <span className="num whitespace-nowrap font-semibold">${fmtUSD(usd)}</span>
  const kept = keptOf(sale)
  if (kept === sale.totalIQD) return <Amt n={kept} className="font-semibold" />
  return (
    <span className="flex flex-col items-end leading-tight">
      <Amt n={kept} className="font-semibold" />
      <Amt n={sale.totalIQD} className="text-xs text-fg-2 line-through" />
    </span>
  )
}

export function SalesPage() {
  const t = useT()
  const seeAll = useCan('sales.view_all')
  const [tab, setTab] = useState<'sales' | 'returns'>('sales')
  const [range, setRange] = useState<Range>('today')
  const [q, setQ] = useState('')
  const [status, setStatus] = useState<'' | SaleStatus>('')
  const [userId, setUserId] = useState('')
  // the shop's bills and the delegates' are kept apart: the delegates' are in dollars and are not the shop's takings
  const [channel, setChannel] = useState<'store' | 'delegate'>('store')
  const [openId, setOpenId] = useState<string | null>(null)
  const { data: users } = useUsers()

  const filter = useMemo(() => ({
    from: range === 'today' ? startOfDay() : range === '7d' ? startOfDay(Date.now() - 6 * DAY) : range === '30d' ? startOfDay(Date.now() - 29 * DAY) : undefined,
    to: range === 'all' ? undefined : endOfDay(),
    q, status: status || undefined, userId: userId || undefined,
  }), [range, q, status, userId])
  const { data: everyone, isLoading } = useQuery({ queryKey: ['sales', filter], queryFn: () => listSales(filter) })
  const sales = useMemo(() => everyone?.filter((s) => (s.channel === 'delegate') === (channel === 'delegate')), [everyone, channel])
  const total = useMemo(() => {
    let iqd = 0
    let usd = 0
    for (const s of sales ?? []) {
      const d = inDollars(s)
      if (d === null) iqd += keptOf(s); else usd += d
    }
    return { iqd, usd }
  }, [sales])
  const { data: returns } = useQuery({ queryKey: ['returns'], queryFn: () => listReturns(), enabled: tab === 'returns' })

  // scanning a receipt's barcode jumps straight to that sale
  const onScan = useCallback(async (code: string) => {
    const s = await findSaleByNumber(code).catch(() => undefined)
    if (s) setOpenId(s.id); else toast.error(t('sales.not_found', { code }))
  }, [t])
  useScanner((c) => { void onScan(c) })

  const openSale = everyone?.find((s) => s.id === openId) ?? null

  return (
    <div className="mx-auto max-w-6xl p-4 md:p-6">
      <PageHeader title={t('sales.title')} subtitle={t('sales.subtitle')} actions={<Segmented value={tab} onChange={setTab} options={[{ value: 'sales', label: t('sales.tab_sales') }, { value: 'returns', label: t('sales.tab_returns') }]} />} />

      {tab === 'sales' ? (
        <>
          {seeAll && (
            <Segmented className="mb-3" value={channel} onChange={(c) => { setChannel(c); setUserId('') }}
              options={[{ value: 'store', label: t('sales.ch_store') }, { value: 'delegate', label: t('sales.ch_delegate') }]} />
          )}
          <div className="mb-4 grid grid-cols-1 gap-2.5 sm:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_auto_auto_auto] [&>*]:min-w-0">
            <SearchInput value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('sales.search_ph')} data-scan-target="true" />
            <Segmented value={range} onChange={setRange} options={(['today', '7d', '30d', 'all'] as Range[]).map((r) => ({ value: r, label: t(`sales.range_${r}`) }))} />
            <Select value={status} onChange={(e) => setStatus(e.target.value as '' | SaleStatus)} aria-label={t('sales.status')}>
              <option value="">{t('sales.all_statuses')}</option>
              {(['completed', 'partially_returned', 'returned', 'voided'] as SaleStatus[]).map((s) => <option key={s} value={s}>{t(`sales.status_${s}`)}</option>)}
            </Select>
            {seeAll && (
              <Select value={userId} onChange={(e) => setUserId(e.target.value)} aria-label={t('sales.cashier')}>
                <option value="">{t('sales.all_cashiers')}</option>
                {(users ?? []).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </Select>
            )}
          </div>

          {isLoading ? <div className="grid place-items-center py-16"><Spinner className="size-9" /></div> : !sales?.length ? <EmptyState title={t('sales.empty')} hint={t('sales.empty_hint')} /> : (
            <>
              <div className="mb-3 flex flex-wrap items-center gap-2 text-sm text-fg-2">
                <Badge tone="gold"><span className="num">{sales.length}</span> {t('sales.count')}</Badge>
                <span>{t('sales.sum')}: {total.usd > 0
                  ? <span className="num font-semibold text-fg">${fmtUSD(total.usd)}{total.iqd > 0 && <span className="text-fg-2"> + {fmt(total.iqd)} IQD</span>}</span>
                  : <Amt n={total.iqd} className="font-semibold text-fg" />}</span>
              </div>
              {/* table ≥ md */}
              <div className="hidden overflow-hidden rounded-2xl border border-line bg-surface md:block">
                <table className="w-full text-sm">
                  <thead className="bg-surface-2 text-xs uppercase tracking-wide text-fg-2 rtl:tracking-normal">
                    <tr><th className="px-4 py-3 text-start">{t('sales.col_number')}</th><th className="px-4 py-3 text-start">{t('sales.col_time')}</th><th className="px-4 py-3 text-start">{t('sales.cashier')}</th><th className="px-4 py-3 text-start">{t('sales.col_customer')}</th><th className="px-4 py-3 text-end">{t('sales.col_total')}</th><th className="px-4 py-3 text-start">{t('sales.status')}</th></tr>
                  </thead>
                  <tbody className="divide-y divide-line">
                    {sales.map((s) => (
                      <tr key={s.id} onClick={() => setOpenId(s.id)} className="cursor-pointer transition hover:bg-surface-2">
                        <td className="num px-4 py-3 font-semibold">{s.number}</td>
                        <td className="num px-4 py-3 text-fg-2">{fmtDateTime(s.createdAt)}</td>
                        <td className="px-4 py-3">{s.userName}</td>
                        <td className="px-4 py-3 text-fg-2">{s.customerName || t('sell.walk_in')}</td>
                        <td className="px-4 py-3 text-end"><Kept sale={s} /></td>
                        <td className="px-4 py-3"><Badge tone={STATUS_TONE[s.status]}>{t(`sales.status_${s.status}`)}</Badge></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {/* cards < md */}
              <ul className="space-y-2.5 md:hidden">
                {sales.map((s) => (
                  <li key={s.id}>
                    <button type="button" onClick={() => setOpenId(s.id)} className="flex w-full items-center gap-3 rounded-2xl border border-line bg-surface p-3.5 text-start transition active:bg-surface-2">
                      <div className="min-w-0 flex-1 leading-tight">
                        <div className="num font-semibold">{s.number}</div>
                        <div className="num truncate text-xs text-fg-2">{fmtDateTime(s.createdAt)}</div>
                        <div className="truncate text-xs text-fg-2">{s.userName} · {s.customerName || t('sell.walk_in')}</div>
                      </div>
                      <div className="flex flex-col items-end gap-1"><Kept sale={s} /><Badge tone={STATUS_TONE[s.status]}>{t(`sales.status_${s.status}`)}</Badge></div>
                    </button>
                  </li>
                ))}
              </ul>
            </>
          )}
        </>
      ) : !returns?.length ? <EmptyState title={t('sales.no_returns')} /> : (
        <ul className="space-y-2.5">
          {returns.map((r) => (
            <li key={r.id} className="flex items-center gap-3 rounded-2xl border border-line bg-surface p-3.5">
              <span className="grid size-11 place-items-center rounded-xl bg-surface-2 text-gold-text"><Undo2 className="size-5" /></span>
              <div className="min-w-0 flex-1 leading-tight"><div className="num font-semibold">{r.number}</div><div className="num truncate text-xs text-fg-2">{fmtDateTime(r.createdAt)} · {r.saleNumber} · {r.userName}</div></div>
              <div className="text-end"><Amt n={r.refundIQD} className="font-bold" /><div className="text-xs text-fg-2">{t(`ret.method_${r.refundMethod}`)}</div></div>
            </li>
          ))}
        </ul>
      )}

      <SaleDetail sale={openSale} onClose={() => setOpenId(null)} />
    </div>
  )
}

/** Receipt view + the actions available on a past sale. */
/** A bill with its actions (void, return). Also opened from the admin panel, which has no till drawer: no returns there. */
export function SaleDetail({ sale, onClose }: { sale: Sale | null; onClose: () => void }) {
  const t = useT()
  const ask = useApproval()
  const canReturn = useCan('returns.create') && APP !== 'admin'
  const actor = useActor()
  const canVoid = useCan('sales.void')
  const [returning, setReturning] = useState(false)
  const [voiding, setVoiding] = useState(false)
  const [correcting, setCorrecting] = useState(false)
  const [reason, setReason] = useState('')
  const run = useAction(voidSale, { success: 'sales.voided_ok' })

  if (!sale) return null
  const canAct = sale.status === 'completed' || sale.status === 'partially_returned'
  const doVoid = async () => {
    let approvedBy: { id: string; name: string } | null = null
    if (!canVoid) { approvedBy = await ask('sales.void', t('sales.void_approval')); if (!approvedBy) return }
    if (await run(sale.id, reason, approvedBy)) { setVoiding(false); setReason(''); onClose() }
  }
  return (
    <>
      <ReceiptModal
        sale={returning || voiding || correcting ? null : sale}
        mode="view"
        onClose={onClose}
        actions={canAct && (
          <>
            {sale.status === 'completed' && actor?.isSuperAdmin && isServer() && <Button size="lg" variant="secondary" icon={<Pencil className="size-5" />} onClick={() => setCorrecting(true)}>{t('sales.correct')}</Button>}
            {sale.status === 'completed' && <Button size="lg" variant="secondary" icon={<Ban className="size-5" />} className="text-danger" onClick={() => setVoiding(true)}>{t('sales.void')}</Button>}
            {canReturn && <Button size="lg" variant="secondary" icon={<Undo2 className="size-5" />} onClick={() => setReturning(true)}>{t('ret.title')}</Button>}
          </>
        )}
      />
      {correcting && <CorrectModal sale={sale} onClose={() => setCorrecting(false)} onDone={() => { setCorrecting(false); onClose() }} />}
      {returning && <ReturnModal sale={sale} onClose={() => setReturning(false)} onDone={onClose} />}
      <Modal open={voiding} onClose={() => setVoiding(false)} title={`${t('sales.void')} · ${sale.number}`} size="sm" footer={<Button size="lg" variant="danger" block icon={<Ban className="size-5" />} loading={run.busy} disabled={!reason.trim()} onClick={doVoid}>{t('sales.void_confirm')}</Button>}>
        <div className="space-y-3">
          <p className="text-sm text-fg-2">{t('sales.void_hint')}</p>
          <Field label={t('sales.void_reason')}>{(id) => <Input id={id} value={reason} onChange={(e) => setReason(e.target.value)} data-autofocus />}</Field>
        </div>
      </Modal>
    </>
  )
}
