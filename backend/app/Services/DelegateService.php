<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Models\Collection;
use App\Models\Customer;
use App\Models\DelegateClosing;
use App\Models\DelegateLocation;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\DelegatePayment;
use App\Models\DelegatePrice;
use App\Models\StockRequest;
use App\Models\User;
use App\Models\Variant;
use App\Models\Visit;
use App\Services\Concerns\RequiresPermission;
use App\Support\Time;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Field sales. A delegate sells the shop's own stock — one stock for the shop and its delegates, so a delegate's sale
 * takes bottles off the same count a till sells from. What is the delegate's own is the dollar price they sell at.
 * Delegates also log visits, ask for more stock, and hand over a daily closing that a manager approves.
 *
 * `van(...)` names the per-delegate stock locations delegates used to have; they were merged into the shop's stock
 * (see the 2026_12_01 migration) and nothing puts stock there any more.
 */
class DelegateService
{
    use RequiresPermission;

    public function __construct(private StockService $stock, private AuditService $audit) {}

    public static function van(string $userId): string
    {
        return 'van:'.$userId;
    }

    /** Someone who works a van: their role opens the delegate app and lets them sell from it (the Super Admin can do anything but has no van). */
    public static function isDelegate(User $u): bool
    {
        $u->loadMissing('role');

        return ! $u->isSuperAdmin() && in_array('delegate', $u->role->apps ?? [], true) && $u->can('delegate.sell');
    }

    private function delegateOrFail(string $id): User
    {
        $u = User::with('role')->find($id);
        if (! $u || ! self::isDelegate($u)) {
            throw AppException::notFound();
        }

        return $u;
    }

    /** The delegate themself, or a manager. */
    private function canSee(User $actor, string $delegateId): void
    {
        if ($actor->id !== $delegateId) {
            $this->need($actor, 'delegates.manage');
        }
    }

    /* ───────────────────────── overview ───────────────────────── */

    /**
     * Money in the currency it was taken in: a dollar bill counts its dollars (its dinar total at the bill's own
     * rate), a dinar bill its dinars. Delegates sell in dollars as a rule, so their screens show dollars, not dinars.
     *
     * @param  iterable<object{total_iqd: int|string, currency: string|null, exchange_rate: int|string|null}>  $bills
     * @return array{usd: float, iqd: int}
     */
    public static function inCurrency(iterable $bills): array
    {
        $usd = 0.0;
        $iqd = 0;
        foreach ($bills as $b) {
            $rate = (int) ($b->exchange_rate ?? 0);
            if (($b->currency ?? 'IQD') === 'USD' && $rate > 0) {
                $usd += (int) $b->total_iqd / $rate;
            } else {
                $iqd += (int) $b->total_iqd;
            }
        }

        return ['usd' => round($usd, 2), 'iqd' => $iqd];
    }

    /** @return array<int, array<string, mixed>> one row per delegate, for the manager's screen */
    public function overview(User $actor): array
    {
        $this->need($actor, 'delegates.manage');
        [$from, $to] = [Time::startOfDayMs(), Time::endOfDayMs()];

        return User::with('role')->orderBy('name')->get()->filter(fn (User $u) => self::isDelegate($u))->map(function (User $u) use ($from, $to) {
            $sales = Sale::where('user_id', $u->id)->where('channel', 'delegate')->where('status', '!=', 'voided')->whereBetween('sold_at', [$from, $to]);

            return [
                'id' => $u->id, 'name' => $u->name, 'color' => $u->color, 'active' => $u->active, 'lastLoginAt' => $u->last_login_at,
                'todaySalesIQD' => (int) (clone $sales)->sum('total_iqd'), 'todaySalesCount' => (clone $sales)->count(),
                // the same sales in the currency they were made in (dollars, as a rule)
                'todaySales' => self::inCurrency((clone $sales)->get(['total_iqd', 'currency', 'exchange_rate'])),
                'todayCollectionsIQD' => (int) Collection::where('user_id', $u->id)->whereBetween('occurred_at', [$from, $to])->sum('amount_iqd'),
                'todayVisits' => Visit::where('user_id', $u->id)->whereBetween('occurred_at', [$from, $to])->count(),
                'openRequests' => StockRequest::where('user_id', $u->id)->where('status', 'open')->count(),
                'pendingClosings' => DelegateClosing::where('user_id', $u->id)->where('status', 'submitted')->count(),
                'lastLocation' => $this->lastLocation($u->id),
            ];
        })->values()->all();
    }

    /**
     * Every delegate over a stretch of days, in dollars (the POS's Reports → Delegates): what each sold (by the day he
     * sold it), what the shop received of his bills in the stretch (those count in the shop's sales, on the day they
     * were received), and what is still waiting — bills not received yet and the cash he holds right now.
     *
     * @return array{delegates: array<int, array<string, mixed>>, totals: array<string, mixed>}
     */
    public function summary(User $actor, int $from, int $to): array
    {
        $this->need($actor, 'delegates.manage');
        $people = User::with('role')->where('active', true)->orderBy('name')->get()->filter(fn (User $u) => self::isDelegate($u))->values();
        $ids = $people->pluck('id')->all();
        $cols = ['id', 'user_id', 'total_iqd', 'currency', 'exchange_rate'];
        $bills = fn () => Sale::whereIn('user_id', $ids)->where('channel', 'delegate')->where('status', '!=', 'voided');
        $sold = $bills()->whereBetween('sold_at', [$from, $to])->get($cols)->groupBy('user_id');
        $received = $bills()->whereNotNull('counted_at')->whereBetween('counted_at', [$from, $to])->get($cols)->groupBy('user_id');
        $waiting = $bills()->whereNull('counted_at')->get($cols)->groupBy('user_id');
        $units = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereIn('sales.id', $sold->flatten()->pluck('id'))->selectRaw('sales.user_id, coalesce(sum(sale_items.qty), 0) as q')
            ->groupBy('sales.user_id')->pluck('q', 'user_id');
        $held = $ids ? $this->cashHeld($ids) : [];
        $open = DelegatePayment::open($ids)->get()->groupBy('user_id');

        $rows = $people->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'color' => $u->color,
            'bills' => ($sold[$u->id] ?? collect())->count(), 'units' => (int) ($units[$u->id] ?? 0),
            'sold' => self::inCurrency($sold[$u->id] ?? []),
            'received' => ['bills' => ($received[$u->id] ?? collect())->count()] + self::inCurrency($received[$u->id] ?? []),
            'waiting' => ['bills' => ($waiting[$u->id] ?? collect())->count()] + self::inCurrency($waiting[$u->id] ?? []),
            'cashIQD' => (int) ($held[$u->id]['cashIQD'] ?? 0), 'cashUSD' => (float) ($held[$u->id]['cashUSD'] ?? 0),
            // part payments handed over since the last "Receive all", and what is left of them for his next bills
            'paidIQD' => (int) ($open[$u->id] ?? collect())->sum('amount_iqd'), 'paidUSD' => round((float) ($open[$u->id] ?? collect())->sum('amount_usd'), 2),
            'creditIQD' => (int) ($open[$u->id] ?? collect())->sum('value_iqd') - (int) ($open[$u->id] ?? collect())->sum('covered_iqd'),
            'lastReceive' => ($l = $this->lastReceive($u->id)) ? ['at' => $l['at'], 'kind' => $l['kind']] : null,
        ])->sortByDesc(fn ($r) => $r['sold']['usd'] * 10_000 + $r['sold']['iqd'])->values();

        $sum = fn (string $k) => ['usd' => round($rows->sum(fn ($r) => $r[$k]['usd']), 2), 'iqd' => (int) $rows->sum(fn ($r) => $r[$k]['iqd'])];

        return ['from' => $from, 'to' => $to, 'rate' => (int) app(SettingsService::class)->get()['currency']['rate'], 'delegates' => $rows->all(), 'totals' => [
            'bills' => $rows->sum('bills'), 'units' => $rows->sum('units'), 'sold' => $sum('sold'),
            'received' => ['bills' => $rows->sum(fn ($r) => $r['received']['bills'])] + $sum('received'),
            'waiting' => ['bills' => $rows->sum(fn ($r) => $r['waiting']['bills'])] + $sum('waiting'),
            'cashIQD' => (int) $rows->sum('cashIQD'), 'cashUSD' => round((float) $rows->sum('cashUSD'), 2),
            'paidIQD' => (int) $rows->sum('paidIQD'), 'paidUSD' => round((float) $rows->sum('paidUSD'), 2),
        ]];
    }

    /**
     * One delegate, over a stretch of days: what they sold, what they collected, what is still owed, which shops
     * they sold to and which perfumes moved.
     *
     * **Owed is owed through them**, not a shop's whole balance: the unpaid part of the sales they made, less the
     * money they collected. A shop may owe the business for something a till sold it, and that is not this figure.
     *
     * @return array<string, mixed>
     */
    public function dashboard(User $actor, string $delegateId, int $from, int $to): array
    {
        $this->canSee($actor, $delegateId);
        $delegate = $this->delegateOrFail($delegateId);

        $sales = Sale::where('user_id', $delegateId)->where('channel', 'delegate')
            ->where('status', '!=', 'voided')->whereBetween('sold_at', [$from, $to]);

        $soldIQD = (int) (clone $sales)->sum('total_iqd');
        $dueIQD = (int) (clone $sales)->sum('due_iqd');
        $collectedIQD = (int) Collection::where('user_id', $delegateId)->whereBetween('occurred_at', [$from, $to])->sum('amount_iqd');

        $ids = (clone $sales)->pluck('id');
        $units = (int) SaleItem::whereIn('sale_id', $ids)->sum('qty');

        $bills = (clone $sales)->get(['id', 'customer_id', 'customer_name', 'total_iqd', 'due_iqd', 'currency', 'exchange_rate']);

        // which shops, and how much from each — in the currency each bill was made in
        $shops = $bills->groupBy(fn ($b) => ($b->customer_id ?? '').'|'.$b->customer_name)
            ->map(fn ($g) => [
                'customerId' => $g->first()->customer_id, 'name' => $g->first()->customer_name ?: null,
                'sales' => $g->count(), 'totalIQD' => (int) $g->sum('total_iqd'), 'owedIQD' => (int) $g->sum('due_iqd'),
                'sold' => self::inCurrency($g),
            ])->sortByDesc('totalIQD')->take(50)->values()->all();

        // Which perfumes moved, by bottles. Grouped by the id alone: `sale_items.name` is a json column and
        // PostgreSQL has no equality operator for json, so grouping by it is an error there (and silently fine
        // on SQLite). The names are read back from the variants afterwards.
        $moved = SaleItem::whereIn('sale_id', $ids)
            ->selectRaw('variant_id, sum(qty) as qty, sum(line_total_iqd) as total')
            ->groupBy('variant_id')->orderByDesc('qty')->limit(50)->get();

        $named = Variant::with('product')->whereIn('id', $moved->pluck('variant_id')->filter())->get()->keyBy('id');
        // each line in the currency of its bill, for the dollar figures
        $byId = $bills->keyBy('id');
        $lines = SaleItem::whereIn('sale_id', $ids)->whereIn('variant_id', $moved->pluck('variant_id'))->get(['sale_id', 'variant_id', 'line_total_iqd'])
            ->map(fn ($l) => (object) ['variant_id' => $l->variant_id, 'total_iqd' => (int) $l->line_total_iqd,
                'currency' => $byId[$l->sale_id]->currency ?? 'IQD', 'exchange_rate' => $byId[$l->sale_id]->exchange_rate ?? 0])
            ->groupBy('variant_id');
        $moved = $moved->map(fn ($r) => [
            'variantId' => $r->variant_id,
            'name' => $named[$r->variant_id]?->product?->name ?? ['en' => '', 'ar' => '', 'ku' => ''],
            'label' => $named[$r->variant_id]?->label ?? '',
            'qty' => (int) $r->qty, 'totalIQD' => (int) $r->total,
            'sold' => self::inCurrency($lines[$r->variant_id] ?? []),
        ])->all();

        return [
            'delegate' => ['id' => $delegate->id, 'name' => $delegate->name, 'color' => $delegate->color],
            'from' => $from, 'to' => $to,
            'soldIQD' => $soldIQD,
            // what he sold, in the currency it was sold in (dollars, as a rule): the figure the screen shows
            'sold' => self::inCurrency($bills),
            'salesCount' => (clone $sales)->count(),
            'units' => $units,
            'collectedIQD' => $collectedIQD,
            // what the shops he sold to still owe through him
            'owedIQD' => max(0, $dueIQD - $collectedIQD),
            'dueIQD' => $dueIQD,
            'visits' => Visit::where('user_id', $delegateId)->whereBetween('occurred_at', [$from, $to])->count(),
            'shops' => $shops,
            'moved' => $moved,
        ];
    }

    /**
     * What this delegate sells each size for, beside the shop’s own figures.
     *
     * A size they carry but have not priced is still listed, showing what they would fall back to, so a manager
     * can see at a glance which are their own figures and which follow the shop’s dollar list.
     *
     * @return array<int, array<string, mixed>>
     */
    public function prices(User $actor, string $delegateId): array
    {
        $this->canSee($actor, $delegateId);
        $this->delegateOrFail($delegateId);

        $own = DelegatePrice::forDelegate($delegateId);
        $qty = $this->stock->map(StockService::LOCATION); // the shop's stock, which delegates sell from
        $wanted = array_values(array_unique([...array_keys($own), ...array_keys(array_filter($qty))]));

        return Variant::with('product')->whereIn('id', $wanted)->get()
            ->map(fn (Variant $v) => [
                'variantId' => $v->id, 'productId' => $v->product_id, 'name' => $v->product->name, 'brand' => $v->product->brand,
                'label' => $v->label, 'sku' => $v->sku,
                'qty' => $qty[$v->id] ?? 0,
                // their own price, and what they would charge without one
                'ownCents' => $own[$v->id] ?? null,
                'shopCents' => (int) $v->wholesale_usd_cents,
                'retailIQD' => $v->retail_iqd,
            ])
            ->sortBy(fn ($r) => Str::lower($r['name']['en'] ?? ''))->values()->all();
    }

    /**
     * Sets this delegate’s own prices. A delegate may set their own; a manager may set anyone’s.
     *
     * `null` or zero removes the row, so the size falls back to the shop’s dollar list. Who wrote it is kept,
     * because a delegate pricing their own round and a manager correcting them are different things.
     *
     * @param  array<string, int|null>  $rows  variantId => cents, or null to remove
     */
    public function setPrices(User $actor, string $delegateId, array $rows): int
    {
        $actor->id === $delegateId ? $this->need($actor, 'delegate.sell') : $this->need($actor, 'delegates.manage');
        $this->delegateOrFail($delegateId);

        $known = Variant::whereIn('id', array_keys($rows))->pluck('id')->all();
        $changed = 0;

        DB::transaction(function () use ($actor, $delegateId, $rows, $known, &$changed) {
            foreach ($rows as $variantId => $cents) {
                if (! in_array($variantId, $known, true)) {
                    continue;   // a size that is not on file is ignored, never created
                }
                if ($cents === null || (int) $cents <= 0) {
                    $changed += DelegatePrice::where('user_id', $delegateId)->where('variant_id', $variantId)->delete();

                    continue;
                }
                $row = DelegatePrice::firstOrNew(['user_id' => $delegateId, 'variant_id' => $variantId]);
                if ($row->exists && $row->usd_cents === (int) $cents) {
                    continue;   // setting a price to what it already is changes nothing
                }
                $row->fill(['usd_cents' => (int) $cents, 'set_by' => $actor->id])->save();
                $changed++;
            }
        });

        if ($changed) {
            $this->audit->log($actor, 'delegate.prices', 'user', $delegateId, ['sizes' => $changed, 'own' => $actor->id === $delegateId]);
        }

        return $changed;
    }

    /* ───────────────────────── stock requests ───────────────────────── */

    /** @param array<int, array{variantId: string, qty: int}> $items */
    public function createRequest(User $actor, array $items, string $note = '', ?string $id = null, ?int $at = null): StockRequest
    {
        $this->need($actor, 'delegate.request_stock');
        if ($id && ($existing = StockRequest::find($id))) {
            return $existing; // offline retry
        }
        $items = array_values(array_map(fn ($i) => ['variantId' => (string) $i['variantId'], 'qty' => (int) $i['qty']], array_filter($items, fn ($i) => (int) ($i['qty'] ?? 0) > 0)));
        if (! $items) {
            throw new AppException('invalid_quantity');
        }
        $r = StockRequest::create([
            'id' => $id ?? (string) Str::uuid7(), 'user_id' => $actor->id, 'user_name' => $actor->name, 'items' => $items,
            'note' => trim($note), 'status' => 'open', 'occurred_at' => $at ?? Time::nowMs(),
        ]);
        $this->audit->log($actor, 'delegate.request_stock', 'stock_request', $r->id, ['lines' => count($items)]);

        return $r;
    }

    public function requests(User $actor, ?string $status = null)
    {
        $all = $actor->can('delegates.manage');
        if (! $all) {
            $this->need($actor, 'delegate.request_stock');
        }

        return StockRequest::query()->when(! $all, fn ($q) => $q->where('user_id', $actor->id))
            ->when($status, fn ($q) => $q->where('status', $status))->orderByDesc('occurred_at')->limit(200)->get();
    }

    /**
     * A manager marks a request as handed over. Nothing moves in the stock: the shop and its delegates share one
     * stock, and a bottle only leaves it when it is sold.
     */
    public function fulfilRequest(User $actor, string $id): StockRequest
    {
        $this->need($actor, 'delegates.manage');
        $r = StockRequest::find($id) ?? throw AppException::notFound();
        if ($r->status !== 'open') {
            throw new AppException('request_closed');
        }
        $r->update(['status' => 'fulfilled', 'handled_by' => $actor->id, 'handled_at' => Time::nowMs()]);
        $this->audit->log($actor, 'delegate.request_fulfil', 'stock_request', $r->id);

        return $r;
    }

    /** A manager cancels a request (e.g. stock not available); a delegate can withdraw their own open request. */
    public function cancelRequest(User $actor, string $id): StockRequest
    {
        $r = StockRequest::find($id) ?? throw AppException::notFound();
        if ($r->user_id !== $actor->id) {
            $this->need($actor, 'delegates.manage');
        }
        if ($r->status !== 'open') {
            throw new AppException('request_closed');
        }
        $r->update(['status' => 'cancelled', 'handled_by' => $actor->id, 'handled_at' => Time::nowMs()]);
        $this->audit->log($actor, 'delegate.request_cancel', 'stock_request', $r->id);

        return $r;
    }

    /* ───────────────────────── visits ───────────────────────── */

    /** @param array<string, mixed> $v {id?, customerId?, lat?, lng?, accuracyM?, outcome?, note?, createdAt?} */
    public function recordVisit(User $actor, array $v, ?string $deviceId = null): Visit
    {
        $this->need($actor, 'delegate.visit');
        if (! empty($v['id']) && ($existing = Visit::find($v['id']))) {
            return $existing;
        }
        $customer = ! empty($v['customerId']) ? Customer::find($v['customerId']) : null;
        $lat = isset($v['lat']) && is_numeric($v['lat']) && abs((float) $v['lat']) <= 90 ? (float) $v['lat'] : null;
        $lng = isset($v['lng']) && is_numeric($v['lng']) && abs((float) $v['lng']) <= 180 ? (float) $v['lng'] : null;
        $outcome = in_array($v['outcome'] ?? 'visit', ['visit', 'sale', 'collection', 'no_sale', 'closed'], true) ? ($v['outcome'] ?? 'visit') : 'visit';

        return DB::transaction(function () use ($actor, $v, $customer, $lat, $lng, $outcome, $deviceId) {
            $visit = Visit::create([
                'id' => $v['id'] ?? (string) Str::uuid7(), 'user_id' => $actor->id, 'user_name' => $actor->name,
                'customer_id' => $customer?->id, 'customer_name' => $customer?->name ?? '', 'lat' => $lat, 'lng' => $lng,
                'accuracy_m' => isset($v['accuracyM']) ? (int) $v['accuracyM'] : null, 'outcome' => $outcome, 'note' => trim((string) ($v['note'] ?? '')),
                'device_id' => $deviceId, 'occurred_at' => (int) ($v['createdAt'] ?? Time::nowMs()),
            ]);
            // the first good GPS fix at a shop becomes its pin on the map
            if ($customer && $customer->lat === null && $lat !== null && $lng !== null && (int) ($v['accuracyM'] ?? 9999) <= 100) {
                $customer->update(['lat' => $lat, 'lng' => $lng]);
            }

            return $visit;
        });
    }

    public function visits(User $actor, ?string $delegateId, int $from, int $to)
    {
        $uid = $delegateId ?? $actor->id;
        $this->canSee($actor, $uid);

        return Visit::where('user_id', $uid)->whereBetween('occurred_at', [$from, $to])->orderByDesc('occurred_at')->limit(500)->get();
    }

    /* ───────────────────────── live location ───────────────────────── */

    /** How many days of location points are kept. */
    public const LOCATION_DAYS = 60;

    /**
     * Points from a delegate's phone while they are signed in (sent in batches; points recorded with no signal arrive
     * later). Impossible points — bad coordinates, the 0,0 a phone reports with no fix, older than a week, from the
     * future — are skipped, and a point already stored is not stored twice.
     *
     * @param array<int, mixed> $points [{lat, lng, accuracyM?, at}]
     */
    public function recordLocations(User $actor, array $points, ?string $deviceId = null): int
    {
        $this->need($actor, 'delegate.visit');
        if (! self::isDelegate($actor)) {
            throw new AppException('not_a_delegate', [], 403);
        }
        $now = Time::nowMs();
        $rows = [];
        foreach (array_slice($points, 0, 500) as $p) {
            if (! is_array($p) || ! is_numeric($p['lat'] ?? null) || ! is_numeric($p['lng'] ?? null) || ! is_numeric($p['at'] ?? null)) {
                continue;
            }
            [$lat, $lng, $at] = [(float) $p['lat'], (float) $p['lng'], (int) $p['at']];
            if (abs($lat) > 90 || abs($lng) > 180 || ($lat === 0.0 && $lng === 0.0) || $at < $now - 7 * 86_400_000 || $at > $now + 300_000) {
                continue;
            }
            $rows[$at] = [
                'user_id' => $actor->id, 'device_id' => $deviceId, 'lat' => round($lat, 7), 'lng' => round($lng, 7),
                'accuracy_m' => is_numeric($p['accuracyM'] ?? null) ? max(0, min(100_000, (int) $p['accuracyM'])) : null,
                'recorded_at' => $at, 'created_at' => now(),
            ];
        }
        if (! $rows) {
            return 0;
        }
        $saved = DB::table('delegate_locations')->insertOrIgnore(array_values($rows));
        // the table stays small: this delegate's points older than LOCATION_DAYS go
        DelegateLocation::where('user_id', $actor->id)->where('recorded_at', '<', $now - self::LOCATION_DAYS * 86_400_000)->delete();

        return $saved;
    }

    /** @return array{lat: float, lng: float, accuracyM: ?int, at: int} */
    private static function point(DelegateLocation $p): array
    {
        return ['lat' => $p->lat, 'lng' => $p->lng, 'accuracyM' => $p->accuracy_m, 'at' => $p->recorded_at];
    }

    /** Where the delegate's phone was last seen (null: never). */
    public function lastLocation(string $delegateId): ?array
    {
        $p = DelegateLocation::where('user_id', $delegateId)->orderByDesc('recorded_at')->first();

        return $p ? self::point($p) : null;
    }

    /** A delegate's points on one day (shop timezone), oldest first — the route they took. */
    public function locations(User $actor, string $delegateId, string $day): array
    {
        $this->need($actor, 'delegates.manage');
        $this->delegateOrFail($delegateId);
        [$from, $to] = self::dayRange($day);

        return DelegateLocation::where('user_id', $delegateId)->whereBetween('recorded_at', [$from, $to])->orderBy('recorded_at')
            ->limit(3000)->get()->map(fn (DelegateLocation $p) => self::point($p))->all();
    }

    /* ───────────────────────── daily closing ───────────────────────── */

    /** @return array{0: int, 1: int} the day's start/end (epoch ms) in the shop's timezone */
    private static function dayRange(string $day): array
    {
        $d = Carbon::createFromFormat('Y-m-d', $day, config('app.timezone'));
        if (! $d) {
            throw new AppException('invalid_day');
        }

        return [(int) $d->copy()->startOfDay()->getTimestampMs(), (int) $d->copy()->startOfDay()->addDay()->getTimestampMs() - 1];
    }

    /** What the server knows about a delegate's day (only synced records count — sync before closing). */
    public function figures(User $delegate, string $day): array
    {
        [$from, $to] = self::dayRange($day);
        $sales = Sale::where('user_id', $delegate->id)->where('channel', 'delegate')->where('status', '!=', 'voided')->whereBetween('sold_at', [$from, $to]);
        $saleIds = (clone $sales)->pluck('id');
        $pay = SalePayment::whereIn('sale_id', $saleIds);
        $cashSales = (int) (clone $pay)->whereIn('method', ['cash_iqd', 'cash_usd'])->sum('amount_iqd'); // their value, in IQD
        // dinars and dollars are counted separately: a dollar note is never "expected" as dinars
        $cashSalesIQD = (int) (clone $pay)->where('method', 'cash_iqd')->sum('amount_iqd');
        $cashSalesUSD = round((float) (clone $pay)->where('method', 'cash_usd')->sum('tendered'), 2);
        $col = Collection::where('user_id', $delegate->id)->whereBetween('occurred_at', [$from, $to]);
        $cashCollections = (int) (clone $col)->where('method', 'cash_iqd')->sum('amount_iqd');
        $collectionsUSD = round((float) (clone $col)->where('method', 'cash_usd')->sum('tendered'), 2);
        $cashRefunds = (int) SaleReturn::where('user_id', $delegate->id)->where('refund_method', 'cash_iqd')->whereBetween('occurred_at', [$from, $to])->sum('refund_iqd');

        return [
            'day' => $day,
            'salesCount' => (clone $sales)->count(),
            'salesIQD' => (int) (clone $sales)->sum('total_iqd'),
            'cashSalesIQD' => $cashSales,
            'creditSalesIQD' => (int) (clone $sales)->sum('due_iqd'),
            'collectionsIQD' => (int) (clone $col)->sum('amount_iqd'),
            'cashRefundsIQD' => $cashRefunds,
            'expectedCashBeforeExpensesIQD' => $cashSalesIQD + $cashCollections - $cashRefunds,
            'cashSalesUSD' => $cashSalesUSD,
            'collectionsUSD' => $collectionsUSD,
            'expectedCashUSD' => round($cashSalesUSD + $collectionsUSD, 2),
            'visits' => Visit::where('user_id', $delegate->id)->whereBetween('occurred_at', [$from, $to])->count(),
            // bottles sold that day (delegates sell the shop's stock; the name is from when they carried a van)
            'vanUnits' => (int) SaleItem::whereIn('sale_id', $saleIds)->sum('qty'),
        ];
    }

    /** @param array<string, mixed> $in {id?, day?, countedCashIQD, countedCashUSD?, expensesIQD?, note?, createdAt?} — expenses are paid in dinars */
    public function submitClosing(User $actor, array $in): DelegateClosing
    {
        $this->need($actor, 'delegate.close');
        $day = (string) ($in['day'] ?? Time::at(Time::nowMs())->format('Y-m-d'));
        $f = $this->figures($actor, $day);
        $expenses = max(0, (int) ($in['expensesIQD'] ?? 0));
        $counted = max(0, (int) ($in['countedCashIQD'] ?? 0));
        $expected = $f['expectedCashBeforeExpensesIQD'] - $expenses;
        $countedUSD = max(0, round((float) ($in['countedCashUSD'] ?? 0), 2));

        return DB::transaction(function () use ($actor, $in, $day, $f, $expenses, $counted, $expected, $countedUSD) {
            $existing = DelegateClosing::where('user_id', $actor->id)->where('day', $day)->lockForUpdate()->first();
            if ($existing?->status === 'approved') {
                throw new AppException('closing_already_approved');
            }
            $attrs = [
                'user_name' => $actor->name, 'sales_count' => $f['salesCount'], 'sales_iqd' => $f['salesIQD'], 'cash_sales_iqd' => $f['cashSalesIQD'],
                'credit_sales_iqd' => $f['creditSalesIQD'], 'collections_iqd' => $f['collectionsIQD'], 'expenses_iqd' => $expenses,
                'expected_cash_iqd' => $expected, 'counted_cash_iqd' => $counted, 'variance_iqd' => $counted - $expected, 'van_units' => $f['vanUnits'],
                'cash_sales_usd' => $f['cashSalesUSD'], 'collections_usd' => $f['collectionsUSD'], 'expected_cash_usd' => $f['expectedCashUSD'],
                'counted_cash_usd' => $countedUSD, 'variance_usd' => round($countedUSD - $f['expectedCashUSD'], 2),
                'visits' => $f['visits'], 'note' => trim((string) ($in['note'] ?? '')), 'status' => 'submitted', 'reviewed_by' => null, 'reviewed_at' => null,
                'review_note' => '', 'occurred_at' => (int) ($in['createdAt'] ?? Time::nowMs()),
            ];
            $c = $existing ? tap($existing)->update($attrs) : DelegateClosing::create($attrs + ['id' => $in['id'] ?? (string) Str::uuid7(), 'user_id' => $actor->id, 'day' => $day]);
            $this->audit->log($actor, 'delegate.closing_submit', 'delegate_closing', $c->id, ['day' => $day, 'expected' => $expected, 'counted' => $counted, 'expectedUSD' => $f['expectedCashUSD'], 'countedUSD' => $countedUSD]);

            return $c->fresh();
        });
    }

    /**
     * Cash the delegates took (cash sales and cash debt collections, less cash refunds) that the shop has not yet
     * accepted. A day is handed over when its closing is approved; anything a delegate took on that day after the
     * approval is still with them. Dinars and dollars are kept apart, as in the closing.
     *
     * @param  string[]|null  $only  delegate ids (null: every active delegate)
     * @return array<string, array{cashIQD: int, cashUSD: float, days: array<string, array{cashIQD: int, cashUSD: float}>}>
     */
    public function cashHeld(?array $only = null): array
    {
        $ids = $only ?? User::with('role')->where('active', true)->get()->filter(fn (User $u) => self::isDelegate($u))->pluck('id')->all();
        if (! $ids) {
            return [];
        }
        $closings = DelegateClosing::whereIn('user_id', $ids)->get(['user_id', 'day', 'status', 'expenses_iqd', 'reviewed_at'])->groupBy('user_id')
            ->map(fn ($c) => $c->keyBy('day'));
        $held = [];
        $add = function (string $user, int $at, int $iqd, float $usd) use (&$held, $closings) {
            $day = Time::at($at)->format('Y-m-d');
            $c = $closings[$user][$day] ?? null;
            if ($c && $c->status === 'approved' && $at <= (int) $c->reviewed_at) {
                return; // handed over
            }
            $held[$user]['days'][$day]['cashIQD'] = ($held[$user]['days'][$day]['cashIQD'] ?? 0) + $iqd;
            $held[$user]['days'][$day]['cashUSD'] = round(($held[$user]['days'][$day]['cashUSD'] ?? 0) + $usd, 2);
        };

        $payments = DB::table('sale_payments')->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.channel', 'delegate')->where('sales.status', '!=', 'voided')->whereIn('sales.user_id', $ids)
            ->whereIn('sale_payments.method', ['cash_iqd', 'cash_usd'])
            ->select('sales.user_id', 'sales.sold_at', 'sale_payments.method', 'sale_payments.amount_iqd', 'sale_payments.tendered');
        foreach ($payments->cursor() as $p) {
            $add($p->user_id, (int) $p->sold_at, $p->method === 'cash_iqd' ? (int) $p->amount_iqd : 0, $p->method === 'cash_usd' ? (float) $p->tendered : 0.0);
        }
        foreach (DB::table('collections')->whereIn('user_id', $ids)->whereIn('method', ['cash_iqd', 'cash_usd'])->select('user_id', 'occurred_at', 'method', 'amount_iqd', 'tendered')->cursor() as $c) {
            $add($c->user_id, (int) $c->occurred_at, $c->method === 'cash_iqd' ? (int) $c->amount_iqd : 0, $c->method === 'cash_usd' ? (float) $c->tendered : 0.0);
        }
        foreach (DB::table('returns')->whereIn('user_id', $ids)->where('refund_method', 'cash_iqd')->select('user_id', 'occurred_at', 'refund_iqd')->cursor() as $r) {
            $add($r->user_id, (int) $r->occurred_at, -(int) $r->refund_iqd, 0.0);
        }
        // a closing sent but not yet approved: the road expenses it lists were paid out of that cash
        foreach ($closings as $user => $days) {
            foreach ($days as $day => $c) {
                if ($c->status === 'submitted' && (int) $c->expenses_iqd > 0 && isset($held[$user]['days'][$day])) {
                    $held[$user]['days'][$day]['cashIQD'] -= (int) $c->expenses_iqd;
                }
            }
        }

        // part of it already handed over (part payments not settled by a "Receive all" yet) is no longer with him
        $paid = DelegatePayment::open(array_keys($held))->get()->groupBy('user_id');
        $rate = (int) app(SettingsService::class)->get()['currency']['rate'];
        foreach ($held as $user => &$h) {
            $h['days'] = array_filter($h['days'], fn ($d) => $d['cashIQD'] !== 0 || $d['cashUSD'] != 0);
            ksort($h['days']);
            $iqd = (int) array_sum(array_column($h['days'], 'cashIQD'));
            $usd = round(array_sum(array_column($h['days'], 'cashUSD')), 2);
            $h['paidIQD'] = (int) ($paid[$user] ?? collect())->sum('amount_iqd');
            $h['paidUSD'] = round((float) ($paid[$user] ?? collect())->sum('amount_usd'), 2);
            $iqd -= $h['paidIQD'];
            $usd = round($usd - $h['paidUSD'], 2);
            // paid in the other currency than he took it in: the difference moves across at today's rate
            if ($iqd < 0 && $rate > 0) {
                $usd = round($usd + $iqd / $rate, 2);
                $iqd = 0;
            }
            if ($usd < 0 && $rate > 0) {
                $iqd += (int) round($usd * $rate);
                $usd = 0.0;
            }
            $h['cashIQD'] = max(0, $iqd);
            $h['cashUSD'] = max(0.0, $usd);
        }
        unset($h);

        return array_filter($held, fn ($h) => $h['days']);
    }

    /**
     * The shop received a delegate's cash: every day still open is handed over. A closing the delegate sent is
     * approved; a day they never closed gets a closing written from the figures (counted = expected); a day closed
     * earlier that has taken more cash since is approved again as of now.
     *
     * @return array{days: string[], cashIQD: int, cashUSD: float}
     */
    public function receiveCash(User $actor, string $delegateId, string $note = ''): array
    {
        $this->need($actor, 'delegates.manage');
        $delegate = $this->delegateOrFail($delegateId);
        $held = $this->cashHeld([$delegate->id])[$delegate->id] ?? ['days' => [], 'cashIQD' => 0, 'cashUSD' => 0.0];
        $now = Time::nowMs();
        // bills of his the shop has not counted yet (a bill left wholly on debt brings no cash, but is received too)
        $uncounted = Sale::where('user_id', $delegate->id)->where('channel', 'delegate')->where('status', '!=', 'voided')->whereNull('counted_at')->where('sold_at', '<=', $now);
        if (! $held['days'] && ! (clone $uncounted)->exists()) {
            throw new AppException('nothing_to_receive', [], 422);
        }
        $bills = (clone $uncounted)->get(['total_iqd', 'currency', 'exchange_rate']);
        DB::transaction(function () use ($actor, $delegate, $held, $now, $note, $uncounted, $bills) {
            // his bills join the shop's sales today, the day the money was received
            (clone $uncounted)->update(['counted_at' => $now]);
            // and every part payment before this is settled: everything is in now
            DelegatePayment::open([$delegate->id])->update(['settled_at' => $now]);
            $previous = []; // what each closing was before, so "Undo last receive" can put it back
            foreach (array_keys($held['days']) as $day) {
                $day = (string) $day;
                $c = DelegateClosing::where('user_id', $delegate->id)->where('day', $day)->lockForUpdate()->first();
                $review = ['status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => $now, 'review_note' => trim($note)];
                if ($c) {
                    $previous[$c->id] = ['status' => $c->status, 'reviewedBy' => $c->reviewed_by, 'reviewedAt' => $c->reviewed_at, 'note' => $c->review_note];
                    $c->update($review);

                    continue;
                }
                $f = $this->figures($delegate, $day);
                $expected = $f['expectedCashBeforeExpensesIQD'];
                DelegateClosing::create($review + [
                    'id' => (string) Str::uuid7(), 'user_id' => $delegate->id, 'user_name' => $delegate->name, 'day' => $day,
                    'sales_count' => $f['salesCount'], 'sales_iqd' => $f['salesIQD'], 'cash_sales_iqd' => $f['cashSalesIQD'],
                    'credit_sales_iqd' => $f['creditSalesIQD'], 'collections_iqd' => $f['collectionsIQD'], 'expenses_iqd' => 0,
                    'expected_cash_iqd' => $expected, 'counted_cash_iqd' => $expected, 'variance_iqd' => 0, 'van_units' => $f['vanUnits'],
                    'cash_sales_usd' => $f['cashSalesUSD'], 'collections_usd' => $f['collectionsUSD'], 'expected_cash_usd' => $f['expectedCashUSD'],
                    'counted_cash_usd' => $f['expectedCashUSD'], 'variance_usd' => 0, 'visits' => $f['visits'],
                    'note' => 'Received by '.$actor->name, 'occurred_at' => $now,
                ]);
            }
            $this->audit->log($actor, 'delegate.cash_received', 'user', $delegate->id,
                ['delegate' => $delegate->name, 'days' => array_keys($held['days']), 'cashIQD' => $held['cashIQD'], 'cashUSD' => $held['cashUSD'], 'bills' => $bills->count(), 'previous' => $previous], null, $now);
        });

        return ['days' => array_map('strval', array_keys($held['days'])), 'cashIQD' => $held['cashIQD'], 'cashUSD' => $held['cashUSD'],
            // the bills that now count in the shop's sales, in the currency they were made in
            'bills' => $bills->count(), 'sold' => self::inCurrency($bills)];
    }

    /**
     * Part of a delegate's money, handed over before the rest: dollars, dinars or both. His oldest bills not received
     * yet join the shop's sales today, in order, as far as this money — plus any credit left from earlier part
     * payments — covers the cash taken on them (a bill left wholly on debt takes no cash, so it joins when its turn
     * comes). What is left over stays as credit for his next bills. A later "Receive all" settles it all.
     *
     * @return array{bills: int, sold: array{usd: float, iqd: int}, paidIQD: int, paidUSD: float, creditIQD: int}
     */
    public function receivePart(User $actor, string $delegateId, int $iqd, float $usd, string $note = ''): array
    {
        $this->need($actor, 'delegates.manage');
        $delegate = $this->delegateOrFail($delegateId);
        $iqd = max(0, $iqd);
        $usd = round(max(0.0, $usd), 2);
        if ($iqd === 0 && $usd <= 0) {
            throw new AppException('invalid_amount');
        }
        $rate = (int) app(SettingsService::class)->get()['currency']['rate'];
        $value = $iqd + (int) round($usd * $rate);
        $now = Time::nowMs();

        return DB::transaction(function () use ($actor, $delegate, $iqd, $usd, $rate, $value, $now, $note) {
            $open = DelegatePayment::open([$delegate->id])->lockForUpdate()->get();
            $available = (int) $open->sum('value_iqd') - (int) $open->sum('covered_iqd') + $value;
            $bills = Sale::where('user_id', $delegate->id)->where('channel', 'delegate')->where('status', '!=', 'voided')
                ->whereNull('counted_at')->where('sold_at', '<=', $now)->orderBy('sold_at')->orderBy('id')
                ->get(['id', 'total_iqd', 'paid_iqd', 'change_iqd', 'currency', 'exchange_rate']);
            $covered = 0;
            $counted = collect();
            foreach ($bills as $b) {
                $cash = max(0, (int) $b->paid_iqd - (int) $b->change_iqd);
                if ($covered + $cash > $available) {
                    break; // oldest first: a bill the money does not reach waits, and so do the ones after it
                }
                $covered += $cash;
                $counted->push($b);
            }
            if ($counted->isNotEmpty()) {
                Sale::whereIn('id', $counted->pluck('id'))->update(['counted_at' => $now]);
            }
            $p = DelegatePayment::create([
                'user_id' => $delegate->id, 'amount_iqd' => $iqd, 'amount_usd' => $usd, 'rate' => $rate, 'value_iqd' => $value,
                'covered_iqd' => $covered, 'received_by' => $actor->id, 'received_by_name' => $actor->name, 'note' => trim($note), 'received_at' => $now,
            ]);
            $sold = self::inCurrency($counted);
            $this->audit->log($actor, 'delegate.cash_part', 'user', $delegate->id,
                ['delegate' => $delegate->name, 'payment' => $p->id, 'cashIQD' => $iqd, 'cashUSD' => $usd, 'bills' => $counted->count(), 'credit' => $available - $covered], null, $now);

            return ['bills' => $counted->count(), 'sold' => $sold, 'paidIQD' => $iqd, 'paidUSD' => $usd, 'creditIQD' => $available - $covered];
        });
    }

    /**
     * The last time the shop took money from this delegate — a part payment, or "Receive all" / an approved closing —
     * or null. `at` is the moment shared by everything that receive changed.
     *
     * @return array{at: int, kind: 'part'|'all', payment: ?DelegatePayment}|null
     */
    public function lastReceive(string $delegateId): ?array
    {
        $closingAt = (int) DelegateClosing::where('user_id', $delegateId)->where('status', 'approved')->max('reviewed_at');
        $payment = DelegatePayment::where('user_id', $delegateId)->orderByDesc('received_at')->first();
        if (! $closingAt && ! $payment) {
            return null;
        }
        if ($payment && $payment->received_at >= $closingAt) {
            return ['at' => (int) $payment->received_at, 'kind' => 'part', 'payment' => $payment];
        }

        return ['at' => $closingAt, 'kind' => 'all', 'payment' => null];
    }

    /**
     * Takes back the last receive from a delegate, as if it had not happened: the bills it brought into the shop's
     * sales are "not received yet" again, and the money is with him again. A part payment is removed. "Receive all"
     * (or approving a closing) puts every closing it touched back as it was — one it wrote is removed — and opens
     * again the part payments it settled. Then the right amount can be received.
     *
     * @return array{at: int, kind: string, bills: int, sold: array{usd: float, iqd: int}}
     */
    public function undoLastReceive(User $actor, string $delegateId): array
    {
        $this->need($actor, 'delegates.manage');
        $delegate = $this->delegateOrFail($delegateId);
        $last = $this->lastReceive($delegate->id) ?? throw new AppException('nothing_to_undo');
        $at = $last['at'];

        return DB::transaction(function () use ($actor, $delegate, $last, $at) {
            $bills = Sale::where('user_id', $delegate->id)->where('channel', 'delegate')->where('counted_at', $at);
            $undone = (clone $bills)->get(['total_iqd', 'currency', 'exchange_rate']);
            (clone $bills)->update(['counted_at' => null]);

            if ($last['kind'] === 'part') {
                $last['payment']->delete();
            } else {
                DelegatePayment::where('user_id', $delegate->id)->where('settled_at', $at)->update(['settled_at' => null]);
                // what each closing was before: kept in the log by "Receive all" (older receives did not keep it)
                $log = DB::table('audit_logs')->where('action', 'delegate.cash_received')->where('entity_id', $delegate->id)
                    ->where('occurred_at', $at)->value('meta');
                $previous = $log ? (json_decode($log, true)['previous'] ?? []) : [];
                foreach (DelegateClosing::where('user_id', $delegate->id)->where('status', 'approved')->where('reviewed_at', $at)->get() as $c) {
                    if (isset($previous[$c->id])) {
                        $p = $previous[$c->id];
                        $c->update(['status' => $p['status'], 'reviewed_by' => $p['reviewedBy'], 'reviewed_at' => $p['reviewedAt'], 'review_note' => (string) $p['note']]);
                    } elseif ((int) $c->occurred_at === $at) {
                        $c->delete(); // written by that receive for a day he never closed
                    } else {
                        $c->update(['status' => 'submitted', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => '']);
                    }
                }
            }
            $sold = self::inCurrency($undone);
            $this->audit->log($actor, 'delegate.receive_undone', 'user', $delegate->id,
                ['delegate' => $delegate->name, 'kind' => $last['kind'], 'receivedAt' => $at, 'bills' => $undone->count(), 'usd' => $sold['usd'], 'iqd' => $sold['iqd']]);

            return ['at' => $at, 'kind' => $last['kind'], 'bills' => $undone->count(), 'sold' => $sold];
        });
    }

    public function closings(User $actor, ?string $status = null, ?string $delegateId = null)
    {
        $all = $actor->can('delegates.manage');
        if (! $all) {
            $this->need($actor, 'delegate.close');
        }

        return DelegateClosing::query()
            ->when(! $all, fn ($q) => $q->where('user_id', $actor->id))
            ->when($all && $delegateId, fn ($q) => $q->where('user_id', $delegateId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('day')->limit(200)->get();
    }

    public function reviewClosing(User $actor, string $id, bool $approve, string $note = ''): DelegateClosing
    {
        $this->need($actor, 'delegates.manage');
        $c = DelegateClosing::find($id) ?? throw AppException::notFound();
        if ($c->status !== 'submitted') {
            throw new AppException('closing_not_pending');
        }
        $now = Time::nowMs();
        $c->update(['status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => $now, 'review_note' => trim($note)]);
        if ($approve) {
            // that day's bills are handed over: they join the shop's sales now
            $day = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $c->day, config('app.timezone'))->startOfDay()->getTimestampMs();
            Sale::where('user_id', $c->user_id)->where('channel', 'delegate')->where('status', '!=', 'voided')->whereNull('counted_at')
                ->whereBetween('sold_at', [$day, min($now, $day + 86_400_000 - 1)])->update(['counted_at' => $now]);
        }
        $this->audit->log($actor, $approve ? 'delegate.closing_approve' : 'delegate.closing_reject', 'delegate_closing', $c->id, ['day' => $c->day, 'delegate' => $c->user_name]);

        return $c;
    }
}
