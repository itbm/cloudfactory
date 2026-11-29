<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The switches and limits of each plan (App\Plans\PlanFeatures). The column has only the
 * features that the plan sets. Each other feature has its default value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->json('features')->nullable();
        });
    }
};
