<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('webhook_secret');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });

        Schema::create('tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained();
            // Compared byte by byte: the default collation takes "A" and "a" for the same id.
            $table->string('external_message_id')->collation('utf8mb4_0900_bin');
            $table->char('content_hash', 64);
            $table->string('status', 20);
            $table->string('channel', 20);
            $table->string('subject');
            $table->mediumText('body');
            $table->string('customer_email');
            $table->timestamps();

            $table->unique(['team_id', 'external_message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('users');
        Schema::dropIfExists('teams');
    }
};
