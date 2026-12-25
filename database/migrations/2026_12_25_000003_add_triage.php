<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table): void {
            $table->json('categories')->default(new Expression("(JSON_ARRAY('billing', 'bug', 'account', 'feature_request', 'other'))"));
            $table->double('confidence_threshold')->default(0.7);
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->string('category')->nullable();
            $table->char('priority', 2)->nullable();
            $table->string('language', 2)->nullable();
            $table->text('summary')->nullable();
            $table->text('suggested_reply')->nullable();
            $table->double('triage_confidence')->nullable();
            $table->string('needs_human_reason', 30)->nullable();
        });

        Schema::create('ai_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained();
            $table->foreignId('ticket_id')->constrained();
            $table->string('model');
            $table->string('outcome', 20);
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            // Whole numbers: one input token of the cheapest model costs 100 nano-dollars.
            $table->unsignedBigInteger('cost_nano_usd')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_calls');
        Schema::table('tickets', fn (Blueprint $table) => $table->dropColumn([
            'category', 'priority', 'language', 'summary', 'suggested_reply', 'triage_confidence', 'needs_human_reason',
        ]));
        Schema::table('teams', fn (Blueprint $table) => $table->dropColumn(['categories', 'confidence_threshold']));
    }
};
