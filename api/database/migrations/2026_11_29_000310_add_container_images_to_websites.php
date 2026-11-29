<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The digest that a website with a container image of its customer runs
 * (docs/container-images.md). A change of the image changes each website with a job. When
 * the job of a website fails, the website keeps its digest. Null for each other image: the
 * website runs the digest of its image.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->string('image_digest')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('websites', fn (Blueprint $table) => $table->dropColumn('image_digest'));
    }
};
