<?php

namespace App\Services;

use App\Support\SkillForm;
use Illuminate\Support\Facades\DB;

// 面談対策の Q&A と、スキルシートの完成度。
// 案件の要件と本人の経験票から作る（外部の AI には渡さない）。文は管理者が画面で直せる。
class Qa
{
    private static function projectsUsing($projects, string $skill): array
    {
        // どちらか項目（「MySQL または PostgreSQL」）は、中のどれかに合う経歴（v0.38.2）
        $keys = array_map('norm_skill', \App\Support\CaseKeywords::alternatives($skill));
        return array_values(array_filter($projects, function ($p) use ($keys) {
            foreach (project_techs($p) as $t) {
                $n = norm_skill($t);
                foreach ($keys as $k) {
                    if ($n === $k || (mb_strlen($k) >= 3 && mb_strlen($n) >= 3 && loose_match($n, $k))) return true;
                }
            }
            return false;
        }));
    }

    private static function projLine($p): string
    {
        return '「'.$p->title.'」（'.($p->period_from ?: '?').'〜'.($p->period_to ?: '現在').'、'.($p->role ?: '担当').($p->team_size ? "、{$p->team_size}名体制" : '').'）';
    }

    public static function generate(int $caseId, int $engineerId, ?string $requestNote = null): array
    {
        $c = DB::table('cases')->find($caseId);
        $e = DB::table('engineers')->find($engineerId);
        if (!$c || !$e) return [];
        $projects = DB::table('engineer_projects')->where('engineer_id', $engineerId)->orderByDesc('period_from')->get()->all();
        $idx = Matcher::skillIndex($engineerId);
        $qa = [];
        $add = function ($category, $q, $hint) use (&$qa) { $qa[] = ['category' => $category, 'q' => $q, 'hint' => $hint]; };

        // まず、案件とスキルの突き合わせ（面談の前に、本人と SES が同じ認識を持つ）
        $fit = Matcher::score($c, $e, $idx);
        $add('確認：案件とスキル', 'この案件で見られるのは、どこですか。', '合う点：'.(implode('、', $fit['reasons']) ?: '—').'。'
            .($fit['missing'] ? '足りない点：'.implode('、', $fit['missing']).'。聞かれたら正直に、近い経験と学んでいることを話す。' : '必須の条件はそろっている。経験を具体的に話せるようにしておく。'));
        // 面談依頼に書かれていた、プロバイダーが確かめたいこと
        foreach (preg_split('/\R/u', (string) $requestNote) as $line) {
            $line = trim(preg_replace('/^[\s　・\-*]+/u', '', $line));
            if ($line !== '') $add('プロバイダーが確かめたいこと', $line, '依頼に書かれていた点。経験票の事実をもとに、具体例（案件名・期間・役割・成果）を1つ用意する。');
        }

        $latest = $projects[0] ?? null;
        $add('自己紹介', '簡単に自己紹介と、これまでのご経歴をお願いします。',
            '1分程度で。経験'.(num_disp($e->years_exp) ?: '?').'年、得意分野、直近の案件の順に話す。'
            .($latest ? '直近は'.self::projLine($latest).'。' : '').($e->strengths ? '強み：'.$e->strengths : ''));
        if ($latest) {
            $add('直近の案件', '直近の案件で、どのような役割・作業を担当しましたか。',
                self::projLine($latest).'。担当工程：'.($latest->phases ?: '（経験票に工程を書いておく）').'。'
                .($latest->achievements ? '成果は数字で：'.$latest->achievements : '成果を数字で1つ言えるようにしておく（件数・時間・割合など）。'));
        }
        foreach (skill_items($c->required_skills) as $r) {
            $s = Matcher::hasSkill($idx, $r);
            $ps = self::projectsUsing($projects, $r);
            if ($s) {
                $add("必須：$r", "$r の経験について、年数と担当した範囲を教えてください。",
                    ($s['years'] ? $s['years'].'。' : '').($ps ? '使った案件：'.implode('、', array_map([self::class, 'projLine'], array_slice($ps, 0, 2))).'。' : '')
                    .'「何を作ったか」「どこまで1人でできるか」「困ったことと解決」を1つずつ。');
            } else {
                $add("必須：{$r}（要準備）", "$r のご経験はありますか。",
                    '経験が無い・浅い場合は、正直に答える。近い技術の経験と、自分で学んでいること（期間・内容）を具体的に言う。盛らない。');
            }
        }
        // v0.52.0 スキル登録に項目が無い①・②・③の文にも質問を作る（M026。取りこぼさない。〔AI〕の印は付けない）
        $g = \App\Support\CaseReqs::groups($c);
        foreach ([['①', $g['r1x']], ['②', $g['r2']], ['③', $g['r3']]] as [$mark, $texts]) {
            foreach ($texts as $t) {
                $add("必須{$mark}：{$t}", "「{$t}」について、ご経験や状況を教えてください。",
                    '案件が必須としている条件。当てはまる経験があれば、案件名・期間・役割・成果を具体的に。当てはまらない・浅いときは、正直に答え、近い経験と学んでいることを言う。盛らない。');
            }
        }
        foreach (skill_items($c->preferred_skills) as $r) {
            if (Matcher::hasSkill($idx, $r)) {
                $ps = self::projectsUsing($projects, $r);
                $add("尚可：$r", "$r はどの程度触っていますか。", '経験した範囲を短く。'.($ps ? self::projLine($ps[0]) : ''));
            }
        }
        $add('進め方', 'チームでの開発で、気をつけていることは何ですか。', '報告・連絡・相談のタイミング、レビュー、ドキュメントなど、具体的な習慣を1つ例に出す。');
        $add('トラブル', 'これまでに困った・失敗した経験と、どう対応したかを教えてください。', '状況 → 自分がしたこと → 結果 → 学んだこと の順で。他人のせいにしない。');
        if (in_array($c->work_style, ['onsite', 'hybrid'])) {
            $add('条件', '勤務地（'.($c->location ?: '現場').'）への通勤や、出社の頻度は問題ありませんか。', '最寄り駅からの時間を事前に調べておく。条件が合わない点は応募前に確認済みのことを伝える。');
        }
        $add('条件', '開始日（'.($c->start_date ? fmt_date($c->start_date) : '相談').'）と、週'.($c->days_per_week ?: 5).'日の稼働は可能ですか。', '可能なら「可能です」とはっきり。難しい場合は、いつからなら可能かを具体的に。');
        $add('意欲', 'この案件に興味を持った理由を教えてください。', '案件の内容（'.mb_substr($c->description ?: $c->title, 0, 40).'…）と、自分の経験・伸ばしたい方向を結びつける。');
        $add('逆質問', '最後に、何か質問はありますか。', '必ず1〜2個用意する。候補：チームの体制と、参画後に最初に担当する作業を教えてください。 / 開発の進め方（レビュー・テスト・使っているツール）を教えてください。 / 今いちばん困っていること・期待されていることは何ですか。 / 評価されるのはどのような働き方ですか。');
        return $qa;
    }

    // 経験票の完成度と、スキルシートを良くするための指摘
    public static function sheetCheck(int $engineerId): array
    {
        $e = DB::table('engineers')->find($engineerId);
        // 業界・PM/PL の行は、技術の数にも年数の数にも入れない
        $skills = DB::table('engineer_skill_checks')->where('engineer_id', $engineerId)->get()->filter(fn ($s) => SkillForm::matchable($s->section))->values();
        $projects = DB::table('engineer_projects')->where('engineer_id', $engineerId)->get();
        $tips = []; $pts = 0;
        if (mb_strlen((string) $e->summary) >= 60) $pts += 15; else $tips[] = '自己PR（60字以上）を書きましょう。得意分野と、どんな現場で力を出せるかを短く。';
        if ($e->strengths) $pts += 5; else $tips[] = '強み（ひとこと）を書きましょう。';
        if ($skills->count() >= 5) $pts += 15; else $tips[] = 'スキルは、経験のある項目に5つ以上チェックを入れましょう。';
        // 年数を選べる項目（JSON で years が true のもの・親・その他）が、全部年数ありなら加点。年数を選べない項目は数えない
        $noYears = $skills->filter(function ($s) {
            $n = SkillForm::byPath($s->section, $s->parent, $s->item);
            return $n && $n['years'] && $s->years_min === null;
        })->count();
        if (!$noYears) $pts += 5; else $tips[] = '年数を選んでいない項目があります（「経験あり」と出ます）。わかる範囲で選びましょう。';
        if ($projects->count() >= 2) $pts += 20; else $tips[] = '経験したプロジェクトを2件以上入れましょう。';
        $noAch = $projects->filter(fn ($p) => !$p->achievements || !preg_match('/\d/', $p->achievements))->count();
        if ($projects->count() && !$noAch) $pts += 15; elseif ($noAch) $tips[] = "成果が数字で書かれていない案件が {$noAch} 件あります（例：処理時間を30%短縮、月200件の問い合わせを削減）。";
        $noPhase = $projects->filter(fn ($p) => !$p->phases)->count();
        if ($projects->count() && !$noPhase) $pts += 10; elseif ($noPhase) $tips[] = "担当工程が空の案件が {$noPhase} 件あります。";
        if ($projects->count() && $projects->every(fn ($p) => mb_strlen((string) $p->description) >= 40)) $pts += 10; elseif ($projects->count()) $tips[] = '案件の作業内容は40字以上で、何を・どこまで担当したかを具体的に。';
        if ($e->desired_price && $e->available_from) $pts += 5; else $tips[] = '希望単価と稼働開始日を入れると、合う案件が届きやすくなります。';
        $tips[] = '事実と違うこと（盛った内容）は書かないでください。面談や配属後のトラブルの元になります。';
        return ['score' => min($pts, 100), 'tips' => $tips];
    }
}
