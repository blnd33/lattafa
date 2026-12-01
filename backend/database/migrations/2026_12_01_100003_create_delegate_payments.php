<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part of a delegate's money, handed over before the rest (the owner's decision, 1 December).
 *
 * The shop types what it received — dollars, dinars, or both. His oldest bills not received yet are counted in the
 * shop's sales as far as that money (plus any credit left from earlier part payments) covers their cash; `covered_iqd`
 * is how much of this payment went on bills, and the rest stays as credit for his next bills. A later "Receive all"
 * settles every part payment (`settled_at`), and what he still holds is worked out net of them until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delegate_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete(); // the delegate
            $table->unsignedBigInteger('amount_iqd')->default(0);
            $table->decimal('amount_usd', 12, 2)->default(0);
            $table->unsignedInteger('rate');                   // dinars per dollar when it was received
            $table->unsignedBigInteger('value_iqd');           // amount_iqd + amount_usd × rate
            $table->unsignedBigInteger('covered_iqd')->default(0);
            $table->uuid('received_by')->nullable();
            $table->string('received_by_name')->default('');
            $table->text('note')->default('');
            $table->unsignedBigInteger('received_at')->index(); // epoch ms
            $table->unsignedBigInteger('settled_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'settled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delegate_payments');
    }
};
