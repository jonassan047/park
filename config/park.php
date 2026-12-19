<?php

// PARK の版（全画面の足元に出す。Git のタグは全段階の完了後に付ける）
return [
    'version' => 'v0.61.0',
    // 案件を振られた企業に、プロバイダーの金額・元のメールを見せるか（2026-12-09 TEZZO：見せない。既定は false）。
    // false のときは、金額・元のメール・面談の結果の単価・契約のプロバイダーの単価は、受注企業と管理者だけ。振られた企業の初期値は、紹介の依頼で伝えられた単価
    'group_handler_sees_money' => env('PARK_GROUP_HANDLER_SEES_MONEY', false),
    // 見本データ（@park.example）宛てのメールを、代わりに届ける受け皿のアドレス。空にすると、見本宛ては本来のアドレスへ送ろうとする
    'dummy_mailbox' => env('PARK_DUMMY_MAILBOX', 'park@jona.jp'),
    // 案内メールへの返信を受け取る設定（v0.12.0）。host・user・password が全部そろうまでは、受信は何もしない
    'inbound' => [
        'host' => env('PARK_IMAP_HOST'),
        'port' => (int) env('PARK_IMAP_PORT', 993),
        'user' => env('PARK_IMAP_USER'),
        'password' => env('PARK_IMAP_PASSWORD'),
        'mailbox' => env('PARK_IMAP_MAILBOX', 'INBOX'),
        'reply_base' => env('PARK_REPLY_BASE'), // 空なら MAIL_FROM_ADDRESS
        'push_token' => env('PARK_INBOUND_TOKEN', ''), // 手元の PC が .eml を送り込む口（/inbound/push）の合言葉。空なら口は閉じる
    ],
    // 案件の画面の「AI の読み直し」の欄を「（現在工事中）」のタイトル行だけにするか。2026-11-26 に工事中にし、2026-12-02 に戻した（TEZZO）。工事中にするときは true
    'case_ai_wip' => env('PARK_CASE_AI_WIP', false),
];
