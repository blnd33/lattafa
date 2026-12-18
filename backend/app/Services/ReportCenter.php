<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Models\Expense;
use App\Models\Shift;
use App\Models\User;
use App\Models\Variant;
use App\Support\Money;
use App\Support\Time;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin panel → Reports. Every report comes back in one shape, which the screen, the Excel file and the PDF all use:
 *
 *   columns  [{key, label, type}]   label is an i18n key; type says how a value is shown
 *   rows     [{key: value, …}]
 *   totals   {key: value} | null
 *
 * Column types: text · name ({en,ar,ku}) · label (the value is an i18n key) · enum:<prefix> (prefix + value is the key)
 * · day (Y-m-d) · date / datetime (epoch ms) · int · iqd · money (in the row's `currency`) · usd · pct
 * · items ([{name {en,ar,ku}, label, qty}], shown as "Khamrah 100 ml ×3, …") · map ("lat,lng", shown as a map link).
 * Columns marked as financial (cost, profit, margin) are only sent to people who hold `reports.financial`.
 */
class ReportCenter
{
    /** report → the permission it needs */
    public const REPORTS = [
        'sales-by-day' => 'reports.view',
        'sales-by-product' => 'reports.view',
        'sales-by-brand' => 'reports.view',
        'sales-by-category' => 'reports.view',
        'sales-by-seller' => 'reports.view',
        'profit-loss' => 'reports.financial',
        'expenses' => 'expenses.view',
        'delegate-commission' => 'delegates.manage',
        'delegate-sales' => 'delegates.manage',
        'debt-aging' => 'customers.view',
        'debt-movements' => 'customers.view',
        'supplier-balances' => 'purchasing.view',
        'supplier-movements' => 'purchasing.view',
        'missing-cost' => 'prices.edit',
        'gifts' => 'reports.view',
        'stock-valuation' => 'reports.financial',
        'slow-movers' => 'inventory.view',
        'purchases' => 'purchasing.view',
        'shifts' => 'shifts.view_all',
    ];

    private const DAY_MS = 86_400_000;

    private bool $fin = false;

    public function __construct(private StockService $stock, private ExpenseService $expenses, private ShiftService $shifts, private DebtService $debts) {}

    /** @return array<string, mixed> */
    public function run(User $actor, string $type, int $from, int $to): array
    {
        $perm = self::REPORTS[$type] ?? throw AppException::notFound();
        if (! $actor->can($perm)) {
            throw AppException::forbidden($perm);
        }
        $this->fin = $actor->can('reports.financial');
        $out = match ($type) {
            'sales-by-day' => $this->salesByDay($from, $to),
            'sales-by-product' => $this->byProduct($from, $to),
            'sales-by-brand' => $this->grouped($from, $to, 'brand', 'text'),
            'sales-by-category' => $this->grouped($from, $to, 'category', 'enum:prod.cat_'),
            'sales-by-seller' => $this->bySeller($from, $to),
            'profit-loss' => $this->profitLoss($from, $to),
            'expenses' => $this->expenseList($from, $to),
            'delegate-commission' => $this->commission($from, $to),
            'delegate-sales' => $this->delegateSales($from, $to),
            'debt-aging' => $this->debtAging(),
            'debt-movements' => $this->debtMovements('customer', $from, $to),
            'supplier-balances' => $this->supplierBalances(),
            'supplier-movements' => $this->debtMovements('supplier', $from, $to),
            'gifts' => $this->giftList($from, $to),
            'missing-cost' => $this->missingCost(),
            'stock-valuation' => $this->stockValuation(),
            'slow-movers' => $this->slowMovers($from, $to),
            'purchases' => $this->purchases($from, $to),
            'shifts' => $this->shiftList($from, $to),
        };

        return array_merge(['type' => $type, 'from' => $from, 'to' => $to, 'financial' => $this->fin, 'summary' => []], $out);
    }

    /** Set a delegate's commission percentage. */
    public function setCommission(User $actor, string $delegateId, float $pct): void
    {
        if (! $actor->can('delegates.manage')) {
            throw AppException::forbidden('delegates.manage');
        }
        $u = User::with('role')->find($delegateId) ?? throw AppException::notFound();
        if (! DelegateService::isDelegate($u) || $pct < 0 || $pct > 100) {
            throw new AppException('validation');
        }
        $u->update(['commission_pct' => number_format($pct, 2, '.', '')]);
        app(AuditService::class)->log($actor, 'delegate.commission', 'user', $u->id, ['name' => $u->name, 'pct' => round($pct, 2)]);
    }

    /**
     * Writes the cost of one size into every bill that was saved with a cost of 0 for it, so the profit of those
     * sales becomes right. The price, the cash and the stock of those bills stay exactly as they were. A size whose
     * own cost is still 0 gets this cost too, so the next sale is right as well.
     *
     * @return array{lines: int, units: int, variantUpdated: bool}
     */
    public function fixMissingCost(User $actor, string $variantId, int $costIQD): array
    {
        if (! $actor->can('prices.edit')) {
            throw AppException::forbidden('prices.edit');
        }
        if ($costIQD <= 0) {
            throw new AppException('invalid_price');
        }
        $v = Variant::find($variantId) ?? throw AppException::notFound();

        return DB::transaction(function () use ($actor, $v, $costIQD) {
            $lines = DB::table('sale_items')->where('variant_id', $v->id)->where('unit_cost_iqd', 0);
            $units = (int) (clone $lines)->sum(DB::raw('qty - returned_qty'));
            $n = $lines->update(['unit_cost_iqd' => $costIQD]);
            $variantUpdated = (int) $v->cost_iqd === 0;
            if ($variantUpdated) {
                $v->update(['cost_iqd' => $costIQD]); // also tells the tills, which pull every size changed since their last look
            }
            app(AuditService::class)->log($actor, 'sales.cost_fixed', 'variant', $v->id, ['sku' => $v->sku, 'label' => $v->label, 'cost' => $costIQD, 'lines' => $n, 'units' => $units, 'variantUpdated' => $variantUpdated]);

            return ['lines' => $n, 'units' => $units, 'variantUpdated' => $variantUpdated];
        });
    }

    /* ───────── building blocks ───────── */

    /** @param array<int, array{0: string, 1: string, 2?: bool}> $defs [key, type, financial?] */
    private function cols(array $defs): array
    {
        $out = [];
        foreach ($defs as $d) {
            if (($d[2] ?? false) && ! $this->fin) {
                continue;
            }
            $out[] = ['key' => $d[0], 'label' => 'rc.'.$d[0], 'type' => $d[1]];
        }

        return $out;
    }

    /** Keeps only the keys a person may see (cost/profit/margin stay on the server without reports.financial). */
    private function strip(array $columns, array $row): array
    {
        return array_intersect_key($row, array_flip([...array_column($columns, 'key'), 'id', 'currency', 'kind']));
    }

    private function table(array $columns, iterable $rows, ?array $totals = null, array $summary = []): array
    {
        $rows = collect($rows)->map(fn ($r) => $this->strip($columns, $r))->values()->all();

        return ['columns' => $columns, 'rows' => $rows, 'totals' => $totals === null ? null : $this->strip($columns, $totals), 'summary' => $summary];
    }

    private static function pct(int|float $part, int|float $whole): ?float
    {
        return $whole ? round($part / $whole * 100, 1) : null;
    }

    private static function day(int $ms): string
    {
        return Time::at($ms)->format('Y-m-d');
    }

    /** Every bill that counts, the shop's and the delegates': everything in the window except voided ones. */
    private function allSales(int $from, int $to)
    {
        return DB::table('sales')->where('sales.status', '!=', 'voided')->whereBetween('sales.sold_at', [$from, $to]);
    }

    /**
     * The shop's own bills, on the day they were sold. Delegates' sales are never added into the shop's figures: they
     * are shown beside them, in dollars, on the day the delegate sold them (the owner's decision, 18 December).
     */
    private function sales(int $from, int $to)
    {
        return $this->allSales($from, $to)->where('sales.channel', '!=', 'delegate');
    }

    /** A delegate's bills only. */
    private function delegateBills(int $from, int $to)
    {
        return $this->allSales($from, $to)->where('sales.channel', 'delegate');
    }

    /**
     * Every sold line in the window, with what came back of it (net = sold − returned). The shop's own, unless
     * `$everyone` — stock reports count the delegates' sales too, because the shop and its delegates share one stock.
     */
    private function items(int $from, int $to, bool $everyone = false): Collection
    {
        return ($everyone ? $this->allSales($from, $to) : $this->sales($from, $to))->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->select('sale_items.variant_id', 'sale_items.product_id', 'sale_items.name', 'sale_items.brand', 'sale_items.label', 'sale_items.sku',
                'sale_items.qty', 'sale_items.returned_qty', 'sale_items.line_total_iqd', 'sale_items.unit_cost_iqd', 'sale_items.is_gift',
                'sales.sold_at', 'sales.counted_at', 'sales.user_id', 'products.category', 'products.name as product_name')
            ->get()->map(function ($i) {
                $qty = (int) $i->qty;
                $net = max(0, $qty - (int) $i->returned_qty);
                $i->net_qty = $net;
                // a gift went out but was not sold: it counts in the cost, never in the bottles sold
                $i->is_gift = (bool) $i->is_gift;
                $i->sold_qty = $i->is_gift ? 0 : $net;
                $i->net_revenue = $qty ? (int) round($i->line_total_iqd * $net / $qty) : 0;
                $i->net_cost = (int) $i->unit_cost_iqd * $net;

                return $i;
            });
    }

    /** Money handed back in the window on the shop's own bills (store credit stays in the shop), per sale. */
    private function refunds(int $from, int $to): Collection
    {
        return DB::table('returns')->join('sales', 'sales.id', '=', 'returns.sale_id')->where('sales.channel', '!=', 'delegate')
            ->whereBetween('returns.occurred_at', [$from, $to])->where('returns.refund_method', '!=', 'store_credit')
            ->get(['returns.sale_id', 'returns.refund_iqd', 'returns.occurred_at']);
    }

    /** What the returned bottles had cost, per return day. */
    private function returnedCost(int $from, int $to): Collection
    {
        return DB::table('return_items')->join('returns', 'returns.id', '=', 'return_items.return_id')
            ->join('sale_items', fn ($j) => $j->on('sale_items.sale_id', '=', 'returns.sale_id')->on('sale_items.position', '=', 'return_items.sale_item_index'))
            ->join('sales', 'sales.id', '=', 'returns.sale_id')->where('sales.channel', '!=', 'delegate')
            ->whereBetween('returns.occurred_at', [$from, $to])
            ->get(['returns.occurred_at', 'sale_items.is_gift', DB::raw('sale_items.unit_cost_iqd * return_items.qty as cost')]);
    }

    /* ───────── sales ───────── */

    private function salesByDay(int $from, int $to): array
    {
        $days = [];
        $blank = fn (string $d) => ['day' => $d, 'bills' => 0, 'units' => 0, 'revenue' => 0, 'discounts' => 0, 'refunds' => 0, 'net' => 0, 'cost' => 0, 'profit' => 0, 'margin' => null,
            'delegateBills' => 0, 'delegateUSD' => 0.0];
        if ($to - $from <= 400 * self::DAY_MS) {
            for ($t = $from; $t <= $to; $t += self::DAY_MS) {
                $days[self::day($t)] = $blank(self::day($t));
            }
            $days[self::day($to)] ??= $blank(self::day($to));
        }
        foreach ($this->sales($from, $to)->get(['sold_at', 'total_iqd', 'item_discount_iqd', 'order_discount_iqd', 'points_redeemed_iqd']) as $s) {
            $d = self::day((int) $s->sold_at);
            $days[$d] ??= $blank($d);
            $days[$d]['bills']++;
            $days[$d]['revenue'] += (int) $s->total_iqd;
            $days[$d]['discounts'] += (int) $s->item_discount_iqd + (int) $s->order_discount_iqd + (int) $s->points_redeemed_iqd;
        }
        foreach ($this->items($from, $to) as $i) {
            $d = self::day((int) $i->sold_at);
            $days[$d]['units'] += $i->is_gift ? 0 : (int) $i->qty;
            $days[$d]['cost'] += (int) $i->unit_cost_iqd * (int) $i->qty;
        }
        foreach ($this->refunds($from, $to) as $r) {
            $d = self::day((int) $r->occurred_at);
            $days[$d] ??= $blank($d);
            $days[$d]['refunds'] += (int) $r->refund_iqd;
        }
        foreach ($this->returnedCost($from, $to) as $r) {
            $d = self::day((int) $r->occurred_at);
            $days[$d] ??= $blank($d);
            $days[$d]['cost'] -= (int) $r->cost;
        }
        // the delegates' sales beside the shop's, in dollars, on the day they sold them — never added into the shop's
        foreach ($this->delegateBills($from, $to)->get(['sold_at', 'total_iqd', 'exchange_rate']) as $s) {
            $d = self::day((int) $s->sold_at);
            $days[$d] ??= $blank($d);
            $days[$d]['delegateBills']++;
            $days[$d]['delegateUSD'] += (int) $s->exchange_rate > 0 ? (int) $s->total_iqd / (int) $s->exchange_rate : 0;
        }
        ksort($days);
        $tot = $blank('');
        foreach ($days as &$row) {
            $row['net'] = $row['revenue'] - $row['refunds'];
            $row['profit'] = $row['net'] - $row['cost'];
            $row['margin'] = self::pct($row['profit'], $row['net']);
            $row['delegateUSD'] = round($row['delegateUSD'], 2);
            foreach (['bills', 'units', 'revenue', 'discounts', 'refunds', 'net', 'cost', 'profit', 'delegateBills', 'delegateUSD'] as $k) {
                $tot[$k] += $row[$k];
            }
        }
        unset($row);
        $tot['delegateUSD'] = round($tot['delegateUSD'], 2);
        $tot['margin'] = self::pct($tot['profit'], $tot['net']);
        unset($tot['day']);
        $columns = $this->cols([['day', 'day'], ['bills', 'int'], ['units', 'int'], ['revenue', 'iqd'], ['discounts', 'iqd'], ['refunds', 'iqd'], ['net', 'iqd'],
            ['cost', 'iqd', true], ['profit', 'iqd', true], ['margin', 'pct', true], ['delegateBills', 'int'], ['delegateUSD', 'usd']]);

        return $this->table($columns, array_values($days), $tot);
    }

    /** Per size: what sold (after returns), for how much, and — for those who may see it — what it cost and earned. */
    private function byProduct(int $from, int $to): array
    {
        $rows = [];
        foreach ($this->items($from, $to) as $i) {
            $r = &$rows[$i->variant_id];
            $r ??= ['id' => $i->variant_id, 'product' => $i->product_name ? json_decode($i->product_name, true) : json_decode($i->name, true), 'size' => $i->label, 'sku' => $i->sku,
                'brand' => $i->brand, 'units' => 0, 'gifted' => 0, 'returned' => 0, 'revenue' => 0, 'cost' => 0];
            $r['units'] += $i->sold_qty;
            $r['gifted'] += $i->is_gift ? $i->net_qty : 0;
            $r['returned'] += (int) $i->returned_qty;
            $r['revenue'] += $i->net_revenue;
            $r['cost'] += $i->net_cost;
            unset($r);
        }
        $tot = ['units' => 0, 'gifted' => 0, 'returned' => 0, 'revenue' => 0, 'cost' => 0, 'profit' => 0];
        foreach ($rows as &$r) {
            $r['profit'] = $r['revenue'] - $r['cost'];
            $r['margin'] = self::pct($r['profit'], $r['revenue']);
            foreach (['units', 'gifted', 'returned', 'revenue', 'cost', 'profit'] as $k) {
                $tot[$k] += $r[$k];
            }
        }
        unset($r);
        $tot['margin'] = self::pct($tot['profit'], $tot['revenue']);
        // cost includes the bottles given as gifts, so a perfume handed out is visible in its own profit
        $columns = $this->cols([['product', 'name'], ['size', 'text'], ['sku', 'text'], ['brand', 'text'], ['units', 'int'], ['gifted', 'int'], ['returned', 'int'], ['revenue', 'iqd'],
            ['cost', 'iqd', true], ['profit', 'iqd', true], ['margin', 'pct', true]]);

        return $this->table($columns, collect($rows)->sortByDesc('revenue'), $tot);
    }

    /** The same lines, added up per brand or per category, with each one's share of the takings. */
    private function grouped(int $from, int $to, string $by, string $type): array
    {
        $rows = [];
        foreach ($this->items($from, $to) as $i) {
            $k = (string) ($i->{$by} ?? '') ?: '—';
            $r = &$rows[$k];
            $r ??= [$by => $k, 'products' => [], 'units' => 0, 'revenue' => 0, 'cost' => 0];
            $r['products'][$i->product_id] = true;
            $r['units'] += $i->sold_qty;
            $r['revenue'] += $i->net_revenue;
            $r['cost'] += $i->net_cost;
            unset($r);
        }
        $total = array_sum(array_column($rows, 'revenue'));
        $tot = ['products' => 0, 'units' => 0, 'revenue' => 0, 'cost' => 0, 'profit' => 0, 'share' => $total ? 100.0 : null];
        foreach ($rows as &$r) {
            $r['products'] = count($r['products']);
            $r['profit'] = $r['revenue'] - $r['cost'];
            $r['margin'] = self::pct($r['profit'], $r['revenue']);
            $r['share'] = self::pct($r['revenue'], $total);
            foreach (['products', 'units', 'revenue', 'cost', 'profit'] as $k) {
                $tot[$k] += $r[$k];
            }
        }
        unset($r);
        $tot['margin'] = self::pct($tot['profit'], $tot['revenue']);
        $columns = $this->cols([[$by, $type], ['products', 'int'], ['units', 'int'], ['revenue', 'iqd'], ['share', 'pct'], ['cost', 'iqd', true], ['profit', 'iqd', true], ['margin', 'pct', true]]);

        return $this->table($columns, collect($rows)->sortByDesc('revenue'), $tot);
    }

    /** Each cashier and delegate: bills, takings, discounts given, money handed back, and what their sales earned. */
    private function bySeller(int $from, int $to): array
    {
        $rows = [];
        foreach ($this->sales($from, $to)->get(['id', 'user_id', 'user_name', 'channel', 'total_iqd', 'item_discount_iqd', 'order_discount_iqd', 'points_redeemed_iqd']) as $s) {
            $k = $s->user_id.'|'.$s->channel;
            $r = &$rows[$k];
            $r ??= ['id' => $s->user_id, 'seller' => $s->user_name, 'channel' => $s->channel === 'delegate' ? 'delegate' : 'store', 'bills' => 0, 'units' => 0, 'revenue' => 0, 'discounts' => 0, 'refunds' => 0, 'cost' => 0];
            $r['bills']++;
            $r['revenue'] += (int) $s->total_iqd;
            $r['discounts'] += (int) $s->item_discount_iqd + (int) $s->order_discount_iqd + (int) $s->points_redeemed_iqd;
            unset($r);
        }
        // money handed back in the window, charged to whoever made the sale
        $refunds = $this->refunds($from, $to);
        $seller = DB::table('sales')->whereIn('id', $refunds->pluck('sale_id'))->get(['id', 'user_id', 'channel'])->keyBy('id');
        foreach ($refunds as $ret) {
            $s = $seller[$ret->sale_id] ?? null;
            $k = $s ? $s->user_id.'|'.$s->channel : null;
            if ($k && isset($rows[$k])) {
                $rows[$k]['refunds'] += (int) $ret->refund_iqd;
            }
        }
        foreach ($this->sales($from, $to)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')->get(['sales.user_id', 'sales.channel', 'sale_items.qty', 'sale_items.returned_qty', 'sale_items.unit_cost_iqd', 'sale_items.is_gift']) as $i) {
            $k = $i->user_id.'|'.$i->channel;
            $net = max(0, (int) $i->qty - (int) $i->returned_qty);
            $rows[$k]['units'] += $i->is_gift ? 0 : $net;
            $rows[$k]['cost'] += $net * (int) $i->unit_cost_iqd;
        }
        $tot = ['bills' => 0, 'units' => 0, 'revenue' => 0, 'discounts' => 0, 'refunds' => 0, 'net' => 0, 'cost' => 0, 'profit' => 0];
        foreach ($rows as &$r) {
            $r['net'] = $r['revenue'] - $r['refunds'];
            $r['avg'] = $r['bills'] ? (int) round($r['revenue'] / $r['bills']) : 0;
            $r['profit'] = $r['net'] - $r['cost'];
            foreach (array_keys($tot) as $k) {
                $tot[$k] += $r[$k];
            }
        }
        unset($r);
        $tot['avg'] = $tot['bills'] ? (int) round($tot['revenue'] / $tot['bills']) : 0;
        $columns = $this->cols([['seller', 'text'], ['channel', 'enum:ap.channel_'], ['bills', 'int'], ['units', 'int'], ['revenue', 'iqd'], ['avg', 'iqd'], ['discounts', 'iqd'],
            ['refunds', 'iqd'], ['net', 'iqd'], ['cost', 'iqd', true], ['profit', 'iqd', true]]);

        return $this->table($columns, collect($rows)->sortByDesc('revenue'), $tot);
    }

    /* ───────── money ───────── */

    /** Sales − refunds = net sales; − cost of the bottles = gross profit; − every expense = net profit. */
    private function profitLoss(int $from, int $to): array
    {
        $revenue = (int) $this->sales($from, $to)->sum('total_iqd');
        $refunds = (int) $this->refunds($from, $to)->sum('refund_iqd');
        // what went out at cost: the bottles sold, and apart from them the ones given as gifts (less what came back of each)
        $out = $this->sales($from, $to)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->selectRaw('coalesce(sum(case when sale_items.is_gift then 0 else sale_items.unit_cost_iqd * sale_items.qty end), 0) as sold,
                coalesce(sum(case when sale_items.is_gift then sale_items.unit_cost_iqd * sale_items.qty else 0 end), 0) as gifts')->first();
        $back = $this->returnedCost($from, $to);
        $cogs = (int) $out->sold - (int) $back->where('is_gift', false)->sum('cost');
        $gifts = (int) $out->gifts - (int) $back->filter(fn ($r) => (bool) $r->is_gift)->sum('cost');
        $net = $revenue - $refunds;
        $gross = $net - $cogs - $gifts;
        $byCat = Expense::whereBetween('spent_at', [$from, $to])->selectRaw('category, coalesce(sum(amount_iqd), 0) as t')->groupBy('category')->pluck('t', 'category')->map(fn ($v) => (int) $v)->sortDesc();
        $delegates = $this->expenses->delegateExpenses($from, $to);
        $spent = $byCat->sum() + $delegates;
        $line = fn (string $item, int $amount, string $kind = 'line') => ['item' => $item, 'amount' => $amount, 'share' => self::pct($amount, $net), 'kind' => $kind];
        $rows = [
            $line('pl.sales', $revenue), $line('pl.refunds', -$refunds), $line('pl.net_sales', $net, 'subtotal'),
            $line('pl.cogs', -$cogs),
            ...($gifts ? [$line('pl.gifts', -$gifts)] : []),
            $line('pl.gross_profit', $gross, 'subtotal'),
        ];
        foreach ($byCat as $cat => $amount) {
            $rows[] = $line('exp.cat_'.$cat, -$amount, 'expense');
        }
        if ($delegates) {
            $rows[] = $line('pl.delegate_expenses', -$delegates, 'expense');
        }
        $rows[] = $line('pl.expenses', -$spent, 'subtotal');
        $rows[] = $line('pl.net_profit', $gross - $spent, 'total');

        return $this->table($this->cols([['item', 'label'], ['amount', 'iqd'], ['share', 'pct']]), $rows, null, [
            ['label' => 'pl.net_sales', 'type' => 'iqd', 'value' => $net], ['label' => 'pl.gross_profit', 'type' => 'iqd', 'value' => $gross],
            ['label' => 'pl.expenses', 'type' => 'iqd', 'value' => $spent], ['label' => 'pl.net_profit', 'type' => 'iqd', 'value' => $gross - $spent],
        ]);
    }

    /**
     * Every perfume given as a gift in the window: when, on which bill, by whom and to whom, what it would have sold for,
     * and — for those who may see costs — what it cost the shop (the amount the profit went down by). Bottles given back
     * are left out.
     */
    private function giftList(int $from, int $to): array
    {
        $rows = $this->sales($from, $to)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')->where('sale_items.is_gift', true)
            ->orderBy('sales.sold_at')
            ->get(['sale_items.id', 'sales.sold_at', 'sales.number', 'sales.user_name', 'sales.customer_name', 'sale_items.name', 'sale_items.label',
                'sale_items.qty', 'sale_items.returned_qty', 'sale_items.unit_price_iqd', 'sale_items.unit_cost_iqd'])
            ->map(function ($i) {
                $qty = max(0, (int) $i->qty - (int) $i->returned_qty);

                return ['id' => (string) $i->id, 'date' => (int) $i->sold_at, 'number' => $i->number, 'product' => json_decode($i->name, true) ?: ['en' => (string) $i->name],
                    'size' => $i->label, 'qty' => $qty, 'value' => $qty * (int) $i->unit_price_iqd, 'cost' => $qty * (int) $i->unit_cost_iqd,
                    'by' => $i->user_name, 'customer' => $i->customer_name ?: null];
            })->filter(fn ($r) => $r['qty'] > 0)->values();
        $columns = $this->cols([['date', 'datetime'], ['number', 'text'], ['product', 'name'], ['size', 'text'], ['qty', 'int'], ['value', 'iqd'], ['cost', 'iqd', true],
            ['by', 'text'], ['customer', 'text']]);

        return $this->table($columns, $rows, ['qty' => $rows->sum('qty'), 'value' => $rows->sum('value'), 'cost' => $rows->sum('cost')], array_values(array_filter([
            ['label' => 'rc.gift_bottles', 'type' => 'int', 'value' => (int) $rows->sum('qty')],
            ['label' => 'rc.gift_value', 'type' => 'iqd', 'value' => (int) $rows->sum('value')],
            $this->fin ? ['label' => 'rc.gift_cost', 'type' => 'iqd', 'value' => (int) $rows->sum('cost')] : null,
        ])));
    }

    private function expenseList(int $from, int $to): array
    {
        $rows = Expense::whereBetween('spent_at', [$from, $to])->orderBy('spent_at')->get()->map(fn (Expense $e) => [
            'id' => $e->id, 'date' => $e->spent_at, 'category' => $e->category, 'note' => $e->note, 'method' => $e->method,
            'amount' => Money::out($e->amount), 'currency' => $e->currency, 'amountIQD' => $e->amount_iqd, 'by' => $e->user_name,
        ]);
        $columns = $this->cols([['date', 'date'], ['category', 'enum:exp.cat_'], ['note', 'text'], ['method', 'enum:pay.'], ['amount', 'money'], ['amountIQD', 'iqd'], ['by', 'text']]);

        return $this->table($columns, $rows, ['amountIQD' => (int) $rows->sum('amountIQD')], [
            ['label' => 'rc.amountIQD', 'type' => 'iqd', 'value' => (int) $rows->sum('amountIQD')],
            ['label' => 'pl.delegate_expenses', 'type' => 'iqd', 'value' => $this->expenses->delegateExpenses($from, $to)],
        ]);
    }

    /** Each delegate's sales after refunds, their percentage, and what they earned. */
    private function commission(int $from, int $to): array
    {
        $people = User::with('role')->where('active', true)->orderBy('name')->get()->filter(fn (User $u) => DelegateService::isDelegate($u));
        $sales = $this->delegateBills($from, $to)->selectRaw('user_id, count(*) as n, coalesce(sum(total_iqd), 0) as t')->groupBy('user_id')->get()->keyBy('user_id');
        $refunds = DB::table('returns')->join('sales', 'sales.id', '=', 'returns.sale_id')->where('sales.channel', 'delegate')
            ->whereBetween('returns.occurred_at', [$from, $to])->where('returns.refund_method', '!=', 'store_credit')
            ->selectRaw('sales.user_id, coalesce(sum(returns.refund_iqd), 0) as t')->groupBy('sales.user_id')->pluck('t', 'user_id');
        $rows = $people->map(function (User $u) use ($sales, $refunds) {
            $gross = (int) ($sales[$u->id]->t ?? 0);
            $back = (int) ($refunds[$u->id] ?? 0);
            $pct = (float) $u->commission_pct;

            return ['id' => $u->id, 'delegate' => $u->name, 'bills' => (int) ($sales[$u->id]->n ?? 0), 'sales' => $gross, 'refunds' => $back, 'net' => $gross - $back,
                'rate' => round($pct, 2), 'commission' => (int) round(max(0, $gross - $back) * $pct / 100)];
        })->sortByDesc('net')->values();
        $tot = ['bills' => $rows->sum('bills'), 'sales' => $rows->sum('sales'), 'refunds' => $rows->sum('refunds'), 'net' => $rows->sum('net'), 'commission' => $rows->sum('commission')];
        $columns = $this->cols([['delegate', 'text'], ['bills', 'int'], ['sales', 'iqd'], ['refunds', 'iqd'], ['net', 'iqd'], ['rate', 'pct'], ['commission', 'iqd']]);

        return $this->table($columns, $rows, $tot);
    }

    /**
     * Every sale a delegate made: when, which shop and where (the phone's GPS when the bill was finished, else the
     * shop's saved spot), what was sold, and the bill in the currency it was made in (dollars, as a rule).
     */
    private function delegateSales(int $from, int $to): array
    {
        $sales = $this->delegateBills($from, $to)->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->orderByDesc('sales.sold_at')
            ->get(['sales.id', 'sales.number', 'sales.sold_at', 'sales.user_name', 'sales.customer_name', 'sales.total_iqd', 'sales.due_iqd', 'sales.exchange_rate', 'sales.currency',
                'sales.lat', 'sales.lng', 'customers.city', 'customers.lat as shop_lat', 'customers.lng as shop_lng']);
        $lines = DB::table('sale_items')->whereIn('sale_id', $sales->pluck('id'))->orderBy('position')->get(['sale_id', 'name', 'label', 'qty'])->groupBy('sale_id');
        $usdIn = DB::table('sale_payments')->whereIn('sale_id', $sales->pluck('id'))->where('method', 'cash_usd')->sum('tendered');
        $rows = $sales->map(function ($s) use ($lines) {
            $items = ($lines[$s->id] ?? collect())->map(fn ($i) => ['name' => json_decode($i->name, true) ?: ['en' => (string) $i->name], 'label' => $i->label, 'qty' => (int) $i->qty])->values()->all();
            $usd = $s->currency === 'USD' && $s->exchange_rate > 0;
            [$lat, $lng] = $s->lat !== null ? [$s->lat, $s->lng] : [$s->shop_lat, $s->shop_lng];

            return [
                'id' => $s->id, 'date' => (int) $s->sold_at, 'number' => $s->number, 'delegate' => $s->user_name, 'soldTo' => $s->customer_name ?: null, 'area' => $s->city ?: null,
                'place' => $lat !== null && $lng !== null ? round((float) $lat, 6).','.round((float) $lng, 6) : null, 'sold' => $items,
                'units' => array_sum(array_column($items, 'qty')), 'amount' => $usd ? round($s->total_iqd / $s->exchange_rate, 2) : (int) $s->total_iqd, 'currency' => $usd ? 'USD' : 'IQD',
                'amountIQD' => (int) $s->total_iqd, 'debt' => (int) $s->due_iqd,
            ];
        });
        $columns = $this->cols([['date', 'datetime'], ['delegate', 'text'], ['soldTo', 'text'], ['area', 'text'], ['place', 'map'], ['sold', 'items'],
            ['units', 'int'], ['amount', 'money'], ['amountIQD', 'iqd'], ['debt', 'iqd'], ['number', 'text']]);

        return $this->table($columns, $rows, ['units' => $rows->sum('units'), 'amountIQD' => $rows->sum('amountIQD'), 'debt' => $rows->sum('debt')], [
            ['label' => 'rc.bills', 'type' => 'int', 'value' => $rows->count()],
            ['label' => 'rc.usd_received', 'type' => 'usd', 'value' => round((float) $usdIn, 2)],
            ['label' => 'rc.amountIQD', 'type' => 'iqd', 'value' => $rows->sum('amountIQD')],
            ['label' => 'rc.debt', 'type' => 'iqd', 'value' => $rows->sum('debt')],
        ]);
    }

    /** Who owes the shop, and since when (the oldest debt is paid off first). */
    private function debtAging(): array
    {
        $rows = $this->debts->aging()->map(fn ($r) => ['id' => $r['id'], 'customer' => $r['name'], 'phone' => $r['phone'], 'type' => $r['type'], 'balance' => $r['balanceIQD'],
            'age0' => $r['age0'], 'age31' => $r['age31'], 'age61' => $r['age61'], 'age91' => $r['age91'], 'lastPayment' => $r['lastPaymentAt']]);
        $tot = ['balance' => $rows->sum('balance'), 'age0' => $rows->sum('age0'), 'age31' => $rows->sum('age31'), 'age61' => $rows->sum('age61'), 'age91' => $rows->sum('age91')];
        $columns = $this->cols([['customer', 'text'], ['phone', 'text'], ['type', 'enum:cust.type_'], ['balance', 'iqd'], ['age0', 'iqd'], ['age31', 'iqd'], ['age61', 'iqd'], ['age91', 'iqd'], ['lastPayment', 'date']]);

        return $this->table($columns, $rows, $tot, [
            ['label' => 'rc.balance', 'type' => 'iqd', 'value' => $tot['balance']],
            ['label' => 'rc.customers', 'type' => 'int', 'value' => $rows->count()],
            ['label' => 'rc.age91', 'type' => 'iqd', 'value' => $tot['age91']],
        ]);
    }

    /**
     * Every debt movement in the window, oldest first: for customers the bills sold on debt, the payments collected and
     * the returns taken off a debt; for suppliers the deliveries received and the payments made.
     */
    private function debtMovements(string $side, int $from, int $to): array
    {
        $rows = collect(array_reverse($this->debts->movements($from, $to, $side === 'customer', $side === 'supplier')))->map(fn ($m) => [
            'id' => $m['id'], 'date' => $m['at'], 'movement' => $m['kind'], 'party' => $m['party'], 'ref' => $m['ref'],
            'added' => $m['sign'] > 0 ? $m['amount'] : null, 'paidOff' => $m['sign'] < 0 ? $m['amount'] : null, 'currency' => $m['currency'],
            'amountIQD' => $m['sign'] * $m['amountIQD'], 'method' => $m['method'] ? ($side === 'customer' ? 'method.' : 'pay.').$m['method'] : null, 'by' => $m['by'], 'note' => $m['note'],
        ]);
        $added = (int) $rows->where('amountIQD', '>', 0)->sum('amountIQD');
        $paid = (int) -$rows->where('amountIQD', '<', 0)->sum('amountIQD');
        $columns = $this->cols([['date', 'datetime'], ['movement', 'enum:debt.kind_'], ['party', 'text'], ['ref', 'text'], ['added', 'money'], ['paidOff', 'money'],
            ['amountIQD', 'iqd'], ['method', 'label'], ['by', 'text'], ['note', 'text']]);
        $owed = $side === 'customer' ? (int) $this->debts->aging()->sum('balanceIQD') : (int) $this->debts->supplierBalances()->where('balance', '>', 0)->sum('balanceIQD');

        return $this->table($columns, $rows, ['amountIQD' => $added - $paid], [
            ['label' => $side === 'customer' ? 'rc.debt_given' : 'rc.debt_bought', 'type' => 'iqd', 'value' => $added],
            ['label' => $side === 'customer' ? 'rc.debt_collected' : 'rc.debt_paid', 'type' => 'iqd', 'value' => $paid],
            ['label' => 'rc.debt_change', 'type' => 'iqd', 'value' => $added - $paid],
            ['label' => $side === 'customer' ? 'rc.debt_owed_now' : 'rc.debt_we_owe_now', 'type' => 'iqd', 'value' => $owed],
        ]);
    }

    /** What the shop owes each supplier now: received, paid and left, in the supplier's currency and in dinars. */
    private function supplierBalances(): array
    {
        $rows = $this->debts->supplierBalances()->filter(fn ($r) => $r['active'] || $r['balance'] != 0)->sortByDesc('balanceIQD')->map(fn ($r) => [
            'id' => $r['id'], 'supplier' => $r['name'], 'phone' => $r['phone'], 'received' => $r['received'], 'paid' => $r['paid'], 'left' => $r['balance'], 'currency' => $r['currency'],
            'leftIQD' => $r['balanceIQD'], 'lastPayment' => $r['lastPaymentAt'],
        ])->values();
        $columns = $this->cols([['supplier', 'text'], ['phone', 'text'], ['received', 'money'], ['paid', 'money'], ['left', 'money'], ['leftIQD', 'iqd'], ['lastPayment', 'date']]);
        $owing = $rows->where('left', '>', 0);

        return $this->table($columns, $rows, ['leftIQD' => (int) $owing->sum('leftIQD')], [
            ['label' => 'rc.debt_we_owe_now', 'type' => 'iqd', 'value' => (int) $owing->sum('leftIQD')],
            ['label' => 'rc.usd_owed', 'type' => 'usd', 'value' => round((float) $owing->where('currency', 'USD')->sum('left'), 2)],
            ['label' => 'rc.suppliers_owed', 'type' => 'int', 'value' => $owing->count()],
        ]);
    }

    /**
     * Sizes sold on bills that were saved with a cost of 0 — those sales count as pure profit. One row per size, all
     * time; `fix` is the cost the screen offers to write into those bills (the size's cost now, when it has one).
     */
    private function missingCost(): array
    {
        $lines = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', '!=', 'voided')->where('sale_items.unit_cost_iqd', 0)
            ->get(['sale_items.variant_id', 'sale_items.sale_id', 'sale_items.name', 'sale_items.label', 'sale_items.sku', 'sale_items.qty', 'sale_items.returned_qty', 'sale_items.line_total_iqd', 'sales.sold_at']);
        $cost = DB::table('variants')->whereIn('id', $lines->pluck('variant_id')->unique())->pluck('cost_iqd', 'id');
        $rows = $lines->groupBy('variant_id')->map(function (Collection $g, string $vid) use ($cost) {
            $first = $g->first();
            $net = fn ($i) => max(0, (int) $i->qty - (int) $i->returned_qty);
            $now = (int) ($cost[$vid] ?? 0);

            return ['id' => $vid, 'product' => json_decode($first->name, true), 'size' => $first->label, 'sku' => $first->sku,
                'bills' => $g->pluck('sale_id')->unique()->count(), 'units' => $g->sum($net),
                'revenue' => $g->sum(fn ($i) => (int) $i->qty ? (int) round($i->line_total_iqd * $net($i) / (int) $i->qty) : 0),
                'firstSold' => (int) $g->min('sold_at'), 'lastSold' => (int) $g->max('sold_at'), 'unitCost' => $now, 'fix' => $now];
        })->sortByDesc('revenue')->values();
        $columns = $this->cols([['product', 'name'], ['size', 'text'], ['sku', 'text'], ['bills', 'int'], ['units', 'int'], ['revenue', 'iqd'],
            ['firstSold', 'date'], ['lastSold', 'date'], ['unitCost', 'iqd'], ['fix', 'iqd']]);

        return $this->table($columns, $rows, ['bills' => $rows->sum('bills'), 'units' => $rows->sum('units'), 'revenue' => $rows->sum('revenue')], [
            ['label' => 'rc.revenue', 'type' => 'iqd', 'value' => $rows->sum('revenue')], ['label' => 'rc.units', 'type' => 'int', 'value' => $rows->sum('units')],
        ]);
    }

    /* ───────── stock ───────── */

    /** Every size: bottles in the shop and in the vans, and what they are worth at cost and at the shop price. */
    private function stockValuation(): array
    {
        $shop = $this->stock->map();
        $vans = DB::table('stock')->where('location_id', 'like', 'van:%')->selectRaw('variant_id, coalesce(sum(qty), 0) as q')->groupBy('variant_id')->pluck('q', 'variant_id');
        $rows = $this->variants()->map(function ($v) use ($shop, $vans) {
            $s = (int) ($shop[$v->id] ?? 0);
            $van = (int) ($vans[$v->id] ?? 0);
            $count = max(0, $s) + max(0, $van);

            return ['id' => $v->id, 'product' => json_decode($v->name, true), 'size' => $v->label, 'sku' => $v->sku, 'brand' => $v->brand, 'shop' => $s, 'vans' => $van, 'total' => $s + $van,
                'unitCost' => (int) $v->cost_iqd, 'costValue' => $count * (int) $v->cost_iqd, 'unitRetail' => (int) $v->retail_iqd, 'retailValue' => $count * (int) $v->retail_iqd];
        })->sortByDesc('costValue')->values();
        $tot = ['shop' => $rows->sum('shop'), 'vans' => $rows->sum('vans'), 'total' => $rows->sum('total'), 'costValue' => $rows->sum('costValue'), 'retailValue' => $rows->sum('retailValue')];
        $columns = $this->cols([['product', 'name'], ['size', 'text'], ['sku', 'text'], ['brand', 'text'], ['shop', 'int'], ['vans', 'int'], ['total', 'int'],
            ['unitCost', 'iqd'], ['costValue', 'iqd'], ['unitRetail', 'iqd'], ['retailValue', 'iqd']]);

        return $this->table($columns, $rows, $tot, [
            ['label' => 'rc.costValue', 'type' => 'iqd', 'value' => $tot['costValue']], ['label' => 'rc.retailValue', 'type' => 'iqd', 'value' => $tot['retailValue']],
            ['label' => 'rc.total', 'type' => 'int', 'value' => $tot['total']],
        ]);
    }

    /** Sizes in stock that sold fewer than two bottles in the window, the longest-idle first. */
    private function slowMovers(int $from, int $to): array
    {
        $now = Time::nowMs();
        $shop = $this->stock->map();
        $vans = DB::table('stock')->where('location_id', 'like', 'van:%')->selectRaw('variant_id, coalesce(sum(qty), 0) as q')->groupBy('variant_id')->pluck('q', 'variant_id');
        $sold = [];
        foreach ($this->items($from, $to, everyone: true) as $i) { // one stock: the delegates' sales move it too
            $sold[$i->variant_id] = ($sold[$i->variant_id] ?? 0) + $i->sold_qty;
        }
        $last = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.status', '!=', 'voided')
            ->selectRaw('sale_items.variant_id, max(sales.sold_at) as at')->groupBy('sale_items.variant_id')->pluck('at', 'variant_id');
        $rows = $this->variants()->map(function ($v) use ($shop, $vans, $sold, $last, $now) {
            $stock = max(0, (int) ($shop[$v->id] ?? 0)) + max(0, (int) ($vans[$v->id] ?? 0));
            $at = isset($last[$v->id]) ? (int) $last[$v->id] : null;

            return ['id' => $v->id, 'product' => json_decode($v->name, true), 'size' => $v->label, 'sku' => $v->sku, 'stock' => $stock, 'sold' => (int) ($sold[$v->id] ?? 0),
                'lastSold' => $at, 'idleDays' => $at ? intdiv($now - $at, self::DAY_MS) : null, 'costValue' => $stock * (int) $v->cost_iqd];
        })->filter(fn ($r) => $r['stock'] > 0 && $r['sold'] < 2)
            ->sortBy([['sold', 'asc'], [fn ($a, $b) => ($b['idleDays'] ?? PHP_INT_MAX) <=> ($a['idleDays'] ?? PHP_INT_MAX)]])->values();
        $columns = $this->cols([['product', 'name'], ['size', 'text'], ['sku', 'text'], ['stock', 'int'], ['sold', 'int'], ['lastSold', 'date'], ['idleDays', 'int'], ['costValue', 'iqd', true]]);

        return $this->table($columns, $rows, ['stock' => $rows->sum('stock'), 'sold' => $rows->sum('sold'), 'costValue' => $rows->sum('costValue')]);
    }

    /** Deliveries received from suppliers in the window. */
    private function purchases(int $from, int $to): array
    {
        $rows = DB::table('purchase_receipts')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_receipts.purchase_order_id')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_receipts.supplier_id')
            ->whereBetween('purchase_receipts.received_at', [$from, $to])->orderBy('purchase_receipts.received_at')
            ->get(['purchase_receipts.id', 'purchase_receipts.received_at', 'purchase_orders.number', 'suppliers.name', 'purchase_receipts.currency',
                'purchase_receipts.total', 'purchase_receipts.total_iqd', 'purchase_receipts.user_name']);
        $units = DB::table('purchase_receipt_items')->whereIn('purchase_receipt_id', $rows->pluck('id'))->selectRaw('purchase_receipt_id, coalesce(sum(qty), 0) as q')->groupBy('purchase_receipt_id')->pluck('q', 'purchase_receipt_id');
        $rows = $rows->map(fn ($r) => ['id' => $r->id, 'date' => (int) $r->received_at, 'order' => $r->number, 'supplier' => $r->name, 'units' => (int) ($units[$r->id] ?? 0),
            'amount' => Money::out($r->total), 'currency' => $r->currency, 'amountIQD' => (int) $r->total_iqd, 'by' => $r->user_name]);
        $columns = $this->cols([['date', 'datetime'], ['order', 'text'], ['supplier', 'text'], ['units', 'int'], ['amount', 'money'], ['amountIQD', 'iqd'], ['by', 'text']]);

        return $this->table($columns, $rows, ['units' => $rows->sum('units'), 'amountIQD' => $rows->sum('amountIQD')]);
    }

    /* ───────── staff ───────── */

    /** Shifts opened in the window: the float, what was sold, the cash expected and counted, and the difference. */
    private function shiftList(int $from, int $to): array
    {
        $codes = DB::table('devices')->pluck('code', 'id');
        $rows = Shift::whereBetween('opened_at', [$from, $to])->orderBy('opened_at')->get()->map(function (Shift $s) use ($codes) {
            $t = $s->status === 'open' ? $this->shifts->totals($s) : ((array) ($s->totals ?? []));

            return ['id' => $s->id, 'cashier' => $s->user_name, 'till' => $codes[$s->device_id] ?? '', 'opened' => (int) $s->opened_at, 'closed' => $s->closed_at ? (int) $s->closed_at : null,
                'opening' => (int) $s->opening_iqd, 'sales' => (int) ($t['salesIQD'] ?? 0), 'expected' => (int) ($t['expectedIQD'] ?? 0),
                'counted' => $s->counted_iqd === null ? null : (int) $s->counted_iqd, 'difference' => $s->variance_iqd === null ? null : (int) $s->variance_iqd, 'status' => $s->status];
        });
        $columns = $this->cols([['cashier', 'text'], ['till', 'text'], ['opened', 'datetime'], ['closed', 'datetime'], ['opening', 'iqd'], ['sales', 'iqd'], ['expected', 'iqd'],
            ['counted', 'iqd'], ['difference', 'iqd'], ['status', 'enum:rx.shift_']]);

        return $this->table($columns, $rows, ['sales' => $rows->sum('sales'), 'difference' => $rows->sum('difference')]);
    }

    private function variants(): Collection
    {
        return DB::table('variants')->join('products', 'products.id', '=', 'variants.product_id')
            ->where('variants.active', true)->where('products.active', true)
            ->orderBy('products.brand')->orderBy('variants.sku')
            ->get(['variants.id', 'variants.label', 'variants.sku', 'variants.cost_iqd', 'variants.retail_iqd', 'products.name', 'products.brand']);
    }
}
