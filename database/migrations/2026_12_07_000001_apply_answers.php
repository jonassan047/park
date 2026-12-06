<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 「応募したい」のフォームの答え（v0.40.0）。1回答えるごとに1行足す（上書きしない）。
// 案内メールの行には、送ったときの「必須の確認」の名前（missing_items）と尚可の項目名（pref_items）を持つ（フォームがメールと同じ項目を出すため）。
// 既存の行は書き換えない。データの削除はしない
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apply_answers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('case_id');
            $t->unsignedBigInteger('engineer_id');
            $t->unsignedBigInteger('case_mail_id')->nullable();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->unsignedBigInteger('ses_id')->nullable(); // 答えたときのエンジニアの所属
            $t->string('via', 10); // link（メールのリンク）／app（エンジニアの画面）
            $t->text('answers'); // JSON
            $t->timestamps();
            $t->index(['case_id', 'engineer_id']);
        });
        Schema::table('case_mails', function (Blueprint $t) {
            $t->text('missing_items')->nullable();
            $t->text('pref_items')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_mails', fn (Blueprint $t) => $t->dropColumn(['missing_items', 'pref_items']));
        Schema::dropIfExists('apply_answers');
    }
};
