<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// v0.58.0 業務報告：契約ごとに、エンジニアが月次・週次・日次・不定期で上げる。担当者・管理者は読む
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->index();
            $t->unsignedBigInteger('engineer_id');
            $t->string('kind', 20);              // monthly / weekly / daily / adhoc
            $t->date('period_from');
            $t->date('period_to')->nullable();
            $t->text('content');                 // 業務内容
            $t->text('impression')->nullable();  // 感想
            $t->text('trouble')->nullable();     // 困りごと
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_reports');
    }
};
