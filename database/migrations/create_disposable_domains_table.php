<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('disposable-guard.stores.database.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(
            config('disposable-guard.stores.database.table', 'disposable_domains'),
            function (Blueprint $table) {
                $table->string('domain')->primary();
            }
        );
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists(
            config('disposable-guard.stores.database.table', 'disposable_domains')
        );
    }
};
