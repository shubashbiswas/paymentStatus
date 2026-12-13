<?php

/**
 * @file plugins/generic/paymentStatus/classes/migration/PaymentStatusInstallMigration.php
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Database migration creating payment_status_proofs for persistent proof-of-payment tracking.
 */

namespace APP\plugins\generic\paymentStatus\classes\migration;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class PaymentStatusInstallMigration extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_status_proofs')) {
            return;
        }

        Schema::create('payment_status_proofs', function (Blueprint $table) {
            $table->bigIncrements('proof_id');
            $table->bigInteger('context_id')->index();
            $table->bigInteger('submission_id')->index();
            $table->bigInteger('queued_payment_id')->index();
            $table->bigInteger('user_id');
            $table->string('payer_name', 255)->nullable();
            $table->string('transaction_ref', 255)->nullable();
            $table->string('payment_date', 32)->nullable();
            $table->string('file_name', 255);
            $table->string('stored_path', 512);
            $table->string('mime_type', 100);
            $table->bigInteger('file_size')->default(0);
            $table->string('status', 32)->default('pending_review')->index();
            $table->text('reviewer_note')->nullable();
            $table->bigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_status_proofs');
    }
}
