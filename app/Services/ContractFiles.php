<?php

namespace App\Services;

use App\Services\Notifier as N;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

// v0.44.0 契約書の添付。公開の場所には置かない（storage/app/private）。取り消しは印だけで、ファイルは消さない
class ContractFiles
{
    const DISK = 'local';
    const EXTS = ['pdf', 'docx', 'doc', 'xlsx', 'xls', 'jpg', 'jpeg', 'png'];
    const MAX_KB = 10240;        // 1ファイル 10MB
    const MAX_PER_UPLOAD = 10;
    const MAX_PER_CONTRACT = 50;
    const LABEL_MAX = 100;

    // $sesId を渡すと、その企業の担当者が添付した契約書だけ（v0.45.1。案件を振った企業が前に添付した契約書を、担当企業に見せない）。null は管理者（全部）
    public static function listFor(int $contractId, ?int $sesId = null): Collection
    {
        $q = DB::table('contract_files as f')->leftJoin('users as u', 'u.id', '=', 'f.uploaded_by')->where('f.contract_id', $contractId)->whereNull('f.removed_at');
        if ($sesId !== null) $q->where('u.ses_id', $sesId);
        return $q->orderBy('f.id')->get(['f.*', 'u.name as by_name', 'u.staff_code as by_code', 'u.admin_code as by_admin_code']);
    }

    // この人が、この契約書を見られるか：管理者と、契約書を添付した企業の担当者
    public static function canView($u, object $row): bool
    {
        if (!$u) return false;
        if ($u->role === 'admin') return true;
        // 契約ご本人のエンジニアには、契約の企業の担当者が添付した契約書を見せる（2026-12-14 TEZZO）
        if ($u->role === 'eg') {
            $k = DB::table('contracts')->find($row->contract_id);
            return $k && !empty($u->engineer_id) && (int) $k->engineer_id === (int) $u->engineer_id
                && (int) DB::table('users')->where('id', $row->uploaded_by)->value('ses_id') === (int) $k->ses_id;
        }
        if ($u->role !== 'ses' || empty($u->ses_id)) return false;
        return (int) DB::table('users')->where('id', $row->uploaded_by)->value('ses_id') === (int) $u->ses_id;
    }

    // 検査。問題があれば文を返す。$contractId が null なら、まだ契約が無い（登録と同時の添付）
    public static function check(array $files, string $label, ?int $contractId): ?string
    {
        if (!$files) return null;
        if (count($files) > self::MAX_PER_UPLOAD) return '1回に添付できるのは '.self::MAX_PER_UPLOAD.' ファイルまでです。';
        $now = $contractId ? DB::table('contract_files')->where('contract_id', $contractId)->whereNull('removed_at')->count() : 0;
        if ($now + count($files) > self::MAX_PER_CONTRACT) return '1つの契約に添付できるのは '.self::MAX_PER_CONTRACT.' ファイルまでです。';
        if (trim($label) === '' || mb_strlen($label) > self::LABEL_MAX) return '契約書のラベル（例：初回 2027-01〜2027-03）を '.self::LABEL_MAX.' 字までで入れてください。';
        foreach ($files as $f) {
            if (!$f instanceof UploadedFile || !$f->isValid()) return '添付できないファイルがあります（大きすぎる可能性があります）。';
            $ok = in_array(strtolower($f->getClientOriginalExtension()), self::EXTS, true)
                && !Validator::make(['f' => $f], ['f' => 'file|max:'.self::MAX_KB.'|mimes:'.implode(',', self::EXTS)])->fails();
            if (!$ok) return '添付できるのは '.implode('・', self::EXTS).' の、10MB までのファイルです。';
        }
        return null;
    }

    // 保存する（check を通したあとに呼ぶ）。戻りは足した数
    public static function add(int $contractId, array $files, string $label, $actor): int
    {
        $n = 0;
        foreach ($files as $f) {
            $name = mb_substr($f->getClientOriginalName(), -255);
            $size = (int) $f->getSize();
            $path = $f->storeAs("contracts/{$contractId}", Str::random(40).'.'.strtolower($f->getClientOriginalExtension()), self::DISK);
            if (!$path) continue;
            DB::table('contract_files')->insert(['contract_id' => $contractId, 'label' => trim($label), 'filename' => $name, 'path' => $path, 'size' => $size,
                'uploaded_by' => $actor->id, 'created_at' => now_str()]);
            N::audit($actor->id, 'contract-file-add', "#{$contractId} {$name}");
            $n++;
        }
        return $n;
    }

    public static function row(int $contractId, int $fileId): ?object
    {
        return DB::table('contract_files')->where('contract_id', $contractId)->where('id', $fileId)->whereNull('removed_at')->first();
    }

    public static function download(object $row)
    {
        abort_unless(Storage::disk(self::DISK)->exists($row->path), 404);
        return Storage::disk(self::DISK)->download($row->path, $row->filename, ['X-Content-Type-Options' => 'nosniff']);
    }

    public static function remove(object $row, $actor): void
    {
        DB::table('contract_files')->where('id', $row->id)->update(['removed_at' => now_str(), 'removed_by' => $actor->id]);
        N::audit($actor->id, 'contract-file-remove', "#{$row->contract_id} {$row->filename}");
    }
}
