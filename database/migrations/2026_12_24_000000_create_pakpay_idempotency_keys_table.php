<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create(config('pakpay.idempotency_table','pakpay_idempotency_keys'), function(Blueprint $t){ $t->id(); $t->string('key',64)->unique(); $t->text('value')->nullable(); $t->timestamp('expires_at')->index(); $t->timestamps(); }); }
 public function down(): void { Schema::dropIfExists(config('pakpay.idempotency_table','pakpay_idempotency_keys')); }
};
