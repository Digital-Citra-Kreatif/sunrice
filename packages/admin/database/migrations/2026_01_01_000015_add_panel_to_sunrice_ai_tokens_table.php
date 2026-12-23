<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Existing tokens are the default panel's. A last column with a fixed default: databases add it without rewriting the table. */
    public function up(): void
    {
        Schema::table('sunrice_ai_tokens', function (Blueprint $table) {
            $table->string('panel', 64)->default('admin');
        });
    }

    /** Without the column a named panel's token would be listed as the default panel's: those tokens go. */
    public function down(): void
    {
        DB::table('sunrice_ai_tokens')->where('panel', '!=', 'admin')->delete();
        Schema::table('sunrice_ai_tokens', function (Blueprint $table) {
            $table->dropColumn('panel');
        });
    }
};
