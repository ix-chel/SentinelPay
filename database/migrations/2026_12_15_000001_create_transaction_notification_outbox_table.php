<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_notification_outbox', function (Blueprint $table) {
            $table->foreignUuid('transaction_id')->primary()->constrained('transactions');
            $table->timestampTz('available_at');
            $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
        });

        DB::statement('CREATE INDEX transaction_notification_outbox_pending
            ON transaction_notification_outbox (available_at, transaction_id) WHERE published_at IS NULL');
        DB::statement('ALTER TABLE transaction_notification_outbox ENABLE ROW LEVEL SECURITY');
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
                    REVOKE ALL ON transaction_notification_outbox FROM anon;
                END IF;
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
                    REVOKE ALL ON transaction_notification_outbox FROM authenticated;
                END IF;
            END
            $$;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_notification_outbox');
    }
};
