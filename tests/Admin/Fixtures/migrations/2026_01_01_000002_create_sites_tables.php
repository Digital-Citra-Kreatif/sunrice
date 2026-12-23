<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* The tables of the Site fixture and its labels (see the notes table for why they're migrated). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->string('name');
        });
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->string('name');
            $table->string('status')->default('draft');
            $table->boolean('secret')->default(false);
            $table->foreignId('label_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('label_site', function (Blueprint $table) {
            $table->foreignId('site_id');
            $table->foreignId('label_id');
            $table->unsignedInteger('position')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('label_site');
        Schema::dropIfExists('sites');
        Schema::dropIfExists('labels');
    }
};
