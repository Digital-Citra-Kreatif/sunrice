<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Users with a string key, migrated once with the suite (see create_notes_table). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('string_key_users', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('email')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('string_key_users');
    }
};
