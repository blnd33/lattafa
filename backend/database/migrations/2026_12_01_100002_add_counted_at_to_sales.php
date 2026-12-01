<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a bill counts in the shop's own sales (the owner's decision, 1 December):
 *
 *  - a shop bill counts when it is sold;
 *  - a delegate's bill counts once the shop has received his money for it — on the day it was received, not the day
 *    he sold it. Until then it is only in the delegate's own figures (in dollars), and `counted_at` is null.
 *
 * Delegate bills already handed over (their day's closing approved after they were sold) count from that approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedBigInteger('counted_at')->nullable()->index(); // epoch ms
        });

        DB::table('sales')->where('channel', '!=', 'delegate')->update(['counted_at' => DB::raw('sold_at')]);

        $closings = DB::table('delegate_closings')->where('status', 'approved')->whereNotNull('reviewed_at')->get(['user_id', 'day', 'reviewed_at'])
            ->keyBy(fn ($c) => $c->user_id.'|'.$c->day);
        foreach (DB::table('sales')->where('channel', 'delegate')->get(['id', 'user_id', 'sold_at']) as $s) {
            $day = \App\Support\Time::at((int) $s->sold_at)->format('Y-m-d'); // the shop's day, as closings use
            $c = $closings[$s->user_id.'|'.$day] ?? null;
            if ($c && (int) $s->sold_at <= (int) $c->reviewed_at) {
                DB::table('sales')->where('id', $s->id)->update(['counted_at' => (int) $c->reviewed_at]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex(['counted_at']);
            $table->dropColumn('counted_at');
        });
    }
};
