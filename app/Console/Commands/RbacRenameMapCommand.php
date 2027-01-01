<?php

namespace App\Console\Commands;

use App\Common\Support\Rbac\RuleRegistrar;
use Illuminate\Console\Command;

/** 规则改名映射命令（`system:rbac-rename-map`）—— 把角色 / 用户组里的授权引用从旧规则搬到新规则；⚠️ 显式命令而非自动猜：自动配对会配错 → 授权被静默搬到错误的规则上。 */
class RbacRenameMapCommand extends Command
{
    protected $signature = 'system:rbac-rename-map
        {--from=* : 旧规则名（可重复；与 --to 一一对应）}
        {--to=* : 新规则名（可重复；与 --from 一一对应）}
        {--dry-run : 只报告，不写库}';

    protected $description = '把角色 / 用户组里的授权引用从旧规则搬到新规则（规则改名的显式映射）';

    public function handle(RuleRegistrar $registrar): int
    {
        $from = array_values(array_filter(array_map('trim', (array) $this->option('from'))));
        $to = array_values(array_filter(array_map('trim', (array) $this->option('to'))));

        if ($from === [] || $to === []) {
            $this->error('必须同时给 --from 与 --to（旧规则名 → 新规则名）');

            return self::FAILURE;
        }

        if (count($from) !== count($to)) {
            $this->error(sprintf('--from 与 --to 的个数必须一致（当前 %d / %d）', count($from), count($to)));

            return self::FAILURE;
        }

        $pairs = [];
        foreach ($from as $i => $old) {
            $pairs[$old] = $to[$i];
        }

        $dryRun = (bool) $this->option('dry-run');
        $stats = $registrar->mapRuleReferences($pairs, $dryRun);

        foreach ($pairs as $old => $new) {
            $this->line(sprintf('%s：%s → %s', $dryRun ? '将搬' : '已搬', $old, $new));
        }

        $this->line(sprintf(
            '%s：角色 %d 个 · 用户组 %d 个 · 停用旧行 %d 条',
            $dryRun ? 'dry-run' : '完成',
            $stats['roles'],
            $stats['groups'],
            $stats['disabled']
        ));

        if ($stats['missing'] !== []) {
            $this->warn('库里找不到这些规则名（未处理）：'.implode('、', $stats['missing']));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
