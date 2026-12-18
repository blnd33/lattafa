<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\Variant;
use App\Services\SaleService;
use Illuminate\Support\Str;
use Tests\ApiTestCase;

/** Field sales: delegates sell the shop's stock (in dollars or dinars, with where), visits, the daily closing — and the older van tools. */
class DelegateTest extends ApiTestCase
{
    /** A delegate account; the session stays as the owner. */
    private function delegate(string $pin = '5151', string $username = 'ahmed', string $name = 'Ahmed'): string
    {
        return $this->makeUser($name, $username, 'delegate', $pin);
    }

    private function asDelegate(string $id, string $pin = '5151'): void
    {
        $res = $this->api('POST', 'auth/pin-login', ['userId' => $id, 'pin' => $pin, 'app' => 'delegate'], [])->assertOk();
        $this->auth = ['Authorization' => 'Bearer '.$res->json('token')];
    }

    /** A sale exactly as the delegate app stores it. */
    private function delegateSale(string $uid, Variant $v, int $qty, int $unit, array $over = []): array
    {
        $total = $unit * $qty;

        return $over + [
            'id' => (string) Str::uuid(), 'number' => 'DL1-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT), 'shiftId' => null, 'userId' => $uid, 'userName' => 'Ahmed',
            'customerId' => null, 'customerName' => '', 'channel' => 'delegate', 'status' => 'completed',
            'items' => [['variantId' => $v->id, 'productId' => $v->product_id, 'name' => $v->product->name, 'brand' => 'Lattafa', 'label' => $v->label, 'sku' => $v->sku, 'barcode' => $v->barcode,
                'qty' => $qty, 'unitPriceIQD' => $unit, 'unitCostIQD' => 0, 'discountPct' => 0, 'discountIQD' => 0, 'lineTotalIQD' => $total, 'returnedQty' => 0]],
            'subtotalIQD' => $total, 'itemDiscountIQD' => 0, 'orderDiscountIQD' => 0, 'orderDiscount' => null, 'giftWrapIQD' => 0, 'taxIQD' => 0, 'roundingIQD' => 0, 'pointsRedeemedIQD' => 0,
            'totalIQD' => $total, 'payments' => [['method' => 'cash_iqd', 'amountIQD' => $total, 'tendered' => $total, 'currency' => 'IQD', 'rate' => 1460, 'reference' => '']],
            'paidIQD' => $total, 'changeIQD' => 0, 'dueIQD' => 0, 'pointsEarned' => 0, 'pointsRedeemed' => 0, 'exchangeRate' => 1460, 'note' => '', 'approvedBy' => null,
            'deviceId' => $this->deviceId, 'createdAt' => (int) (microtime(true) * 1000), 'voidedAt' => null, 'voidReason' => '',
        ];
    }

    private function push(array $items): array
    {
        return $this->api('POST', 'sync/push', ['items' => $items])->assertOk()->json('results');
    }

    public function test_delegates_sign_in_to_the_delegate_app_only(): void
    {
        $this->shop();
        $id = $this->delegate();
        $this->makeUser('Ali', 'alii', 'cashier', '3333');
        $tiles = collect($this->api('GET', 'auth/login-users?app=delegate', [], [])->json('users'))->pluck('name')->all();
        $this->assertSame(['Ahmed'], $tiles);
        $this->api('POST', 'auth/pin-login', ['userId' => $id, 'pin' => '5151'], [])->assertStatus(403)->assertJsonPath('error.code', 'app_not_allowed'); // POS
        $this->asDelegate($id);
        $this->assertContains('delegate.sell', $this->api('GET', 'auth/me')->json('user.permissions'));
    }

    public function test_the_super_admin_binds_a_phone_and_it_gets_a_delegate_code(): void
    {
        $this->shop();
        $phone = (string) Str::uuid();
        $r = $this->withHeaders(['X-Device-Id' => $phone])->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'Owner1234', 'app' => 'delegate', 'deviceName' => "Ahmed's phone"])->assertOk();
        $this->assertSame('DL1', $r->json('device.code'));
    }

    public function test_the_shop_and_its_delegates_share_one_stock(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah'); // 14 in the shop

        // there are no vans to load or unload any more
        $this->api('POST', "delegates/$id/load", ['items' => [['variantId' => $v->id, 'qty' => 5]]])->assertNotFound();
        $this->api('POST', "delegates/$id/unload", ['items' => [['variantId' => $v->id, 'qty' => 5]]])->assertNotFound();
        $this->api('GET', "delegates/$id/van")->assertNotFound();

        // a delegate's sale comes off the shop's count, like a till's — and keeps its own channel
        $this->asDelegate($id);
        $sale = $this->delegateSale($id, $v, 3, $v->wholesale_iqd);
        $r = $this->push([['entity' => 'sale', 'id' => $sale['id'], 'data' => $sale]]);
        $this->assertSame(['ok', []], [$r[0]['status'], $r[0]['flags']]); // wholesale is a valid list price for a delegate
        $this->assertSame([11, 0], [$this->stockOf($v), $this->vanOf($v, $id)]);
        $stored = Sale::find($sale['id']);
        $this->assertSame(['delegate', 'loc-store', 'IQD'], [$stored->channel, $stored->location_id, $stored->currency]);

        // more than the shop holds: still recorded (it was sold out there), flagged for a manager
        $over = $this->delegateSale($id, $v, 15, $v->wholesale_iqd);
        $r = $this->push([['entity' => 'sale', 'id' => $over['id'], 'data' => $over]]);
        $this->assertContains('negative_stock', $r[0]['flags']);
        $this->assertSame(-4, $this->stockOf($v));

        // voiding it puts the bottles back on the shop's count
        $this->asOwner();
        $this->api('POST', "sales/{$over['id']}/void", ['reason' => 'wrong customer'])->assertOk();
        $this->assertSame([11, 0], [$this->stockOf($v), $this->vanOf($v, $id)]);
    }

    public function test_a_delegates_dollar_sales_stay_beside_the_shops_and_receiving_marks_them_paid(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $day = [\App\Support\Time::startOfDayMs(), \App\Support\Time::endOfDayMs()];

        // $49 in cash (71,540 at 1,460), and $24.50 left on a shop's account
        $this->asDelegate($id);
        $noor = $this->customerNamed('Al-Noor Perfumes');
        $cash = $this->delegateSale($id, $v, 2, 35770, ['currency' => 'USD',
            'payments' => [['method' => 'cash_usd', 'amountIQD' => 71540, 'tendered' => 49, 'currency' => 'USD', 'rate' => 1460, 'reference' => '']]]);
        $debt = $this->delegateSale($id, $v, 1, 35770, ['currency' => 'USD', 'customerId' => $noor->id, 'customerName' => $noor->name, 'payments' => [], 'paidIQD' => 0, 'dueIQD' => 35770]);
        $this->push([['entity' => 'sale', 'id' => $cash['id'], 'data' => $cash], ['entity' => 'sale', 'id' => $debt['id'], 'data' => $debt]]);
        $this->assertSame(11, $this->stockOf($v), 'one stock: the shop\'s count went down');

        // in dollars, kept apart: never in the shop's sales, shown beside them on the day he sold them
        $this->asOwner();
        $sum = $this->api('GET', "delegates-summary?from={$day[0]}&to={$day[1]}")->assertOk()->json();
        $row = collect($sum['delegates'])->firstWhere('id', $id);
        $this->assertSame([2, 3], [$row['bills'], $row['units']]);
        $this->assertEquals(['usd' => 73.5, 'iqd' => 0], $row['sold']);
        $this->assertEquals(['bills' => 2, 'usd' => 73.5, 'iqd' => 0], $row['waiting']);
        $this->assertEquals(['bills' => 0, 'usd' => 0, 'iqd' => 0], $row['received']);
        $this->assertEquals([0, 49], [$row['cashIQD'], $row['cashUSD']]);
        $shop = $this->api('GET', 'reports/sales')->json('report');
        $this->assertSame(0, $shop['count']);
        $this->assertEquals(['count' => 2, 'usd' => 73.5, 'iqd' => 0], $shop['delegates']);
        $byDay = $this->api('GET', "reports/table/sales-by-day?from={$day[0]}&to={$day[1]}")->json();
        $this->assertEquals([0, 2, 73.5], [$byDay['totals']['bills'], $byDay['totals']['delegateBills'], $byDay['totals']['delegateUSD']]);
        $this->assertEquals(['count' => 2, 'usd' => 73.5, 'iqd' => 0], $this->api('GET', 'dashboard?period=today')->json('delegateSales'));

        // the money is received: both bills are marked as paid (the debt part too); the shop's figures do not move
        $r = $this->api('POST', "delegates/$id/receive-cash")->assertOk()->json();
        $this->assertSame(2, $r['bills']);
        $this->assertEquals(['usd' => 73.5, 'iqd' => 0], $r['sold']);
        $shop = $this->api('GET', 'reports/sales')->json('report');
        $this->assertSame(0, $shop['count']);
        $this->assertEquals(['count' => 2, 'usd' => 73.5, 'iqd' => 0], $shop['delegates']);
        $row = collect($this->api('GET', "delegates-summary?from={$day[0]}&to={$day[1]}")->json('delegates'))->firstWhere('id', $id);
        $this->assertEquals(['bills' => 2, 'usd' => 73.5, 'iqd' => 0], $row['received']);
        $this->assertEquals(['bills' => 0, 'usd' => 0, 'iqd' => 0], $row['waiting']);
        $this->assertEquals([0, 0], [$row['cashIQD'], $row['cashUSD']]);

        // a delegate cannot read the team's money
        $this->asDelegate($id);
        $this->api('GET', 'delegates-summary')->assertStatus(403);
    }

    public function test_part_of_a_delegates_money_counts_his_oldest_bills_it_covers(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $day = [\App\Support\Time::startOfDayMs(), \App\Support\Time::endOfDayMs()];
        $now = (int) (microtime(true) * 1000);
        // three dollar bills, oldest first: $49 (71,540), $24.50 (35,770), $40 (58,400)
        $bill = fn (int $qty, int $iqd, float $usd, int $ago) => $this->delegateSale($id, $v, $qty, (int) ($iqd / $qty), ['currency' => 'USD', 'createdAt' => $now - $ago,
            'payments' => [['method' => 'cash_usd', 'amountIQD' => $iqd, 'tendered' => $usd, 'currency' => 'USD', 'rate' => 1460, 'reference' => '']]]);
        [$a, $b, $c] = [$bill(2, 71540, 49, 3000), $bill(1, 35770, 24.5, 2000), $bill(1, 58400, 40, 1000)];
        $this->asDelegate($id);
        $this->push(array_map(fn ($x) => ['entity' => 'sale', 'id' => $x['id'], 'data' => $x], [$a, $b, $c]));

        // only a manager takes his money, and it has to be some money
        $this->api('POST', "delegates/$id/receive-part", ['usd' => 100])->assertStatus(403);
        $this->asOwner();
        $this->api('POST', "delegates/$id/receive-part", ['usd' => 0, 'iqd' => 0])->assertStatus(422)->assertJsonPath('error.code', 'invalid_amount');

        // $100 (146,000) covers the two oldest (107,310); the third ($40) waits; 38,690 is kept as credit
        $r = $this->api('POST', "delegates/$id/receive-part", ['usd' => 100])->assertOk()->json();
        $this->assertSame([2, 38690], [$r['bills'], $r['creditIQD']]);
        $this->assertEquals(['usd' => 73.5, 'iqd' => 0], $r['sold']);
        $this->assertNotNull(Sale::find($a['id'])->counted_at);
        $this->assertNotNull(Sale::find($b['id'])->counted_at);
        $this->assertNull(Sale::find($c['id'])->counted_at);
        $this->assertSame(0, $this->api('GET', 'reports/sales')->json('report.count'), 'paid, and still not the shop\'s sales');

        $row = collect($this->api('GET', "delegates-summary?from={$day[0]}&to={$day[1]}")->json('delegates'))->firstWhere('id', $id);
        $this->assertEquals(['bills' => 1, 'usd' => 40, 'iqd' => 0], $row['waiting']);
        $this->assertEquals([0, 13.5], [$row['cashIQD'], $row['cashUSD']], '$113.50 taken, $100 handed over');
        $this->assertEquals([0, 100, 38690], [$row['paidIQD'], $row['paidUSD'], $row['creditIQD']]);
        $this->assertSame(13.5 * 1460, (float) $this->api('GET', 'dashboard?period=today')->json('withDelegates.totalIQD'));

        // $20 more (29,200): with the credit it covers the $40 bill
        $r = $this->api('POST', "delegates/$id/receive-part", ['usd' => 20])->assertOk()->json();
        $this->assertSame([1, 38690 + 29200 - 58400], [$r['bills'], $r['creditIQD']]);
        $this->assertNotNull(Sale::find($c['id'])->counted_at);

        // "Receive all" settles it: nothing left with him, no part payments open
        $this->api('POST', "delegates/$id/receive-cash")->assertOk()->assertJsonPath('bills', 0);
        $row = collect($this->api('GET', "delegates-summary?from={$day[0]}&to={$day[1]}")->json('delegates'))->firstWhere('id', $id);
        $this->assertEquals([0, 0, 0, 0, 0], [$row['cashIQD'], $row['cashUSD'], $row['paidIQD'], $row['paidUSD'], $row['creditIQD']]);
        $this->assertEquals(['bills' => 3, 'usd' => 113.5, 'iqd' => 0], $row['received']);
        $this->assertSame(2, \App\Models\DelegatePayment::whereNotNull('settled_at')->count());
    }

    public function test_the_last_receive_can_be_undone(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $now = (int) (microtime(true) * 1000);
        $this->asDelegate($id);
        $old = $this->delegateSale($id, $v, 1, $v->wholesale_iqd, ['createdAt' => $now - 86_400_000]); // yesterday: never closed
        $new = $this->delegateSale($id, $v, 1, $v->wholesale_iqd);
        $this->push([['entity' => 'sale', 'id' => $old['id'], 'data' => $old], ['entity' => 'sale', 'id' => $new['id'], 'data' => $new]]);
        // today he sent his closing; yesterday he did not
        $this->api('POST', 'delegate-closings', ['countedCashIQD' => $v->wholesale_iqd, 'expensesIQD' => 0])->assertCreated();

        $this->asOwner();
        $this->api('POST', "delegates/$id/undo-receive")->assertStatus(422)->assertJsonPath('error.code', 'nothing_to_undo');
        $waiting = fn () => collect($this->api('GET', 'delegates-summary?from=0&to='.($now + 86_400_000))->json('delegates'))->firstWhere('id', $id)['waiting']['bills'];
        $this->api('POST', "delegates/$id/receive-cash")->assertOk()->assertJsonPath('bills', 2);
        $this->assertSame(0, $waiting());
        $this->assertSame(2, \App\Models\DelegateClosing::where('user_id', $id)->where('status', 'approved')->count());

        // a mistake: take it back — his bills are not received again, today's closing is waiting again, yesterday's is gone
        $r = $this->api('POST', "delegates/$id/undo-receive")->assertOk()->json();
        $this->assertSame(['all', 2], [$r['kind'], $r['bills']]);
        $this->assertSame(2, $waiting());
        $this->assertSame(['submitted'], \App\Models\DelegateClosing::where('user_id', $id)->pluck('status')->all());
        $this->assertSame(2 * $v->wholesale_iqd, $this->api('GET', 'dashboard?period=today')->json('withDelegates.totalIQD'), 'the money is with him again');
        $this->assertTrue(\App\Models\AuditLog::where('action', 'delegate.receive_undone')->exists());

        // a part payment can be taken back too
        $this->api('POST', "delegates/$id/receive-part", ['iqd' => $v->wholesale_iqd])->assertOk()->assertJsonPath('bills', 1);
        $this->assertSame(1, $waiting());
        $this->api('POST', "delegates/$id/undo-receive")->assertOk()->assertJsonPath('kind', 'part');
        $this->assertSame(2, $waiting());
        $this->assertSame(0, \App\Models\DelegatePayment::count());
        $this->api('POST', "delegates/$id/undo-receive")->assertStatus(422);

        // only a manager may
        $this->asDelegate($id);
        $this->api('POST', "delegates/$id/undo-receive")->assertStatus(403);
    }

    public function test_a_delegates_old_van_is_merged_into_the_shop_stock(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah'); // 14 in the shop
        $asad = $this->variantOf('Asad');
        $asadShop = $this->stockOf($asad);
        // as an older version left it: 6 Khamrah of his own, and 2 Asad sold beyond what was in his van
        \DB::table('stock')->insert([
            ['variant_id' => $v->id, 'location_id' => 'van:'.$id, 'qty' => 6, 'created_at' => now(), 'updated_at' => now()],
            ['variant_id' => $asad->id, 'location_id' => 'van:'.$id, 'qty' => -2, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $sale = $this->delegateSale($id, $v, 1, $v->wholesale_iqd);
        $this->asDelegate($id);
        $this->push([['entity' => 'sale', 'id' => $sale['id'], 'data' => $sale]]);
        Sale::whereKey($sale['id'])->update(['location_id' => 'van:'.$id]);
        \DB::table('stock')->where('variant_id', $v->id)->where('location_id', 'loc-store')->increment('qty'); // that sale had come off the van

        (require database_path('migrations/2026_12_01_100001_merge_delegate_stock_into_the_shop.php'))->up();

        $this->assertSame([20, 0], [$this->stockOf($v), $this->vanOf($v, $id)], 'his 6 are added to the shop\'s 14');
        $this->assertSame([$asadShop - 2, 0], [$this->stockOf($asad), $this->vanOf($asad, $id)], 'bottles he sold beyond his van leave the shop');
        $this->assertSame('loc-store', Sale::find($sale['id'])->location_id);
        $moves = \App\Models\StockMovement::where('ref_type', 'van_merge')->where('variant_id', $v->id)->orderBy('qty')->get(['location_id', 'type', 'qty', 'balance_after']);
        $this->assertSame([['van:'.$id, 'transfer_out', -6, 0], ['loc-store', 'transfer_in', 6, 20]],
            $moves->map(fn ($m) => [$m->location_id, $m->type, (int) $m->qty, (int) $m->balance_after])->all());

        // voiding the old sale now puts its bottle back on the shop's count, not into an empty van
        $this->asOwner();
        $this->api('POST', "sales/{$sale['id']}/void", ['reason' => 'test'])->assertOk();
        $this->assertSame([21, 0], [$this->stockOf($v), $this->vanOf($v, $id)]);
    }

    public function test_only_managers_see_the_team_and_close_requests(): void
    {
        $this->shop();
        $a = $this->delegate();
        $this->asDelegate($a);
        $this->api('GET', 'delegates')->assertStatus(403);
        $this->api('POST', 'stock-requests/'.Str::uuid().'/fulfil')->assertStatus(403);
    }

    public function test_a_delegates_phone_sees_the_shop_stock(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');

        // the phone (which still asks for its "van") and a till see the same number: the shop's
        $this->asDelegate($id);
        $onPhone = collect($this->api('GET', 'sync/pull?stock=van')->assertOk()->json('products'))->firstWhere('id', $v->product_id);
        $this->assertSame(14, collect($onPhone['variants'])->firstWhere('id', $v->id)['stock']);
        $this->asOwner();
        $atTill = collect($this->api('GET', 'sync/pull')->assertOk()->json('products'))->firstWhere('id', $v->product_id);
        $this->assertSame(14, collect($atTill['variants'])->firstWhere('id', $v->id)['stock']);
    }

    public function test_a_dollar_bill_uses_dollar_prices_and_keeps_where_it_was_sold(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $noor = $this->customerNamed('Al-Noor Perfumes');
        $this->asDelegate($id);

        // 36,000 IQD at 1,460 is $24.66 → $24.50 a bottle (35,770): two are $49
        $usd = $this->delegateSale($id, $v, 2, 35770, ['customerId' => $noor->id, 'currency' => 'USD', 'note' => 'Zakho, main market',
            'lat' => 37.1436, 'lng' => 42.6819, 'accuracyM' => 12,
            'payments' => [['method' => 'cash_usd', 'amountIQD' => 71540, 'tendered' => 49, 'currency' => 'USD', 'rate' => 1460, 'reference' => '']]]);
        $r = $this->push([['entity' => 'sale', 'id' => $usd['id'], 'data' => $usd]]);
        $this->assertSame(['ok', []], [$r[0]['status'], $r[0]['flags']]); // a dollar list price is not a price mismatch
        $stored = Sale::find($usd['id']);
        $this->assertSame('USD', $stored->currency);
        $this->assertEqualsWithDelta(37.1436, (float) $stored->lat, 0.00001);
        $this->asOwner();
        $shown = $this->api('GET', "sales/{$usd['id']}")->assertOk()->json('sale');
        $this->assertSame(['USD', 12], [$shown['currency'], $shown['accuracyM']]);
        $this->assertEqualsWithDelta(42.6819, $shown['lng'], 0.00001);

        // a made-up price is flagged; an impossible spot is dropped, the sale is kept
        $this->asDelegate($id);
        $odd = $this->delegateSale($id, $v, 1, 30000, ['lat' => 0, 'lng' => 0]);
        $bad = $this->delegateSale($id, $v, 1, $v->wholesale_iqd, ['lat' => 95.5, 'lng' => 42.6]);
        $r = $this->push([['entity' => 'sale', 'id' => $odd['id'], 'data' => $odd], ['entity' => 'sale', 'id' => $bad['id'], 'data' => $bad]]);
        $this->assertContains('price_mismatch', $r[0]['flags']);
        $this->assertSame([null, null], [Sale::find($odd['id'])->lat, Sale::find($bad['id'])->lat]);
    }

    public function test_a_size_with_its_own_dollar_price_sells_at_exactly_that_price(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $v->update(['wholesale_usd_cents' => 2370]); // the shop's dollar price list: $23.70 to shops
        $plain = $this->variantOf('Asad');
        $this->asDelegate($id);

        // $23.70 × 1,460 = 34,602 a bottle — exact to the cent, not nudged to the nearest half dollar
        $sale = $this->delegateSale($id, $v, 2, 34602, ['currency' => 'USD',
            'payments' => [['method' => 'cash_usd', 'amountIQD' => 69204, 'tendered' => 47.4, 'currency' => 'USD', 'rate' => 1460, 'reference' => '']]]);
        $r = $this->push([['entity' => 'sale', 'id' => $sale['id'], 'data' => $sale]]);
        $this->assertSame(['ok', []], [$r[0]['status'], $r[0]['flags']]);

        // the converted price still works for sizes with no dollar price of their own
        $old = $this->delegateSale($id, $plain, 1, SaleService::usdListPrice($plain->wholesale_iqd, 1460), ['currency' => 'USD']);
        $this->assertSame([], $this->push([['entity' => 'sale', 'id' => $old['id'], 'data' => $old]])[0]['flags']);
    }

    public function test_the_delegate_sales_report_shows_what_where_and_for_how_much(): void
    {
        $this->shop();
        $id = $this->delegate();
        $kh = $this->variantOf('Khamrah');
        $noor = $this->customerNamed('Al-Noor Perfumes');
        $noor->update(['lat' => 36.8669, 'lng' => 42.9503]); // the shop's pin
        $this->cashierWithShift();
        $this->checkout($kh, 1, [['method' => 'cash_iqd', 'tendered' => $kh->retail_iqd]])->assertCreated(); // a till sale: not in this report
        $this->asDelegate($id);

        $usd = $this->delegateSale($id, $kh, 2, 35770, ['customerId' => $noor->id, 'currency' => 'USD', 'lat' => 37.1436, 'lng' => 42.6819, 'accuracyM' => 8,
            'payments' => [['method' => 'cash_usd', 'amountIQD' => 71540, 'tendered' => 49, 'currency' => 'USD', 'rate' => 1460, 'reference' => '']]]);
        $debt = $this->delegateSale($id, $kh, 1, 36000, ['customerId' => $noor->id, 'dueIQD' => 36000, 'paidIQD' => 0, 'createdAt' => (int) (microtime(true) * 1000) - 60_000,
            'payments' => [['method' => 'debt', 'amountIQD' => 36000, 'tendered' => 36000, 'currency' => 'IQD', 'rate' => 1460, 'reference' => '']]]);
        $this->push([['entity' => 'sale', 'id' => $usd['id'], 'data' => $usd], ['entity' => 'sale', 'id' => $debt['id'], 'data' => $debt]]);
        $this->api('GET', 'reports/table/delegate-sales')->assertStatus(403); // delegates don't see each other's sales

        $this->asOwner();
        $t = $this->api('GET', 'reports/table/delegate-sales')->assertOk()->json();
        $this->assertCount(2, $t['rows']);
        [$a, $b] = $t['rows']; // newest first
        $this->assertSame(['Ahmed', 'Al-Noor Perfumes', '37.1436,42.6819', 2, 49, 'USD', 71540, 0], [$a['delegate'], $a['soldTo'], $a['place'], $a['units'], $a['amount'], $a['currency'], $a['amountIQD'], $a['debt']]);
        $this->assertSame(['en' => 'Khamrah'], array_intersect_key($a['sold'][0]['name'], ['en' => 1]));
        $this->assertSame([$kh->label, 2], [$a['sold'][0]['label'], $a['sold'][0]['qty']]);
        // no GPS on the bill: the shop's own pin stands in
        $this->assertSame(['36.8669,42.9503', 36000, 'IQD', 36000], [$b['place'], $b['amount'], $b['currency'], $b['debt']]);
        $this->assertSame([3, 107540, 36000], [$t['totals']['units'], $t['totals']['amountIQD'], $t['totals']['debt']]);
        $this->assertEquals(49, collect($t['summary'])->firstWhere('label', 'rc.usd_received')['value']);
        $this->assertSame('map', collect($t['columns'])->firstWhere('key', 'place')['type']);
    }

    public function test_a_store_cashier_cannot_pass_a_sale_off_as_a_delegate_sale(): void
    {
        $this->shop();
        $cashier = $this->makeUser('Ali', 'alii', 'cashier', '3333');
        $v = $this->variantOf('Khamrah');
        $this->asUser($cashier, '3333');
        $sale = $this->delegateSale($cashier, $v, 1, $v->wholesale_iqd);
        $r = $this->push([['entity' => 'sale', 'id' => $sale['id'], 'data' => $sale]]);
        $this->assertContains('not_a_delegate', $r[0]['flags']);
    }

    public function test_stock_requests_are_created_offline_and_closed_by_a_manager(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Asad');
        $shop = $this->stockOf($v);
        $this->asDelegate($id);
        $req = ['id' => (string) Str::uuid(), 'userId' => $id, 'items' => [['variantId' => $v->id, 'qty' => 6]], 'note' => 'Zakho shops', 'createdAt' => (int) (microtime(true) * 1000)];
        $this->assertSame('ok', $this->push([['entity' => 'stock_request', 'id' => $req['id'], 'data' => $req]])[0]['status']);
        $this->assertSame('ok', $this->push([['entity' => 'stock_request', 'id' => $req['id'], 'data' => $req]])[0]['status']); // retry: same request
        $this->assertCount(1, $this->api('GET', 'stock-requests')->json('requests'));
        $pull = $this->api('GET', 'sync/pull')->json('van');
        $this->assertSame('open', $pull['requests'][0]['status']);

        $this->asOwner();
        $this->assertSame(1, collect($this->api('GET', 'delegates')->json('delegates'))->firstWhere('id', $id)['openRequests']);
        $this->api('POST', "stock-requests/{$req['id']}/fulfil")->assertOk()->assertJsonPath('request.status', 'fulfilled');
        $this->assertSame('fulfilled', $this->api('GET', 'stock-requests')->json('requests.0.status'));
        $this->assertSame($shop, $this->stockOf($v), 'one stock: handing bottles over moves nothing');
        $this->api('POST', "stock-requests/{$req['id']}/fulfil")->assertStatus(422)->assertJsonPath('error.code', 'request_closed');
    }

    public function test_visits_record_gps_and_pin_the_shop_on_the_map(): void
    {
        $this->shop();
        $id = $this->delegate();
        $shop = $this->customerNamed('Rose Gift Gallery');
        $this->asDelegate($id);
        $visit = ['id' => (string) Str::uuid(), 'userId' => $id, 'customerId' => $shop->id, 'lat' => 37.1430, 'lng' => 42.6820, 'accuracyM' => 12, 'outcome' => 'no_sale', 'note' => 'owner away', 'createdAt' => (int) (microtime(true) * 1000)];
        $this->assertSame('ok', $this->push([['entity' => 'visit', 'id' => $visit['id'], 'data' => $visit]])[0]['status']);
        $shop->refresh();
        $this->assertEqualsWithDelta(37.143, $shop->lat, 0.0001);
        $this->assertSame('no_sale', $this->api('GET', 'visits')->json('visits.0.outcome'));
        $this->assertEqualsWithDelta(42.682, collect($this->api('GET', 'customers')->json('customers'))->firstWhere('id', $shop->id)['lng'], 0.0001);
    }

    public function test_the_daily_closing_is_computed_by_the_server_and_approved_by_a_manager(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $noor = $this->customerNamed('Al-Noor Perfumes');
        $this->asDelegate($id);

        $cash = $this->delegateSale($id, $v, 2, 36000);                                  // 72,000 cash
        $credit = $this->delegateSale($id, $v, 1, 36000, ['customerId' => $noor->id, 'dueIQD' => 36000, 'paidIQD' => 0,
            'payments' => [['method' => 'debt', 'amountIQD' => 36000, 'tendered' => 36000, 'currency' => 'IQD', 'rate' => 1460, 'reference' => '']]]);
        $col = ['id' => (string) Str::uuid(), 'customerId' => $noor->id, 'amountIQD' => 50000, 'method' => 'cash_iqd', 'shiftId' => null, 'userId' => $id, 'note' => '', 'createdAt' => (int) (microtime(true) * 1000)];
        $this->push([
            ['entity' => 'sale', 'id' => $cash['id'], 'data' => $cash], ['entity' => 'sale', 'id' => $credit['id'], 'data' => $credit],
            ['entity' => 'collection', 'id' => $col['id'], 'data' => $col],
        ]);

        $f = $this->api('GET', 'delegate-closings/figures')->assertOk()->json('figures');
        // vanUnits: bottles sold that day
        $this->assertSame([2, 108000, 72000, 36000, 50000, 122000, 3], [$f['salesCount'], $f['salesIQD'], $f['cashSalesIQD'], $f['creditSalesIQD'], $f['collectionsIQD'], $f['expectedCashBeforeExpensesIQD'], $f['vanUnits']]);

        $closing = ['id' => (string) Str::uuid(), 'userId' => $id, 'countedCashIQD' => 117000, 'expensesIQD' => 5000, 'note' => 'fuel 5,000', 'createdAt' => (int) (microtime(true) * 1000)];
        $this->assertSame('ok', $this->push([['entity' => 'closing', 'id' => $closing['id'], 'data' => $closing]])[0]['status']);
        $c = $this->api('GET', 'delegate-closings')->json('closings.0');
        $this->assertSame([117000, 117000, 0, 'submitted'], [$c['expectedCashIQD'], $c['countedCashIQD'], $c['varianceIQD'], $c['status']]);

        $this->asOwner();
        $this->assertSame(1, collect($this->api('GET', 'delegates')->json('delegates'))->firstWhere('id', $id)['pendingClosings']);
        $this->api('POST', "delegate-closings/{$c['id']}/reject", [])->assertStatus(422); // a reason is required
        $this->api('POST', "delegate-closings/{$c['id']}/approve", ['note' => 'ok'])->assertOk()->assertJsonPath('closing.status', 'approved');

        // an approved day is final
        $this->asDelegate($id);
        $this->api('POST', 'delegate-closings', ['countedCashIQD' => 1])->assertStatus(422)->assertJsonPath('error.code', 'closing_already_approved');
    }

    public function test_dollars_are_sold_collected_and_counted_on_their_own(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $noor = $this->customerNamed('Al-Noor Perfumes');
        $this->asDelegate($id);

        // a dollar bill: 2 × 36,000 = 72,000 rounded to whole dollars at 1,460 → $49 = 71,540 (rounding −460)
        $usd = $this->delegateSale($id, $v, 2, 36000, ['roundingIQD' => -460, 'totalIQD' => 71540, 'paidIQD' => 71540,
            'payments' => [['method' => 'cash_usd', 'amountIQD' => 71540, 'tendered' => 49, 'currency' => 'USD', 'rate' => 1460, 'reference' => '']]]);
        $iqd = $this->delegateSale($id, $v, 1, 36000); // 36,000 in dinars
        $col = ['id' => (string) Str::uuid(), 'customerId' => $noor->id, 'amountIQD' => 146000, 'method' => 'cash_usd', 'tendered' => 100, 'currency' => 'USD', 'rate' => 1460,
            'shiftId' => null, 'userId' => $id, 'note' => '', 'createdAt' => (int) (microtime(true) * 1000)];
        $res = $this->push([
            ['entity' => 'sale', 'id' => $usd['id'], 'data' => $usd], ['entity' => 'sale', 'id' => $iqd['id'], 'data' => $iqd],
            ['entity' => 'collection', 'id' => $col['id'], 'data' => $col],
        ]);
        $this->assertSame([[], []], [$res[0]['flags'] ?? [], $res[1]['flags'] ?? []]); // dollar rounding is not a "total mismatch"

        $stored = \App\Models\Collection::find($col['id']);
        $this->assertSame([146000, 100.0, 'USD', 1460], [$stored->amount_iqd, $stored->tendered, $stored->currency, $stored->rate]);
        $this->assertSame(350000 - 146000, $noor->fresh()->balance_iqd); // balances stay in dinars

        $f = $this->api('GET', 'delegate-closings/figures')->assertOk()->json('figures');
        $this->assertSame(36000, $f['expectedCashBeforeExpensesIQD']); // only the dinar notes
        $this->assertEquals([49, 100, 149], [$f['cashSalesUSD'], $f['collectionsUSD'], $f['expectedCashUSD']]);
        $this->assertSame(107540, $f['cashSalesIQD']); // value of all cash sales, for the report

        $this->api('POST', 'delegate-closings', ['countedCashIQD' => 31000, 'countedCashUSD' => 148.5, 'expensesIQD' => 5000])->assertCreated();
        $c = $this->api('GET', 'delegate-closings')->json('closings.0');
        $this->assertSame([31000, 0], [$c['expectedCashIQD'], $c['varianceIQD']]);
        $this->assertEquals([149, 148.5, -0.5], [$c['expectedCashUSD'], $c['countedCashUSD'], $c['varianceUSD']]);
    }

    public function test_the_pos_can_take_a_debt_payment_in_dollars(): void
    {
        $this->shop();
        $noor = $this->customerNamed('Al-Noor Perfumes');
        $this->api('POST', "customers/{$noor->id}/collect", ['amountIQD' => 73000, 'method' => 'cash_usd'])->assertStatus(422); // how many dollars?
        $res = $this->api('POST', "customers/{$noor->id}/collect", ['amountIQD' => 73000, 'method' => 'cash_usd', 'tenderedUSD' => 50])->assertCreated();
        $this->assertSame(['USD', 50, 1460], [$res->json('collection.currency'), $res->json('collection.tendered'), $res->json('collection.rate')]);
        $this->assertSame(350000 - 73000, $res->json('customer.balanceIQD'));
    }

    public function test_live_location_reaches_the_owner(): void
    {
        $this->shop();
        $id = $this->delegate();
        $now = (int) (microtime(true) * 1000);
        $this->asDelegate($id);
        $res = $this->api('POST', 'delegate-locations', ['points' => [
            ['lat' => 36.8669, 'lng' => 42.9503, 'accuracyM' => 12, 'at' => $now - 600_000],   // Duhok, 10 minutes ago
            ['lat' => 36.8701, 'lng' => 42.9612, 'accuracyM' => 8, 'at' => $now - 60_000],     // a minute ago
            ['lat' => 0, 'lng' => 0, 'at' => $now],                                             // a phone with no fix
            ['lat' => 95, 'lng' => 42.9, 'at' => $now],                                         // impossible
            ['lat' => 36.9, 'lng' => 43.0, 'at' => $now - 30 * 86_400_000],                     // a month old
            'garbage',
        ]])->assertOk();
        $this->assertSame(2, $res->json('saved'));
        // sending the same point again (a retry after a dropped connection) stores nothing new
        $this->api('POST', 'delegate-locations', ['points' => [['lat' => 36.8701, 'lng' => 42.9612, 'at' => $now - 60_000]]])->assertOk()->assertJsonPath('saved', 0);

        $this->asOwner();
        $row = collect($this->api('GET', 'delegates')->json('delegates'))->firstWhere('id', $id);
        $this->assertEquals(['lat' => 36.8701, 'lng' => 42.9612, 'accuracyM' => 8, 'at' => $now - 60_000], $row['lastLocation']);
        $trail = $this->api('GET', "delegates/$id/locations")->assertOk();
        $this->assertSame([42.9503, 42.9612], array_column($trail->json('points'), 'lng'));
        $this->assertEquals(36.8701, $trail->json('last.lat'));
        // only delegates send points; only managers see them
        $this->api('POST', 'delegate-locations', ['points' => [['lat' => 36.8, 'lng' => 42.9, 'at' => $now]]])->assertStatus(403);
        $cashier = $this->makeUser('Ali', 'alii', 'cashier', '3333');
        $this->asUser($cashier, '3333');
        $this->api('GET', "delegates/$id/locations")->assertStatus(403);
    }

    public function test_a_delegate_pull_carries_their_prices_and_the_shop_stock(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Yara');
        $this->asDelegate($id);
        $van = $this->api('GET', 'sync/pull')->assertOk()->json('van');
        $this->assertSame('loc-store', $van['locationId']);
        $this->assertSame($this->stockOf($v), $van['stock'][$v->id]);
        // a store cashier gets no delegate block
        $this->asOwner();
        $cashier = $this->makeUser('Ali', 'alii', 'cashier', '3333');
        $this->asUser($cashier, '3333');
        $this->assertNull($this->api('GET', 'sync/pull')->json('van'));
    }

    public function test_shops_set_up_before_delegates_get_the_delegate_permissions(): void
    {
        $this->shop();
        // built-in roles as an older version created them
        \DB::table('roles')->where('key', 'delegate')->update(['permissions' => json_encode(['customers.view', 'products.view']), 'apps' => json_encode(['delegate'])]);
        \DB::table('roles')->where('key', 'manager')->update(['permissions' => json_encode(['pos.sell', 'reports.view'])]);
        \DB::table('roles')->where('key', 'super_admin')->update(['apps' => json_encode(['pos', 'admin'])]);
        $id = $this->delegate();
        $this->assertSame([], $this->api('GET', 'delegates')->json('delegates'));

        (require database_path('migrations/2026_10_04_100001_upgrade_system_roles_for_delegates.php'))->up();

        $this->assertSame([$id], collect($this->api('GET', 'delegates')->assertOk()->json('delegates'))->pluck('id')->all());
        $manager = json_decode(\DB::table('roles')->where('key', 'manager')->value('permissions'), true);
        $this->assertContains('delegates.manage', $manager);
        $this->assertContains('pos.sell', $manager); // nothing the shop had is taken away
        $this->assertNotContains('delegate.sell', json_decode(\DB::table('roles')->where('key', 'cashier')->value('permissions'), true));
        $this->assertContains('delegate', json_decode(\DB::table('roles')->where('key', 'super_admin')->value('apps'), true));
    }
    // ───────────────────────── their own prices, their own stock ─────────────────────────

    public function test_a_delegate_sets_their_own_price_and_sells_at_it(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');

        $this->asDelegate($id);
        $this->api('PUT', "delegates/$id/prices", ['prices' => [$v->id => 2850]])->assertOk()->assertJsonPath('changed', 1);

        // $28.50 at 1,460 is 41,610 dinars — their own figure, and the server takes it without a quibble
        $sale = $this->delegateSale($id, $v, 2, 41610, ['currency' => 'USD',
            'payments' => [['method' => 'cash_usd', 'amountIQD' => 83220, 'tendered' => 57.0, 'currency' => 'USD', 'rate' => 1460, 'reference' => '']]]);
        $r = $this->push([['entity' => 'sale', 'id' => $sale['id'], 'data' => $sale]]);
        $this->assertSame(['ok', []], [$r[0]['status'], $r[0]['flags']]);
    }

    public function test_one_delegates_price_is_not_a_price_on_another_delegates_bill(): void
    {
        $this->shop();
        $honar = $this->delegate();
        $other = $this->delegate('6262', 'sheraz', 'Sheraz');
        $v = $this->variantOf('Khamrah');

        // Honar prices it at $28.50; Sheraz has no price of their own
        $this->asDelegate($honar);
        $this->api('PUT', "delegates/$honar/prices", ['prices' => [$v->id => 2850]])->assertOk();

        $this->asDelegate($other, '6262');
        $sale = $this->delegateSale($other, $v, 1, 41610, ['currency' => 'USD', 'userName' => 'Sheraz']);
        $r = $this->push([['entity' => 'sale', 'id' => $sale['id'], 'data' => $sale]]);
        $this->assertContains('price_mismatch', $r[0]['flags'], 'a price is one delegate’s, not everyone’s');
    }

    public function test_a_manager_can_correct_a_delegates_price_and_taking_it_away_falls_back_to_the_shop(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $v->update(['wholesale_usd_cents' => 2000]);   // the shop's own dollar list

        $this->api('PUT', "delegates/$id/prices", ['prices' => [$v->id => 2850]])->assertOk();
        $row = collect($this->api('GET', "delegates/$id/prices")->assertOk()->json('items'))->firstWhere('variantId', $v->id);
        $this->assertSame([2850, 2000], [$row['ownCents'], $row['shopCents']], 'their own, and what they fall back to');

        // taken away: the shop's list applies again. The shop has it in stock, so it is still listed — at the
        // shop's figure until they say otherwise, with the shop's count
        $this->api('PUT', "delegates/$id/prices", ['prices' => [$v->id => null]])->assertOk()->assertJsonPath('changed', 1);
        $back = collect($this->api('GET', "delegates/$id/prices")->assertOk()->json('items'))->firstWhere('variantId', $v->id);
        $this->assertSame([null, 2000, $this->stockOf($v)], [$back['ownCents'], $back['shopCents'], $back['qty']]);
    }

    public function test_stock_a_delegates_phone_adds_is_noted_and_not_counted(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $shopHas = $this->stockOf($v);

        // an older delegate app still queues "add to my stock": accepted so it leaves the phone, and not counted
        $this->asDelegate($id);
        $movement = [
            'id' => (string) Str::uuid(), 'variantId' => $v->id, 'qty' => 20, 'type' => 'purchase',
            'userId' => $id, 'note' => 'picked up at the warehouse', 'createdAt' => (int) (microtime(true) * 1000),
        ];
        $this->assertSame('ok', $this->push([['entity' => 'stock_movement', 'id' => $movement['id'], 'data' => $movement]])[0]['status']);

        $this->assertSame([$shopHas, 0], [$this->stockOf($v), $this->vanOf($v, $id)]);
        $this->assertTrue(\App\Models\AuditLog::where('action', 'delegate.stock_ignored')->exists());
    }

    // ───────────────────────── what the owner can see ─────────────────────────

    public function test_the_owner_sees_what_one_delegate_sold_collected_and_is_still_owed(): void
    {
        $this->shop();
        $id = $this->delegate();
        $v = $this->variantOf('Khamrah');
        $noor = $this->customerNamed('Al-Noor Perfumes');

        $this->asDelegate($id);
        // one paid in full, one left half on the slate
        $paid = $this->delegateSale($id, $v, 2, $v->wholesale_iqd, ['customerId' => $noor->id, 'customerName' => $noor->name]);
        $this->push([['entity' => 'sale', 'id' => $paid['id'], 'data' => $paid]]);

        $owed = $v->wholesale_iqd * 2;
        $debt = $this->delegateSale($id, $v, 2, $v->wholesale_iqd, [
            'customerId' => $noor->id, 'customerName' => $noor->name,
            'payments' => [], 'dueIQD' => $owed,
        ]);
        $this->push([['entity' => 'sale', 'id' => $debt['id'], 'data' => $debt]]);

        $this->asOwner();
        $d = $this->api('GET', "delegates/$id/dashboard")->assertOk()->json();

        $this->assertSame(2, $d['salesCount']);
        $this->assertSame(4, $d['units'], 'four bottles sold');
        $this->assertSame($v->wholesale_iqd * 4, $d['soldIQD']);
        $this->assertEquals(['usd' => 0, 'iqd' => $v->wholesale_iqd * 4], $d['sold'], 'dinar bills stay in dinars');
        $this->assertSame($owed, $d['owedIQD'], 'what the shop still owes through him');

        // which shop, and which perfume
        $this->assertSame('Al-Noor Perfumes', $d['shops'][0]['name']);
        $this->assertSame(2, $d['shops'][0]['sales']);
        $this->assertSame(4, $d['moved'][0]['qty']);
    }


}
