<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('disposable-guard.custom.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(
            config('disposable-guard.custom.table', 'disposable_custom_domains'),
            function (Blueprint $table) {
                $table->id();
                $table->string('domain')->unique();
                $table->string('type', 10)->index();
                $table->text('note')->nullable();
                // Whoever added the entry: an admin, a user, or nobody (console).
                $table->nullableMorphs('added_by');
                $table->timestamps();
            }
        );
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists(
            config('disposable-guard.custom.table', 'disposable_custom_domains')
        );
    }
};
