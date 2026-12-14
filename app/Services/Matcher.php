<?php

namespace App\Services;

use App\Support\CaseExp;
use Illuminate\Support\Facades\DB;

// マッチング（案件票 × 経験票）。点数と「合う点」「足りない点」を出す。最終判断は人がする。
class Matcher
{
    const WEIGHTS = ['required' => 55, 'preferred' => 15, 'years' => 8, 'price' => 10, 'start' => 6, 'style' => 6];

    // エンジニアのスキル（スキルのチェック＋経験票で使った技術）
    public static function skillIndex(int $engineerId): array
    {
        return self::skillIndexMany([$engineerId])[$engineerId] ?? [];
    }

    // 何人分でも、問い合わせ3回（スキルのチェック・経歴・経歴の索引）で作る。[engineer_id => スキルの索引]
    // 索引の1つは ['name' => 表示名, 'years' => 年数の文か null, 'rank' => 年数の大きさ, 'fromProject' => 経歴だけにあるか]
    // 経歴の月数（months）は次のバージョンの準備で、点数の計算には使わない
    public static function skillIndexMany(array $engineerIds): array
    {
        $out = [];
        foreach (array_unique(array_map('intval', $engineerIds)) as $id) $out[$id] = [];
        foreach (array_chunk(array_keys($out), 500) as $chunk) {
            foreach (SkillChecks::indexMany($chunk) as $eid => $list) $out[$eid] = $list;
            foreach (DB::table('engineer_projects')->whereIn('engineer_id', $chunk)->get(['engineer_id', 'tech', 'os_tools', 'langs', 'dbs']) as $p) {
                foreach (project_techs($p) as $t) {
                    $k = norm_skill($t);
                    if (!isset($out[$p->engineer_id][$k])) $out[$p->engineer_id][$k] = ['name' => $t, 'years' => null, 'fromProject' => true];
                }
            }
            $rows = DB::table('engineer_project_skills as ps')->join('engineer_projects as p', 'p.id', '=', 'ps.project_id')->join('skill_terms as t', 't.id', '=', 'ps.term_id')
                ->whereIn('p.engineer_id', $chunk)->get(['p.engineer_id', 'ps.term_id', 'p.period_from', 'p.period_to', 't.name']);
            $names = [];
            foreach ($rows as $r) $names[$r->engineer_id][(int) $r->term_id] = $r->name;
            foreach (ProjectSkills::statsFromRows($rows) as $eid => $terms) {
                foreach ($terms as $termId => $st) {
                    $k = norm_skill($names[$eid][$termId]);
                    if (isset($out[$eid][$k])) $out[$eid][$k]['months'] = $st['months'];
                }
            }
        }
        return $out;
    }

    public static function hasSkill(array $idx, string $name): ?array
    {
        // どちらか項目（「MySQL または PostgreSQL」）は、中のどれか1つに当たれば当たり。
        // 返すのは当たった中で経験が一番長いもの（同じなら先に書いたもの）（v0.38.2）
        $alts = \App\Support\CaseKeywords::alternatives($name);
        if (count($alts) >= 2) {
            $best = null; $bestLen = -1;
            foreach ($alts as $a) {
                $s = self::hasSkill($idx, $a);
                if (!$s) continue;
                $len = max((int) ($s['months'] ?? 0), max(0, (int) ($s['rank'] ?? -1)) * 12);
                if ($len > $bestLen) { $best = $s; $bestLen = $len; }
            }
            return $best;
        }
        $k = norm_skill($name);
        if (isset($idx[$k])) return $idx[$k];
        foreach ($idx as $key => $s) if (self::sameSkill((string) $key, $k)) return $s;
        // 案件の名前が「運用・保守」のように「・」「/」を含むときは、断片でも探す（経歴側の parse_list と同じ割り方）
        if (preg_match('/[・\/／]/u', $name)) {
            foreach (parse_list($name) as $part) {
                $pk = norm_skill($part);
                if ($pk === $k || $pk === '') continue;
                if (isset($idx[$pk])) return $idx[$pk];
                foreach ($idx as $key => $s) if (self::sameSkill((string) $key, $pk)) return $s;
            }
        }
        return null;
    }

    // 2つのスキル名（norm_skill 済み）が同じ技術か。同じ、または両方3文字以上でゆるく合うとき
    public static function sameSkill(string $a, string $b): bool
    {
        return $a === $b || (mb_strlen($a) >= 3 && mb_strlen($b) >= 3 && loose_match($a, $b));
    }

    // $idx は、まとめて読んだスキルの索引（skillIndexMany）。渡さなければここで読む
    // $exp は、まとめて読んだ業務のチェック（SkillChecks::expMany の1人分。[項目の名前 => true]）。渡さなければここで読む。
    // 案件の必須・尚可の業務は、技術と同じ重みで、必須・尚可の数に入る（業務の指定が無い案件の点数は変わらない）
    public static function score(object $c, object $e, ?array $idx = null, ?array $exp = null): array
    {
        $W = self::WEIGHTS;
        $idx ??= self::skillIndex($e->id);
        $reasons = []; $missing = []; $noCheck = []; $score = 0.0;
        $reqExp = CaseExp::split($c->required_exp ?? null);
        $prefExp = CaseExp::split($c->preferred_exp ?? null);
        if ($reqExp || $prefExp) $exp ??= SkillChecks::expMany([$e->id])[$e->id] ?? [];

        $req = skill_items($c->required_skills);
        if ($req || $reqExp) {
            $hit = 0;
            foreach ($req as $r) {
                if ($s = self::hasSkill($idx, $r)) {
                    $hit += $s['fromProject'] ? 0.8 : 1; $reasons[] = "必須 $r".($s['years'] ? '（'.$s['years'].'）' : '');
                    if ($s['fromProject']) $noCheck[] = $r; // 経歴だけでマッチ：スキル表のチェック忘れの疑い（M020。点数は今のまま）
                } else { $missing[] = "必須 $r"; $noCheck[] = $r; }
            }
            foreach ($reqExp as $r) {
                if (isset($exp[$r])) { $hit++; $reasons[] = "必須 $r"; }
                else { $missing[] = "必須 $r"; $noCheck[] = $r; }
            }
            $score += $W['required'] * $hit / (count($req) + count($reqExp));
        } else $score += $W['required'] * 0.5;

        $pref = skill_items($c->preferred_skills);
        if ($pref || $prefExp) {
            $hit = 0;
            foreach ($pref as $r) if (self::hasSkill($idx, $r)) { $hit++; $reasons[] = "尚可 $r"; }
            foreach ($prefExp as $r) if (isset($exp[$r])) { $hit++; $reasons[] = "尚可 $r"; }
            $score += $W['preferred'] * $hit / (count($pref) + count($prefExp));
        } else $score += $W['preferred'] * 0.5;

        if ($c->min_years) {
            if ((float) $e->years_exp >= (float) $c->min_years) { $score += $W['years']; $reasons[] = '経験'.num_disp($e->years_exp).'年'; }
            else $missing[] = '経験年数（'.num_disp($c->min_years).'年以上）';
        } else $score += $W['years'];

        if ($c->price && $e->desired_price) {
            if ((float) $e->desired_price <= (float) $c->price) { $score += $W['price']; $reasons[] = '単価が合う'; }
            elseif ($e->min_price && (float) $e->min_price <= (float) $c->price) { $score += $W['price'] * 0.6; $reasons[] = '単価は下限なら合う'; }
            else $missing[] = '単価（希望が案件より高い）'; // プロバイダーの金額は、ここに書かない（EG の画面にも出るため）
        } else $score += $W['price'] * 0.5;

        $start = $c->start_date ?: today_str();
        $from = $e->available_from;
        if (!empty($e->expire_date)) { $free = date('Y-m-d', strtotime(substr((string) $e->expire_date, 0, 10).' +1 day')); if (!$from || $from < $free) $from = $free; } // 契約満了の登録（満了日の翌日から）
        if (!$from || $from <= $start) $score += $W['start'];
        else $missing[] = '開始日（'.fmt_date($from).' から可）';

        $cs = $c->work_style ?: 'any'; $es = $e->work_style ?: 'any';
        if ($cs === 'any' || $es === 'any' || $cs === $es || ($cs === 'hybrid' && $es !== 'remote') || ($es === 'hybrid' && $cs !== 'onsite')) $score += $W['style'];
        else $missing[] = '働き方（リモート／出社）';

        // noCheck＝スキル表のチェックでマッチしなかった必須の名前（マッチしなかったもの＋経歴だけでマッチしたもの）。案内メールの M020 に使う
        return ['score' => (int) round($score), 'reasons' => $reasons, 'missing' => $missing, 'noCheck' => $noCheck];
    }

    // 案件に合うエンジニアを点数順に（稼働中・休止・応募済みは除く）。
    // $appliedSes：受注企業の検索。外すのはその企業の応募（と自社のエンジニアの応募）だけ（v0.45.0。ほかの企業の動きで一覧が変わらないように）
    public static function forCase(int $caseId, bool $includeBusy = false, ?int $appliedSes = null): array
    {
        Workflow::closeDueContracts();
        $c = DB::table('cases')->find($caseId);
        if (!$c) return [];
        // 仮登録・停止中・退会済は常に除く（条件は Registration::usableEngineers に1か所）
        $q = Registration::usableEngineers(DB::table('engineers as e')->join('ses_companies as s', 's.id', '=', 'e.ses_id')->where('s.status', 'active'), 'e')->select('e.*', 's.name as ses_name');
        // v0.61.0 契約満了が登録された稼働中の人：満了日の翌日から動ける人として扱う
        $q->selectSub(DB::table('contracts')->whereColumn('engineer_id', 'e.id')->where('status', 'active')->whereNotNull('expire_date')->selectRaw('min(expire_date)'), 'expire_date');
        if (!$includeBusy) $q->whereIn('e.status', ['available', 'proposing']);
        $applied = DB::table('applications')->where('case_id', $caseId)
            ->when($appliedSes !== null, fn ($a) => $a->where(fn ($w) => $w->where('ses_id', $appliedSes)->orWhereIn('engineer_id', DB::table('engineers')->where('ses_id', $appliedSes)->select('id'))))
            ->pluck('engineer_id')->all();
        $offered = DB::table('case_offers')->where('case_id', $caseId)->pluck('status', 'engineer_id')->all();
        $out = [];
        $engs = $q->get()->filter(fn ($e) => !in_array($e->id, $applied))->values();
        $idxs = self::skillIndexMany($engs->pluck('id')->all()); // 人数によらず問い合わせは決まった回数
        $exps = SkillChecks::expMany($engs->pluck('id')->all());
        foreach ($engs as $e) {
            $out[] = ['engineer' => $e, 'offered' => $offered[$e->id] ?? null] + self::score($c, $e, $idxs[$e->id] ?? [], $exps[$e->id] ?? []);
        }
        usort($out, fn ($a, $b) => $b['score'] <=> $a['score']);
        return $out;
    }

    public static function threshold(): int { return (int) setting('match_threshold') ?: 40; }
}
