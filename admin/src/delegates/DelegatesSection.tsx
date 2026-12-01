import { DelegatesPage } from '@/features/delegates/DelegatesPage'
import { DelegatePrices } from './DelegatePrices'
import { DelegateReports } from './DelegateReports'
import { DelegateDashboard } from './DelegateDashboard'

/**
 * The Delegates section: the team, the dollar price list they sell shops at, and their reports. Delegates sell the
 * shop's own stock, so there is no van to load here; their sales are kept apart from the shop's, in dollars.
 */
export function DelegatesSection() {
  return (
    <DelegatesPage
      prices={<DelegatePrices />}
      reports={<DelegateReports />}
      overview={(delegateId) => <DelegateDashboard key={delegateId} delegateId={delegateId} />}
    />
  )
}
