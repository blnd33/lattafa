<?php

use App\Services\StockService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One stock for the shop and its delegates (the owner's decision, 1 December): every delegate's own stock is added to
 * the shop's count, and their van locations are emptied. Each size is a pair of movements — out of the van, into the
 * shop — so both histories explain the change. A van below 0 (sold more than was recorded in it) takes those bottles
 * off the shop's count, because they did leave the shop.
 *
 * Old delegate sales are pointed at the shop too, so voiding or returning one puts the bottles back on the shop's
 * count rather than into an empty van.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $now = now();
            $at = (int) round(microtime(true) * 1000);
            $note = 'Delegate stock merged into the shop (one stock)';
            $rows = DB::table('stock')->where('location_id', 'like', 'van:%')->where('qty', '!=', 0)->orderBy('location_id')->orderBy('variant_id')->get();
            foreach ($rows as $r) {
                $qty = (int) $r->qty;
                $ref = (string) Str::uuid7();
                DB::table('stock')->where('variant_id', $r->variant_id)->where('location_id', $r->location_id)->update(['qty' => 0, 'updated_at' => $now]);
                $shop = DB::table('stock')->where('variant_id', $r->variant_id)->where('location_id', StockService::LOCATION)->first();
                $after = (int) ($shop->qty ?? 0) + $qty;
                if ($shop) {
                    DB::table('stock')->where('variant_id', $r->variant_id)->where('location_id', StockService::LOCATION)->update(['qty' => $after, 'updated_at' => $now]);
                } else {
                    DB::table('stock')->insert(['variant_id' => $r->variant_id, 'location_id' => StockService::LOCATION, 'qty' => $after, 'created_at' => $now, 'updated_at' => $now]);
                }
                foreach ([[$r->location_id, 'transfer_out', -$qty, 0], [StockService::LOCATION, 'transfer_in', $qty, $after]] as [$loc, $type, $delta, $balance]) {
                    DB::table('stock_movements')->insert([
                        'id' => (string) Str::uuid7(), 'variant_id' => $r->variant_id, 'location_id' => $loc, 'type' => $type, 'qty' => $delta,
                        'balance_after' => $balance, 'ref_type' => 'van_merge', 'ref_id' => $ref, 'note' => $note, 'user_id' => null,
                        'device_id' => null, 'occurred_at' => $at, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            DB::table('sales')->where('location_id', 'like', 'van:%')->update(['location_id' => StockService::LOCATION]);
        });
    }

    /** The merge cannot be told apart from the shop's own stock afterwards, so there is nothing to undo. */
    public function down(): void {}
};
