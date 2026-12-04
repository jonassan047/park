<?php

namespace App\Console\Commands;

use App\Services\Notifier as N;
use App\Services\SkillChecks;
use App\Services\Workflow as W;
use App\Support\CaseConfirm;
use App\Support\CaseExp;
use App\Support\CaseKeywords as Keywords;
use App\Support\SkillCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// 今までの案件の必須・尚可を、新しい形（名前だけ＋「エンジニアに確認」）に作り直す（v0.14.0）。
// 本文（raw_text）からは読み直さず、今の欄を元の行とみなす（人が直した欄・AI の結果を壊さないため）。
// --apply が無いときは、DB に書かずに変わる内容だけを出す。公開版の --apply は TEZZO の了承を取ってから
class CaseKeywords extends Command
{
    protected $signature = 'park:case-keywords {--id= : 案件の id（行があっても、この1件を作り直す）} {--apply : 書き換える（付けないときは、変わる内容を出すだけ）}'
        .' {--or : 元の行に“どちらか”があり、列で別々になっている案件だけを1項目にまとめる}'
        .' {--unregistered : スキル登録に該当する項目が無い必須・尚可を「エンジニアに確認」へ移し、該当が有るようになった項目を戻す（募集中・下書きの案件。--id なら状態を問わず）}';
    protected $description = '今までの案件の必須・尚可を、技術マスタの名前だけにして、拾えない文を「エンジニアに確認」へ移す（--apply を付けたときだけ書き換える）';

    public function handle(): int
    {
        if ($this->option('or')) return $this->handleOr();
        if ($this->option('unregistered')) return $this->handleUnregistered();
        $apply = (bool) $this->option('apply');
        $q = DB::table('cases')->orderBy('id');
        if ($this->option('id')) $q->where('id', (int) $this->option('id'));
        else $q->whereNull('required_lines');
        $n = 0; $changed = 0; $newWords = [];
        foreach ($q->get() as $c) {
            $n++;
            $r = W::keywordColumns(['required_skills' => $c->required_skills, 'preferred_skills' => $c->preferred_skills, 'confirm_items' => $c->confirm_items]);
            $v = $r['v'];
            $reqLines = Keywords::cleanAll(Keywords::items($c->required_skills));
            $prefLines = Keywords::cleanAll(Keywords::items($c->preferred_skills));
            $new = [
                'required_skills' => $v['required_skills'], 'preferred_skills' => $v['preferred_skills'], 'confirm_items' => $v['confirm_items'],
                // 行が空の案件は空文字にして、次から対象にしない（null のままだと、毎回対象に入る）
                'required_lines' => $reqLines ? implode("\n", $reqLines) : '', 'preferred_lines' => $prefLines ? implode("\n", $prefLines) : '',
            ];
            $same = $new['required_skills'] === $c->required_skills && $new['preferred_skills'] === $c->preferred_skills && $new['confirm_items'] === $c->confirm_items;
            if (!$same) $changed++;
            $this->line(($c->code ?: '#'.$c->id).' '.$c->title.($same ? '（名前のまま。元の行だけ入れます）' : ''));
            if (!$same) {
                $this->line('  必須　　：'.($c->required_skills ?: '—').' → '.($new['required_skills'] ?: '—'));
                $this->line('  尚可　　：'.($c->preferred_skills ?: '—').' → '.($new['preferred_skills'] ?: '—'));
                $this->line('  エンジニアに確認：'.($c->confirm_items ? str_replace("\n", ' / ', $c->confirm_items) : '—').' → '.($new['confirm_items'] ? str_replace("\n", ' / ', $new['confirm_items']) : '—'));
            }
            if (!$apply) continue;
            // マスタに足すのは、空白の無い英数字1語だけ（文は足さない）
            foreach ($r['new'] as $w) if (SkillCatalog::ensure($w)) $newWords[] = $w;
            DB::table('cases')->where('id', $c->id)->update($new + ['updated_at' => now_str()]);
            N::audit(null, 'case-keywords', (string) ($c->code ?: $c->id));
        }
        $this->info("対象 {$n} 件（変わるもの {$changed} 件）。".($apply ? '書き換えました。' : '書き換えていません（--apply を付けると書き換えます）。'));
        // 管理者へのマスタのお知らせは、まとめて1件
        if ($apply && $newWords) {
            N::toAdmins('案件の読み直しで、新しい技術を技術マスタに追加しました', 'マスタに無い技術がありました：'.implode('、', array_unique($newWords))."\n分類（言語・フレームワーク・DB など）と別名を確かめてください。", '/admin/skills', false);
        }
        return 0;
    }

    // --or（v0.38.2）：元の行（required_lines・preferred_lines）に“どちらか”の書き方があり、列では別々の項目になっている案件を、
    // 1項目（「MySQL または PostgreSQL」）にまとめる。列（required_skills・preferred_skills）だけを変え、マスタには足さない。
    // 必須・尚可は側ごとに見る。中の名前が本当に列から欠けている（手で消された）側だけ、人が直したものとみなして飛ばす。
    // 尚可の側では、必須の列（書き換えの前後）にある名前は欠けていてよい（前の split が、必須にある名前を尚可から外していたため）
    private function handleOr(): int
    {
        $apply = (bool) $this->option('apply');
        $q = DB::table('cases')->orderBy('id');
        if ($this->option('id')) $q->where('id', (int) $this->option('id'));
        $noLines = 0; $targets = [];
        foreach ($q->get() as $c) {
            if ($c->required_lines === null && $c->preferred_lines === null) { $noLines++; continue; }
            $label = ($c->code ?: '-').'（#'.$c->id.'）';
            $new = []; $skippedSides = []; $reqNames = [];
            foreach (['required_skills' => ['required_lines', '必須'], 'preferred_skills' => ['preferred_lines', '尚可']] as $col => [$linesCol, $sideName]) {
                $before = Keywords::items($c->$col);
                $r = $this->mergeOr((string) $c->$linesCol, $before, $col === 'preferred_skills' ? $reqNames : []);
                if ($r === null) { $skippedSides[] = $sideName; $r = $before; } // この側だけ飛ばし、もう片側は書き換える
                $new[$col] = $r === $before ? $c->$col : ($r ? implode('、', $r) : null); // 変わらない側は元のまま
                if ($col === 'required_skills') {
                    // 必須の列の名前（書き換えの前後とも。どちらか項目は中の名前に開く）
                    foreach (array_merge($before, $r) as $it) foreach (Keywords::alternatives($it) as $a) $reqNames[norm_skill($a)] = true;
                }
            }
            if ($skippedSides) $this->line($label.'　手で直されているので飛ばしました（'.implode('・', $skippedSides).'）');
            if ($new['required_skills'] === $c->required_skills && $new['preferred_skills'] === $c->preferred_skills) continue;
            $targets[] = $c->code ?: '#'.$c->id;
            $this->line($label);
            $this->line('  必須：'.($c->required_skills ?: '—').' → '.($new['required_skills'] ?: '—'));
            $this->line('  尚可：'.($c->preferred_skills ?: '—').' → '.($new['preferred_skills'] ?: '—'));
            if (!$apply) continue;
            DB::table('cases')->where('id', $c->id)->update($new + ['updated_at' => now_str()]);
            N::audit(null, 'case-keywords-or', (string) ($c->code ?: $c->id));
        }
        if ($noLines) $this->line("元の行が無いので対象外：{$noLines} 件");
        $this->info('対象 '.count($targets).' 件'.($targets ? '：'.implode('、', $targets) : '').'。'.($apply ? '書き換えました。' : '書き換えていません（--apply を付けると書き換えます）。'));
        return 0;
    }

    // --unregistered（v0.38.3。マッチングのルール M019）：スキル登録に該当する項目が無い必須・尚可の技術を、印つき（［必須］・［尚可］）で「エンジニアに確認」へ移す。
    // 逆に、印つきの行で、今は該当する項目が有る（あとで誰かが「その他」に登録したなど）ものは、印を外して必須・尚可の後ろに戻す。
    // required_skills・preferred_skills・confirm_items だけを書き換える（元の行・業務・技術マスタは変えない）。送ったメールは変えない
    private function handleUnregistered(): int
    {
        $apply = (bool) $this->option('apply');
        $q = DB::table('cases')->orderBy('id');
        if ($this->option('id')) $q->where('id', (int) $this->option('id'));
        else $q->whereIn('status', ['open', 'draft']);
        $idx = SkillChecks::formIndex(); // 索引は最初に1回だけ作る
        $targets = [];
        foreach ($q->get() as $c) {
            $req = Keywords::items($c->required_skills);
            $pref = Keywords::items($c->preferred_skills);
            $sorted = Keywords::sortOut($req, $pref, $idx);
            $newReq = $sorted['req'];
            $newPref = $sorted['pref'];
            // 戻す：印つきの行で、今は該当が有るもの
            $keep = [];
            $back = ['req' => [], 'pref' => []];
            foreach (preg_split('/\R/u', (string) $c->confirm_items) as $ln) {
                $ln = trim($ln);
                if ($ln === '') continue;
                $side = CaseConfirm::side($ln);
                $name = CaseConfirm::plain($ln);
                if ($side !== null && CaseConfirm::hasAltNote($name)) {
                    // どちらか項目に添えた行：項目は欄に残っているので、登録できるようになったら行だけ外す（欄には足さない）
                    if (SkillChecks::registrable(CaseConfirm::baseName($name), $idx)) continue;
                } elseif ($side !== null && SkillChecks::registrable($name, $idx)) { $back[$side][] = $name; continue; }
                $keep[] = $ln;
            }
            foreach ($back['req'] as $n) if (!in_array($n, $newReq, true)) $newReq[] = $n;
            foreach ($back['pref'] as $n) if (!in_array($n, $newPref, true) && !in_array($n, $newReq, true)) $newPref[] = $n;
            $oldConfirm = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $c->confirm_items)), fn ($x) => $x !== ''));
            // 欄から消えたどちらか項目の添え書きの行は外す
            $newConfirm = CaseConfirm::mergeLines(CaseConfirm::prune($keep, array_merge($newReq, $newPref)), $sorted['confirm']);
            // 実際に足す行だけを出す（区切りの違いだけでは「変わる」に数えない。L2）
            $addConfirm = array_values(array_diff($newConfirm, $oldConfirm));
            if ($newReq === $req && $newPref === $pref && $newConfirm === $oldConfirm) continue;
            $new = ['required_skills' => $newReq ? implode('、', $newReq) : null, 'preferred_skills' => $newPref ? implode('、', $newPref) : null,
                'confirm_items' => $newConfirm ? implode("\n", $newConfirm) : null];
            $code = $c->code ?: '-';
            $targets[] = $code;
            $this->line($code.'（#'.$c->id.'）　'.$c->title);
            $this->line('  必須：'.($c->required_skills ?: '—').' → '.($new['required_skills'] ?: '—'));
            $this->line('  尚可：'.($c->preferred_skills ?: '—').' → '.($new['preferred_skills'] ?: '—'));
            if ($addConfirm) $this->line('  エンジニアに確認に足す：'.implode('、', array_map(fn ($x) => CaseConfirm::plain($x), $addConfirm)));
            if ($back['req'] || $back['pref']) $this->line('  必須・尚可に戻す：'.implode('、', array_merge($back['req'], $back['pref'])));
            if (!$newReq && !CaseExp::split($c->required_exp ?? null)) $this->line('  【注意】必須が0項目になり、対象の全員が合格になります');
            elseif (count($newReq) + count(CaseExp::split($c->required_exp ?? null)) === 1) $this->line('  【注意】必須が1項目になり、1つのマッチで合格になります');
            $nSearch = DB::table('case_searches')->where('case_id', $c->id)->count();
            if ($nSearch) $this->line("  保存済みの検索 {$nSearch} 件：［エンジニアを検索］をもう一度押すと並び直ります");
            if (!$apply) continue;
            DB::table('cases')->where('id', $c->id)->update($new + ['updated_at' => now_str()]);
            N::audit(null, 'case-keywords-unregistered', (string) ($c->code ?: $c->id));
        }
        $this->info('対象 '.count($targets).' 件'.($targets ? '：'.implode('、', $targets) : '').'。'.($apply ? '書き換えました。' : '書き換えていません（--apply を付けると書き換えます）。'));
        return 0;
    }

    // 1つの側（必須か尚可）：元の行から拾ったどちらか項目を、列の項目に入れる。
    // $allowed：欠けていてよい名前（norm_skill => true。尚可の側では必須の列の名前）。
    // 同じ側で先のどちらか項目に使った名前も、欠けていてよい（「MySQL / PostgreSQL」と「MySQL / Oracle」）。
    // 元の行で単独の項目として拾われた名前（「MySQL / PostgreSQL等」と別の行の「MySQL」）は、列に残す（新しい split と同じ）。
    // 戻り値：新しい項目の並び（変わらなければ元のまま）。それ以外の名前が列に欠けていれば null（手で消されたので飛ばす）
    private function mergeOr(string $lines, array $items, array $allowed = []): ?array
    {
        $lineList = preg_split('/\R/u', $lines);
        // 単独の項目として拾われた名前（norm_skill => true）
        $singles = [];
        foreach ($lineList as $l) {
            foreach (Keywords::line($l)['skills'] as $s) {
                if (count(Keywords::alternatives($s)) === 1) $singles[norm_skill($s)] = true;
            }
        }
        $used = [];
        foreach ($lineList as $l) {
            foreach (Keywords::line($l)['skills'] as $or) {
                $alts = Keywords::alternatives($or);
                if (count($alts) < 2) continue;
                $keys = array_map('norm_skill', $alts);
                if ($this->hasOrItem($items, $keys)) { foreach ($keys as $k) $used[$k] = true; continue; } // もうまとまっている（順は問わない）
                $pos = [];
                $drop = [];
                foreach ($keys as $k) {
                    $found = null;
                    foreach ($items as $i => $it) if (norm_skill($it) === $k) { $found = $i; break; }
                    if ($found !== null) {
                        $pos[] = $found;
                        if (!isset($singles[$k])) $drop[$found] = true; // 単独でも書かれた名前は消さない
                        continue;
                    }
                    if (isset($allowed[$k]) || isset($used[$k])) continue; // 外したわけがわかる名前
                    return null;
                }
                foreach ($keys as $k) $used[$k] = true;
                if (!$pos) continue; // 中の名前がどれも列に無い（必須などにある）ときは足さない
                // 最初の名前の位置にどちらか項目を入れ、残す名前はその後ろに続ける
                $first = min($pos);
                $next = [];
                foreach ($items as $i => $it) {
                    if ($i === $first) $next[] = $or;
                    if (!isset($drop[$i])) $next[] = $it;
                }
                $items = $next;
            }
        }
        return $items;
    }

    // 列に、中の名前の集まりが同じどちらか項目があるか（「PostgreSQL または MySQL」と「MySQL / PostgreSQL等」は同じ）
    private function hasOrItem(array $items, array $keys): bool
    {
        $want = array_values(array_unique($keys));
        sort($want);
        foreach ($items as $it) {
            $alts = Keywords::alternatives($it);
            if (count($alts) < 2) continue;
            $have = array_values(array_unique(array_map('norm_skill', $alts)));
            sort($have);
            if ($have === $want) return true;
        }
        return false;
    }
}
