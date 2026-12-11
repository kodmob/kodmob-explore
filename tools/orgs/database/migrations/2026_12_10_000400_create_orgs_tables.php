<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Kurumlar (Kodmob\Orgs; 6.0 aşama 3g2): kişi (`users`) bir ya da birkaç kuruma rolüyle bağlanır (sahip, yönetici,
 * üye); modüller kurumun kaydını kendi tablolarında `org_id` ile tutar. Davet e-postaya ya da telefona, anahtarın
 * yalnızca özeti saklanır.
 *
 * Site üyeliği paketinin kurumları 6.0.x'te buraya kopyalanıyordu (`member_moves`); 6.1'de kopya ve eski tablolar
 * kalktı (çatının migration'ı).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orgs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 80)->unique();
            $table->string('status', 12)->default('active');
            $table->text('data')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
        });

        Schema::create('org_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('orgs')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 12)->default('member');
            $table->string('title', 80)->default('');
            $table->dateTime('created_at');
            $table->unique(['org_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('org_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('orgs')->cascadeOnDelete();
            $table->string('email', 190)->nullable();
            $table->string('phone', 20)->nullable()->index();
            $table->string('role', 12)->default('member');
            $table->string('title', 80)->default('');
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('invited_by')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('expires_at');
            $table->index(['org_id', 'email']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_invites');
        Schema::dropIfExists('org_members');
        Schema::dropIfExists('orgs');
    }
};
