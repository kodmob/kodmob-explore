<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Kurumlar (Kodmob\Members\Organizations; docs/uye-paneli-raporu.md): oda, hastane, okul, şirket ekibi. Üye bir ya da
 * birkaç kuruma rolüyle bağlanır (sahip, yönetici, üye); modüller kurumun kaydını kendi tablolarında `org_id` ile tutar.
 * Davet e-postayla, anahtarın yalnızca özeti saklanır; kabul eden üyenin e-postası davetinkiyle aynı olmalı.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_orgs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 80)->unique();
            $table->string('status', 12)->default('active');
            $table->text('data')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
        });

        Schema::create('member_org_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('member_orgs')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->string('role', 12)->default('member');
            $table->string('title', 80)->default('');
            $table->dateTime('created_at');
            $table->unique(['org_id', 'member_id']);
            $table->index('member_id');
        });

        Schema::create('member_org_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('member_orgs')->cascadeOnDelete();
            $table->string('email', 190);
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
        Schema::dropIfExists('member_org_invites');
        Schema::dropIfExists('member_org_members');
        Schema::dropIfExists('member_orgs');
    }
};
