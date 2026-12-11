<?php

namespace App\Console\Commands;

use App\Services\CaseAi;
use App\Services\CaseParser;
use App\Services\Notifier as N;
use App\Support\CaseConfirm;
use App\Support\CaseKeywords as Keywords;
use App\Support\CaseReqs as Reqs;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// 今までの案件の必須を、①②③に分け直す（v0.50.0。マッチングのルール M026）。
// 元の必須・尚可の文（required_lines・preferred_lines。無ければ本文を規則で読んだもの）と本文から読み直す。
// 書き換えるのは required_skills・preferred_skills・confirm_items・required_lines・preferred_lines・reqs_sorted_at だけ。
// 人が書いた印なしの確認の行は残す。送ったメール（case_mails）・応募の答えは変えない。
// --apply が無いときは、DB に書かずに変わる内容だけを出す。公開版の --apply は TEZZO の了承を取ってから
class CaseReqs extends Command
{
    protected $signature = 'park:case-reqs {--case= : 案件の ID（CA-000008。この1件だけ。分け直し済みでも読み直す）} {--apply : 書き換える（付けないときは、変わる内容を出すだけ）}'
        .' {--include-sent : 提案メールを送った案件も対象にする（案件票の見え方だけが変わる。公開版は TEZZO の了承が要る）}';
    protected $description = '今までの案件の必須を、①②③に分け直す（--apply を付けたときだけ書き換える）';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $q = DB::table('cases')->orderBy('id');
        if ($code = $this->option('case')) $q->where('code', (string) $code);
        else $q->whereNull('reqs_sorted_at')->whereIn('status', ['draft', 'open']);
        $n = 0; $changed = 0; $skipped = 0;
        foreach ($q->get() as $c) {
            $label = ($c->code ?: '#'.$c->id).'　'.$c->title;
            if (!$this->option('include-sent') && CaseAi::sent($c)) {
                $this->line($label.'：提案メールを送っているので飛ばしました（--include-sent で対象になります）');
                $skipped++;
                continue;
            }
            $n++;
            $new = $this->reread($c);
            $same = $new['required_skills'] === $c->required_skills && $new['preferred_skills'] === $c->preferred_skills && $new['confirm_items'] === $c->confirm_items;
            if (!$same) $changed++;
            $now = Reqs::groups($c);
            $after = Reqs::groups((object) ($new + ['required_exp' => $c->required_exp, 'preferred_exp' => $c->preferred_exp]));
            $this->line($label.($same ? '（変わりません。印の日時だけ入れます）' : ''));
            $this->line('  今　　：'.Reqs::summary($now));
            $this->line('  あと　：'.Reqs::summary($after));
            foreach (['r1' => '①', 'r1x' => '①（登録に項目なし）', 'r2' => '②', 'r3' => '③', 'pref' => '尚可', 'prefText' => '尚可（文）'] as $key => $name) {
                if ($after[$key]) $this->line("  {$name}：".implode(' / ', $after[$key]));
            }
            // 書き換えで消えるもの（今あって、あとに無い技術・確認の行）。読み直しで拾えなかった、人が足した技術などがないか、--apply の前に確かめる
            $gone = [];
            foreach (array_merge(skill_items($c->required_skills), skill_items($c->preferred_skills)) as $s) {
                if (!in_array($s, array_merge(skill_items($new['required_skills']), skill_items($new['preferred_skills'])), true)) $gone[] = $s;
            }
            $newPlain = array_map(fn ($l) => CaseConfirm::plain($l), Keywords::lines($new['confirm_items']));
            foreach (Keywords::lines($c->confirm_items) as $l) {
                if (!in_array(CaseConfirm::plain($l), $newPlain, true)) $gone[] = $l;
            }
            if ($gone) $this->line('  消えるもの：'.implode(' / ', $gone));
            if (!$apply) continue;
            DB::table('cases')->where('id', $c->id)->update($new + ['reqs_sorted_at' => now_str(), 'updated_at' => now_str()]);
            N::audit(null, 'case-reqs', (string) ($c->code ?: $c->id));
        }
        $this->info("対象 {$n} 件（変わるもの {$changed} 件、飛ばしたもの {$skipped} 件）。".($apply ? '書き換えました。' : '書き換えていません（--apply を付けると書き換えます）。'));
        return 0;
    }

    // 1件を読み直した結果（書き換える列だけ）。DB には書かない
    private function reread(object $c): array
    {
        $req = Keywords::cleanAll(Keywords::lines($c->required_lines));
        $pref = Keywords::cleanAll(Keywords::lines($c->preferred_lines));
        if (!$req && !$pref) {
            $sec = CaseParser::ruleLines((string) $c->raw_text);
            $req = Keywords::cleanAll($sec['required']);
            $pref = Keywords::cleanAll($sec['preferred']);
        }
        $fin = CaseParser::finishSkills($req, $pref, (string) $c->raw_text, Keywords::lines($c->req3_dropped ?? null), $c);
        $newReq = skill_items($fin['required_skills']);
        $newPref = skill_items($fin['preferred_skills']);
        // 今の確認の行：欄に戻った名前の印つきの行は外し、人が書いた印なしの行は残す（同じ名前の新しい印つきの行に置き換わる）
        $keep = CaseConfirm::prune(Keywords::lines($c->confirm_items), array_merge($newReq, $newPref));
        $lines = CaseConfirm::mergeLines($keep, Keywords::lines($fin['confirm_items']));
        return [
            'required_skills' => $fin['required_skills'] !== '' ? $fin['required_skills'] : null,
            'preferred_skills' => $fin['preferred_skills'] !== '' ? $fin['preferred_skills'] : null,
            'confirm_items' => $lines ? implode("\n", $lines) : null,
            'required_lines' => $fin['required_lines'] !== '' ? $fin['required_lines'] : null,
            'preferred_lines' => $fin['preferred_lines'] !== '' ? $fin['preferred_lines'] : null,
        ];
    }
}
