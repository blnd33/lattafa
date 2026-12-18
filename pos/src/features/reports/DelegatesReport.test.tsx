// @vitest-environment jsdom
/** POS → Reports → Delegates: delegates' sales in dollars, kept apart from the shop's, and receiving their money. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ConfirmProvider } from '@/components/ui/Modal'
import { setApiToken } from '@/services/api'
import { setServerMode } from '@/services/mode'
import { useUI } from '@/store/ui'
import { DelegatesReport, money, type DelegatesSummary } from './DelegatesReport'

const user = userEvent.setup({ delay: null })
const wait = { timeout: 10000 }

const none = { bills: 0, usd: 0, iqd: 0 }
function summary(state: 'open' | 'part' | 'all'): DelegatesSummary {
  const row = {
    id: 'u-ahmed', name: 'Ahmed', color: '#D4A548', bills: 3, units: 4, sold: { usd: 113.5, iqd: 0 },
    received: state === 'all' ? { bills: 3, usd: 113.5, iqd: 0 } : state === 'part' ? { bills: 2, usd: 73.5, iqd: 0 } : none,
    waiting: state === 'all' ? none : state === 'part' ? { bills: 1, usd: 40, iqd: 0 } : { bills: 3, usd: 113.5, iqd: 0 },
    cashIQD: 0, cashUSD: state === 'all' ? 0 : state === 'part' ? 13.5 : 113.5,
    paidIQD: 0, paidUSD: state === 'part' ? 100 : 0, creditIQD: state === 'part' ? 38690 : 0,
    lastReceive: state === 'open' ? null : { at: new Date(2026, 11, 17, 22, 58).getTime(), kind: state === 'part' ? 'part' as const : 'all' as const },
  }
  return { from: 0, to: 1, rate: 1460, delegates: [row], totals: { bills: 3, units: 4, sold: row.sold, received: row.received, waiting: row.waiting, cashIQD: 0, cashUSD: row.cashUSD, paidIQD: 0, paidUSD: row.paidUSD } }
}

let calls: { method: string; path: string; body: unknown }[] = []
let state: 'open' | 'part' | 'all' = 'open'

beforeEach(() => {
  calls = []
  state = 'open'
  useUI.setState({ lang: 'en', theme: 'light' })
  setServerMode(true)
  setApiToken('tok')
  vi.stubGlobal('fetch', async (url: string, init: RequestInit = {}) => {
    const path = url.replace('/api/v1', '')
    calls.push({ method: init.method ?? 'GET', path, body: init.body ? JSON.parse(String(init.body)) : undefined })
    const json = (b: unknown) => new Response(JSON.stringify(b), { status: 200, headers: { 'Content-Type': 'application/json' } })
    if (path.startsWith('/delegates-summary?')) return json(summary(state))
    if (path === '/delegates/u-ahmed/receive-part') { state = 'part'; return json({ bills: 2, sold: { usd: 73.5, iqd: 0 }, paidIQD: 0, paidUSD: 100, creditIQD: 38690 }) }
    if (path === '/delegates/u-ahmed/undo-receive') { state = 'part'; return json({ at: 0, kind: 'all', bills: 1, sold: { usd: 40, iqd: 0 } }) }
    if (path === '/delegates/u-ahmed/receive-cash') { state = 'all'; return json({ days: ['2026-12-01'], cashIQD: 0, cashUSD: 13.5, bills: 1, sold: { usd: 40, iqd: 0 } }) }
    return new Response('{}', { status: 404 })
  })
})
afterEach(() => { cleanup(); vi.unstubAllGlobals(); setServerMode(false); setApiToken(null) })

const show = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <ConfirmProvider><DelegatesReport from={0} to={1} /></ConfirmProvider>
  </QueryClientProvider>,
)

describe('Reports → Delegates', () => {
  it('shows money in the currency it was taken in', () => {
    expect(money({ usd: 73.5, iqd: 0 })).toBe('$73.50')
    expect(money({ usd: 10, iqd: 25000 })).toBe('$10.00 + 25,000 IQD')
    expect(money({ usd: 0, iqd: 25000 })).toBe('25,000 IQD')
    expect(money({ usd: 0, iqd: 0 })).toBe('$0.00')
  })

  it('receives part of a delegate\'s money, then the rest', async () => {
    show()
    const row = (await screen.findByText('Ahmed', {}, wait)).closest('li')!
    expect(within(row).getAllByText('$113.50').length).toBe(3)   // sold, not received yet, and the cash he holds

    // part: $100 of it
    await user.click(within(row).getByRole('button', { name: 'Receive money' }))
    let dialog = await screen.findByRole('dialog', {}, wait)
    await user.type(within(dialog).getByLabelText('Dollars ($)'), '100')
    await user.click(within(dialog).getByRole('button', { name: 'Receive $100.00' }))
    await waitFor(() => expect(calls.find((c) => c.path === '/delegates/u-ahmed/receive-part')?.body).toEqual({ usd: 100, iqd: 0 }), wait)
    expect((await screen.findAllByText('Paid so far: $100.00', {}, wait)).length).toBe(2) // the total, and his row
    expect(screen.getAllByText('$40.00').length).toBe(2)          // one bill still waiting

    // the rest
    await user.click(within(screen.getByText('Ahmed').closest('li')!).getByRole('button', { name: 'Receive money' }))
    dialog = await screen.findByRole('dialog', {}, wait)
    expect(dialog).toHaveTextContent('$26.50')                    // the credit left from the $100
    await user.click(within(dialog).getByRole('button', { name: 'Receive all' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.path === '/delegates/u-ahmed/receive-cash')).toBe(true), wait)
    expect(await screen.findByRole('button', { name: 'Nothing to receive' }, wait)).toBeDisabled()

    // that was a mistake: undo it, after saying yes
    await user.click(screen.getByRole('button', { name: /Undo last receive/ }))
    const ask = await screen.findByRole('dialog', {}, wait)
    expect(ask).toHaveTextContent('go back to “not received yet”')
    expect(calls.some((c) => c.path.endsWith('/undo-receive'))).toBe(false)
    await user.click(within(ask).getByRole('button', { name: 'Undo last receive' }))
    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.path === '/delegates/u-ahmed/undo-receive')).toBe(true), wait)
    expect(await screen.findByRole('button', { name: 'Receive money' }, wait)).toBeEnabled()
  }, 30_000)
})
