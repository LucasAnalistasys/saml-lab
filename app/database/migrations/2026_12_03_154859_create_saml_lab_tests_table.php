<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::connection('oracle')->hasTable('SAML_LAB_TESTS')) {
            return;
        }

        Schema::connection('oracle')->create('SAML_LAB_TESTS', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('oracle')->dropIfExists('SAML_LAB_TESTS');
    }
};