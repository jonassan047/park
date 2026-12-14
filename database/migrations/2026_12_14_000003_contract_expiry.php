<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// v0.61.0 契約満了の登録：プロバイダーから満了の通知が来たとき、受注担当者が満了日・理由を登録する。
// 満了日まで契約は「稼働中」のまま（ダッシュボードは稼働中）、同時に EG 検索には提案できる人として出る
return new class extends Migration {
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $t) {
            $t->date('expire_date')->nullable();        // 満了日（通知された終わりの日）
            $t->text('expire_reason')->nullable();      // 満了の理由
            $t->dateTime('expire_noted_at')->nullable(); // 登録した日時
            $t->unsignedBigInteger('expire_by')->nullable(); // 登録した人
        });
    }

    public function down(): void
    {
        Schema::table('contracts', fn (Blueprint $t) => $t->dropColumn(['expire_date', 'expire_reason', 'expire_noted_at', 'expire_by']));
    }
};
