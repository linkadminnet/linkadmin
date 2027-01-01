<?php

namespace App\Admin\Controllers\System;

use App\Admin\Forms\System\OperationLogForm;
use App\Admin\Models\AuditLog;
use App\Admin\Support\Crud\CrudController;
use App\Common\Services\Log\OperationLogLabels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

/** 操作日志 —— 列表（筛选 + 远程分页）+ 删除（单条 / 批量）；⚠️ 模型用 admin 版（`App\Admin\Models\AuditLog`）。 */
class OperationLogController extends CrudController
{
    /** @var class-string<Model> */
    protected string $modelClass = AuditLog::class;

    /** @var class-string<FormRequest> */
    protected string $formClass = OperationLogForm::class;

    /** 列表视图路径（无表单页） */
    protected ?string $indexViewPath = 'admin.logs.index';

    /** index + delete（单条 `{id}` 与批量 `{ids}` 共用 delete 端点与 `admin.log.delete` 规则） */
    protected array $actions = ['index', 'delete'];

    protected int $perPage = 20;

    /** 关键词类型 → 列名（与前端「类型」下拉同源）；不在表里 = 不指定类型 → 全列模糊搜。 */
    private const SEARCH_COLUMNS = ['account_name', 'account_email', 'target_label', 'path', 'ip', 'action', 'resource'];

    protected function indexQuery(array $data): Builder
    {
        $q = AuditLog::query();

        // ⚠️ 关键字搜索的列必须与前端「参与关键词搜索的列」对齐 —— 后端漏掉就「输了关键字列表纹丝不动」（静默失败）。
        $keyword = trim((string) ($data['search'] ?? ''));
        if ($keyword !== '') {
            $type = (string) ($data['type'] ?? '');

            $q->where(fn (Builder $sub) => in_array($type, self::SEARCH_COLUMNS, true)
                ? $this->applyTypedSearch($sub, $type, $keyword)
                : $this->applyKeywordSearch($sub, $keyword));
        }

        // ⚠️ 「动作 / 资源」不再有独立下拉（改成关键词的「类型」）→ 这里只留仍然独立筛的两个
        foreach (['account_id', 'status'] as $exact) {
            if (isset($data[$exact]) && $data[$exact] !== '' && $data[$exact] !== null) {
                $q->where($exact, $data[$exact]);
            }
        }

        // ⚠️ 时间范围筛选（闭区间）：`created_at` 是 **datetime 列** —— 拿 unix 秒去比会被 MySQL 把 datetime 转成数字 → 恒不命中且零报错；这里直接用 datetime 字符串比。
        $from = $this->dateBound($data['from'] ?? null);
        if ($from !== null) {
            $q->where('created_at', '>=', $from.' 00:00:00');
        }
        $to = $this->dateBound($data['to'] ?? null);
        if ($to !== null) {
            $q->where('created_at', '<=', $to.' 23:59:59');
        }

        return $q->orderByDesc('id');
    }

    /** 不指定类型：全列模糊搜（OR）。 */
    private function applyKeywordSearch(Builder $q, string $keyword): void
    {
        $like = '%'.$this->escapeLike($keyword).'%';

        // ⚠️ 列上显示的是语义化文字（「删除」而不是 destroy）—— 只按机器码 LIKE 查的话输「删除」一条都搜不出来（静默失败），这里把语义化文字命中的机器码一并纳入匹配。
        $actionCodes = OperationLogLabels::actionCodesMatching($keyword);
        $resourceCodes = OperationLogLabels::resourceCodesMatching($keyword);

        $q->where('account_name', 'like', $like)
            ->orWhere('account_email', 'like', $like)
            ->orWhere('target_label', 'like', $like)
            ->orWhere('path', 'like', $like)
            ->orWhere('ip', 'like', $like)
            ->orWhere('action', 'like', $like)
            ->orWhere('resource', 'like', $like);

        if ($actionCodes !== []) {
            $q->orWhereIn('action', $actionCodes);
        }
        if ($resourceCodes !== []) {
            $q->orWhereIn('resource', $resourceCodes);
        }
    }

    /**
     * 指定类型：只搜这一列（不再 OR 七列）—— ip 完整则精确、片段按前缀；path 按前缀（库里的 path 不带前导 `/`）；action / resource 机器码模糊 + 语义化文字命中的机器码；其余列模糊。
     */
    private function applyTypedSearch(Builder $q, string $column, string $keyword): void
    {
        if ($column === 'ip') {
            if (filter_var($keyword, FILTER_VALIDATE_IP)) {
                $q->where('ip', $keyword);
            } else {
                $q->where('ip', 'like', $this->escapeLike($keyword).'%');
            }

            return;
        }

        if ($column === 'path') {
            $q->where('path', 'like', $this->escapeLike(ltrim($keyword, '/')).'%');

            return;
        }

        $q->where($column, 'like', '%'.$this->escapeLike($keyword).'%');

        if ($column === 'action') {
            $q->orWhereIn('action', OperationLogLabels::actionCodesMatching($keyword));
        }
        if ($column === 'resource') {
            $q->orWhereIn('resource', OperationLogLabels::resourceCodesMatching($keyword));
        }
    }

    /** LIKE 通配符转义（`%` / `_` 按字面量搜）。 */
    private function escapeLike(string $value): string
    {
        return str_replace(['%', '_'], ['\%', '\_'], $value);
    }

    /** 归一「时间范围筛选」的边界值 → `Y-m-d`；⚠️ 非法值直接忽略（返回 null，不 500）—— URL 参数谁都能手填，比整页 422 更合适。 */
    private function dateBound(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(substr($value, 0, 10));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return $value;
    }
}
