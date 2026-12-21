<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('reimbursements', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_key')->unique();
            $table->foreignId('household_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('description');
            $table->unsignedInteger('amount_cents');
            $table->string('receipt_mime', 50)->nullable();
            $table->longText('receipt_base64')->nullable();
            $table->date('reimbursed_on')->nullable();
            $table->foreignId('reimbursed_by')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reimbursements');
    }
};
