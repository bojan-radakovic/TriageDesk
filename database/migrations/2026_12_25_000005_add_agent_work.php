<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->foreignId('assigned_to')->nullable()->constrained('users');
            $table->timestamp('sla_due_at')->nullable();
            $table->timestamp('sla_breached_at')->nullable();
            $table->timestamp('first_replied_at')->nullable();
        });

        DB::statement("UPDATE tickets SET sla_due_at = created_at + INTERVAL
            CASE priority WHEN 'P1' THEN 1 WHEN 'P3' THEN 24 WHEN 'P4' THEN 72 ELSE 4 END HOUR");

        Schema::table('tickets', function (Blueprint $table): void {
            $table->timestamp('sla_due_at')->nullable(false)->change();
            $table->index(['sla_breached_at', 'sla_due_at']);
        });

        Schema::create('replies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('idempotency_key')->collation('utf8mb4_0900_bin');
            $table->mediumText('body');
            // Null until the mail is sent. replies:send looks for these.
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['ticket_id', 'idempotency_key']);
        });

        Schema::table('ai_calls', fn (Blueprint $table) => $table->index(['team_id', 'created_at']));
    }

    public function down(): void
    {
        // The foreign key on team_id needs an index of its own before this one can go.
        Schema::table('ai_calls', function (Blueprint $table): void {
            $table->index('team_id');
            $table->dropIndex(['team_id', 'created_at']);
        });
        Schema::dropIfExists('replies');
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex(['sla_breached_at', 'sla_due_at']);
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropColumn(['sla_due_at', 'sla_breached_at', 'first_replied_at']);
        });
    }
};
