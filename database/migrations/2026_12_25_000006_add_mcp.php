<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('internal_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('source');
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('mcp_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained();
            $table->foreignId('user_id')->constrained();
            // No foreign key: the log outlives the token.
            $table->unsignedBigInteger('token_id');
            $table->string('token_name');
            $table->string('tool');
            // No foreign key: this is what was asked for, also when there is no such ticket.
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->string('outcome');
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');

            $table->index(['team_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_calls');
        Schema::dropIfExists('internal_notes');
    }
};
