<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Egy vevő (akár regisztrált user, akár az admin által kézzel felvitt név)
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        // A vevőhöz tartozó összes beírt írásmód; alias_key = normalizált kulcs (egyedi)
        Schema::create('customer_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('alias');
            $table->string('alias_key')->unique();
        });

        // Admin által "nem ugyanaz a személy"-nek jelölt párok (a duplikátum-javaslatokból kimaradnak)
        Schema::create('customer_distinct_pairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_a_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('customer_b_id')->constrained('customers')->cascadeOnDelete();
            $table->unique(['customer_a_id', 'customer_b_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->index('customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->dropIndex(['customer_id']);
            $table->dropColumn('customer_id');
        });
        Schema::dropIfExists('customer_distinct_pairs');
        Schema::dropIfExists('customer_aliases');
        Schema::dropIfExists('customers');
    }
};
