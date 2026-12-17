<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('formforge.database.connection'))->table(config('formforge.database.forms_table', 'formforge_forms'), function (Blueprint $table): void {
            $table->boolean('is_workspace')->default(false);
            $table->string('live_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(config('formforge.database.connection'))->table(config('formforge.database.forms_table', 'formforge_forms'), function (Blueprint $table): void {
            $table->dropColumn(['is_workspace', 'live_version']);
        });
    }
};
