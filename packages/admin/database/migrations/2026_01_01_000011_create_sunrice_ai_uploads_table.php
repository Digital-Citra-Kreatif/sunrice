<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Upload links an AI agent asks for (request_upload): who may use one, until when, where the files go and which arrived. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sunrice_ai_uploads', function (Blueprint $table): void {
            $table->id();
            $table->char('batch', 40)->unique();
            $table->string('user_id', 64)->index();
            $table->string('token_name', 100)->nullable();
            $table->unsignedBigInteger('folder_id')->nullable();
            $table->boolean('own_folder')->default(false);
            $table->json('media_ids');
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sunrice_ai_uploads');
    }
};
