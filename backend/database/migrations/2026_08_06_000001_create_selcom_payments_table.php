<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('selcom_payments', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('selcom_order_id')->unique();
            $table->string('transid')->nullable();
            $table->string('reference')->nullable();
            $table->text('payment_gateway_url')->nullable();
            $table->string('payment_status')->default('PENDING');
            $table->string('msisdn')->nullable();
            $table->string('currency')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('selcom_payments');
    }
};
