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
function summary(received: boolean): DelegatesSummary {
  const row = {
    id: 'u-ahmed', name: 'Ahmed', color: '#D4A548', bills: 2, units: 3, sold: { usd: 73.5, iqd: 0 },
    received: received ? { bills: 2, usd: 73.5, iqd: 0 } : none, waiting: received ? none : { bills: 2, usd: 73.5, iqd: 0 },
    cashIQD: 0, cashUSD: received ? 0 : 49,
  }
  return { from: 0, to: 1, delegates: [row], totals: { bills: 2, units: 3, sold: row.sold, received: row.received, waiting: row.waiting, cashIQD: 0, cashUSD: row.cashUSD } }
}

let calls: { method: string; path: string }[] = []
let received = false

beforeEach(() => {
  calls = []
  received = false
  useUI.setState({ lang: 'en', theme: 'light' })
  setServerMode(true)
  setApiToken('tok')
  vi.stubGlobal('fetch', async (url: string, init: RequestInit = {}) => {
    const path = url.replace('/api/v1', '')
    calls.push({ method: init.method ?? 'GET', path })
    const json = (b: unknown) => new Response(JSON.stringify(b), { status: 200, headers: { 'Content-Type': 'application/json' } })
    if (path.startsWith('/delegates-summary?')) return json(summary(received))
    if (path === '/delegates/u-ahmed/receive-cash') { received = true; return json({ days: ['2026-12-01'], cashIQD: 0, cashUSD: 49, bills: 2, sold: { usd: 73.5, iqd: 0 } }) }
    return new Response('{}', { status: 404 })
  })
})
afterEach(() => { cleanup(); vi.unstubAllGlobals(); setServerMode(false); setApiToken(null) })

describe('Reports → Delegates', () => {
  it('shows money in the currency it was taken in', () => {
    expect(money({ usd: 73.5, iqd: 0 })).toBe('$73.50')
    expect(money({ usd: 10, iqd: 25000 })).toBe('$10.00 + 25,000 IQD')
    expect(money({ usd: 0, iqd: 25000 })).toBe('25,000 IQD')
    expect(money({ usd: 0, iqd: 0 })).toBe('$0.00')
  })

  it('lists a delegate\'s dollar sales apart, and receiving his money adds them to the shop', async () => {
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <ConfirmProvider><DelegatesReport from={0} to={1} /></ConfirmProvider>
      </QueryClientProvider>,
    )
    const row = (await screen.findByText('Ahmed', {}, wait)).closest('li')!
    expect(within(row).getAllByText('$73.50').length).toBe(2)   // sold, and not received yet
    expect(within(row).getByText('$49.00')).toBeInTheDocument()  // the cash he holds

    await user.click(within(row).getByRole('button', { name: 'Receive money' }))
    const dialog = await screen.findByRole('dialog', {}, wait)
    expect(dialog).toHaveTextContent("His 2 bills not received yet ($73.50) are added to today's shop sales.")
    expect(calls.some((c) => c.path.endsWith('/receive-cash'))).toBe(false) // nothing happens before saying yes
    await user.click(within(dialog).getByRole('button', { name: 'Receive money' }))

    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.path === '/delegates/u-ahmed/receive-cash')).toBe(true), wait)
    expect(await screen.findByRole('button', { name: 'Nothing to receive' }, wait)).toBeDisabled()
  }, 20_000)
})
