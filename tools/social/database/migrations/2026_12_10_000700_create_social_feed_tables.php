<?php

use App\Core\Database\Sql;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Sosyal 3.0 (6.0 aşama 3g4b; Kodmob\Social\Posts): kişinin gönderisi (metin + en çok 4 görsel), beğeni, yorum. Takip
 * yok (K8). Beğeni ve yorum sayısı gönderide tutulur (akış tek sorguyla). Hesap silinince gönderileri, yorumları ve
 * beğenileri gider (SocialModule::erasePersonalData sayıları da düzeltir; yabancı anahtar yedek). Moderatörün
 * kaldırdığı gönderi ve yorum `removed` olur (şikâyetin izi kalsın).
 *
 * Sosyal 2.x kuruluysa üye kimliğiyle gönderiler kopyalanır (`member_moves`: üye → kişi). Gönderi ve yorum kimlikleri
 * korunur: kopyalanan şikâyetler (Engelleme ve şikâyet) aynı kaydı gösterir. Taşınmamış üyenin gönderisi, yorumu ve
 * beğenisi kopyalanmaz. Eski tablolar salt okunur kalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_feed_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->text('images')->nullable();
            $table->unsignedInteger('likes')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->index(['status', 'id']);
            $table->index(['user_id', 'id']);
        });

        Schema::create('social_feed_likes', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('social_feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->primary(['post_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('social_feed_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('social_feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
            $table->index(['post_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });

        $this->copyFromMembers();
    }

    public function down(): void
    {
        Schema::dropIfExists('social_feed_comments');
        Schema::dropIfExists('social_feed_likes');
        Schema::dropIfExists('social_feed_posts');
    }

    private function copyFromMembers(): void
    {
        if (! Schema::hasTable('social_posts') || ! Schema::hasTable('member_moves')) {
            return;
        }
        $map = DB::table('member_moves')->pluck('user_id', 'member_id')->map(static fn ($id) => (int) $id)->all();
        $posts = [];
        foreach (DB::table('social_posts')->orderBy('id')->get() as $post) {
            $user = $map[(int) $post->member_id] ?? null;
            if ($user === null) {
                continue;
            }
            $posts[(int) $post->id] = true;
            DB::table('social_feed_posts')->insert([
                'id' => $post->id, 'user_id' => $user, 'body' => $post->body, 'images' => $post->images, 'likes' => 0, 'comments' => 0,
                'status' => $post->status, 'created_at' => $post->created_at, 'updated_at' => $post->updated_at,
            ]);
        }
        if ($posts === []) {
            return;
        }
        foreach (DB::table('social_likes')->orderBy('post_id')->get() as $like) {
            $user = $map[(int) $like->member_id] ?? null;
            if ($user !== null && isset($posts[(int) $like->post_id])) {
                DB::table('social_feed_likes')->insertOrIgnore(['post_id' => $like->post_id, 'user_id' => $user, 'created_at' => $like->created_at]);
            }
        }
        foreach (DB::table('social_comments')->orderBy('id')->get() as $comment) {
            $user = $map[(int) $comment->member_id] ?? null;
            if ($user !== null && isset($posts[(int) $comment->post_id])) {
                DB::table('social_feed_comments')->insert([
                    'id' => $comment->id, 'post_id' => $comment->post_id, 'user_id' => $user, 'body' => $comment->body,
                    'status' => $comment->status, 'created_at' => $comment->created_at,
                ]);
            }
        }
        // Sayılar kopyalananlarla.
        foreach (array_chunk(array_keys($posts), 200) as $ids) {
            $likes = DB::table('social_feed_likes')->whereIn('post_id', $ids)->groupBy('post_id')->selectRaw('post_id, count(*) as n')->pluck('n', 'post_id');
            $comments = DB::table('social_feed_comments')->whereIn('post_id', $ids)->where('status', 'publish')->groupBy('post_id')->selectRaw('post_id, count(*) as n')->pluck('n', 'post_id');
            foreach ($ids as $id) {
                DB::table('social_feed_posts')->where('id', $id)->update(['likes' => (int) ($likes[$id] ?? 0), 'comments' => (int) ($comments[$id] ?? 0)]);
            }
        }
        Sql::resetSequence('social_feed_posts');
        Sql::resetSequence('social_feed_comments');
    }
};
