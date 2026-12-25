<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', fn (Blueprint $table) => $table->bigInteger('daily_budget_nano_usd')->default(1_000_000_000));

        // Spent and reserved together, per day in UTC.
        Schema::create('ai_budgets', function (Blueprint $table): void {
            $table->foreignId('team_id')->constrained();
            $table->date('day');
            $table->bigInteger('used_nano_usd')->default(0);
            $table->primary(['team_id', 'day']);
        });

        // For the command that looks for stuck tickets.
        Schema::table('tickets', fn (Blueprint $table) => $table->index(['status', 'created_at']));
    }

    public function down(): void
    {
        Schema::table('tickets', fn (Blueprint $table) => $table->dropIndex(['status', 'created_at']));
        Schema::dropIfExists('ai_budgets');
        Schema::table('teams', fn (Blueprint $table) => $table->dropColumn('daily_budget_nano_usd'));
    }
};
