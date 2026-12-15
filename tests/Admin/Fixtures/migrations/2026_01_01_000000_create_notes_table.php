<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The table of the Note fixture, migrated once with the suite instead of
 * created in a test: MySQL commits the open transaction on CREATE TABLE,
 * which ends the transaction RefreshDatabase wraps each test in, and
 * savepoints (DB::transaction) taken after it no longer exist to roll
 * back to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notes');
    }
};
