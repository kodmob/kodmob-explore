<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Haber kaynakları (Kodmob paketi news): kaynaklar, çekilen haberlerin kaydı (kopya
 * denetimi ve "kaynağın yazılarını sil" için özgün bağlantı → blog yazısı) ve çalışma geçmişi (son 200).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('news_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('url', 500);
            $table->string('type', 10)->default('rss');
            $table->string('category', 80)->default('');
            $table->string('content', 10)->default('full');
            $table->boolean('publish')->default(true);
            $table->boolean('paused')->default(false);
            $table->unsignedSmallInteger('per_run')->default(5);
            $table->text('blacklist')->nullable();
            $table->text('remove')->nullable();
            $table->text('selectors')->nullable();
            $table->dateTime('last_run_at')->nullable();
            $table->string('last_result', 190)->default('');
            $table->timestamps();
        });

        Schema::create('news_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->nullable()->constrained('news_sources')->nullOnDelete();
            $table->string('link', 500);
            $table->string('link_hash', 40)->unique();
            $table->unsignedBigInteger('post_id')->nullable()->index();
            $table->dateTime('created_at');
        });

        Schema::create('news_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->string('source_name', 120)->default('');
            $table->string('trigger', 10)->default('cron');
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->text('reasons')->nullable();
            $table->string('error', 500)->default('');
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('news_runs');
        Schema::dropIfExists('news_items');
        Schema::dropIfExists('news_sources');
    }
};
