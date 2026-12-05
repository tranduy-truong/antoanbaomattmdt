<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('payments', 'payos_transfer')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->json('payos_transfer')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn('payos_transfer');
        });
    }
};
