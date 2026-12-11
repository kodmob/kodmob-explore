<?php

use Illuminate\Database\Migrations\Migration;

/*
 * Mesajlar 2.x'in üye kimliğiyle tabloları (`conversations`, `conversation_members`, `messages`; Site üyeliği'ne
 * takılı). 3.0'da (6.0 aşama 3g4) yazışmalar kişiye geçti: tablolar 2026_12_10_000600'da, eski tablolardan kopyalanarak.
 * Yeni kurulumda bu adım bir şey kurmaz; kurulu sitede eski tablolar 6.0 boyunca salt okunur kalır (üye tablolarıyla
 * birlikte 6.1'de kalkar, K43).
 */
return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
