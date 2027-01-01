<?php

namespace Database\Seeders;

use App\Common\Models\Region;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * RegionSeeder —— 灌入行政区划数据（省 / 市 / 区县 / 街道 **四级**）；路径取 `config('region.seed_file')`。
 * ⚠️ **文件不存在则跳过并给指引**（不报错）→ 跑完没数据先看这行。
 * ⚠️ **单遍流式写入**：文件里父行一定在子行之前 → 一遍读完就能把 parent_id 解出来（不用反复重跑）；流式读 + 分块 upsert → 四万行也只占常数内存；upsert 按 code 唯一索引（uk_code）批量写 → 已存在的行就地更新（不动 created_at）；⚠️ **重跑会覆盖手工调过的 `weight`** —— 排序定制请在跑完种子之后再改。
 */
class RegionSeeder extends Seeder
{
    /** 一次批量写的行数。 */
    private const CHUNK = 500;

    public function run(): void
    {
        $file = (string) config('region.seed_file', base_path('database/seeders/data/regions.csv'));
        if (! file_exists($file)) {
            $this->command?->warn("RegionSeeder: 未找到 {$file}，跳过。地区数据不随包发布 —— 把区划 CSV 放到该路径（或用 REGION_SEED_FILE 指定别的文件），格式见 database/seeders/data/README.md");

            return;
        }

        $handle = fopen($file, 'r');
        if ($handle === false) {
            $this->command?->warn("RegionSeeder: 打不开 {$file}，跳过");

            return;
        }

        fgetcsv($handle, null, ',', '"', '\\');

        // 权重 = 「顺序」反号（sys_region.weight 是「大的在前」，文件里的 sort 是「小的在前」）
        $maxSort = max(0, $this->countRows($file) - 1);

        // code → id 映射（库里已有的先收进来；写完一块再刷新）
        $codeToId = Region::pluck('id', 'code')->all();

        $batch = [];
        $batchCodes = [];
        $batchParents = [];   // 与 $batch 同下标的 parent_code（第二遍回填 parent_id 用）
        $written = 0;
        $missing = [];
        // ⚠️ 表名走模型（框架口径：表名统一由模型给出）—— 别在 seeder 里写死 'sys_region'。
        $table = (new Region)->getTable();

        $flush = function () use (&$batch, &$batchCodes, &$batchParents, &$codeToId, &$written, &$missing, $table): void {
            if ($batch === []) {
                return;
            }

            // ⚠️ 冲突键 = code（库上有唯一索引 uk_code）→ 已存在的行就地更新（不动 created_at）。
            DB::table($table)->upsert(
                $batch,
                ['code'],
                ['parent_id', 'name', 'level', 'weight', 'status', 'updated_at']
            );

            // ⚠️ **必须用 array_replace，不能用 array_merge** —— 区划 code 形如 "11" / "3101" 是**数字字符串**，PHP 会把它们当**整数键**；array_merge 会把整数键**重新编号** → 映射直接废掉（父级全查不到）。
            $codeToId = array_replace(
                $codeToId,
                DB::table($table)->whereIn('code', $batchCodes)->pluck('id', 'code')->all()
            );

            // ⚠️ **第二遍：回填「父级就在本批里」的行**（文件是「父在前」的一串，但父行可能还没落库）—— 落库后本批的 code → id 才齐全 → 这一遍把 parent_id 补上，再 upsert 一次
            // ⚠️ 少了这一遍：**只有 31 个省级能落库**（市级父级还在批里查不到 id → 被当成「父级缺失」跳过 → 永远攒不满一批 → 市级及以下全部丢失），区划选择器就只能选到省；⚠️ `$batchParents` 用**下标对齐**（不是以 code 为键）—— code 是数字字符串，当数组键会被 PHP 转成整数 → 与 `$row['code']`（字符串）严格比较恒不相等。
            $fixed = false;
            foreach ($batchParents as $i => $parentCode) {
                if ($parentCode === '') {
                    continue;
                }

                $parentId = (int) ($codeToId[$parentCode] ?? 0);

                if ($parentId === 0) {
                    $missing[] = $parentCode;

                    continue;
                }

                if ((int) $batch[$i]['parent_id'] !== $parentId) {
                    $batch[$i]['parent_id'] = $parentId;
                    $fixed = true;
                }
            }

            if ($fixed) {
                DB::table($table)->upsert(
                    $batch,
                    ['code'],
                    ['parent_id', 'name', 'level', 'weight', 'status', 'updated_at']
                );
            }

            $written += count($batch);
            $batch = [];
            $batchCodes = [];
            $batchParents = [];
        };

        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            if ($row === [null] || count($row) < 5) {
                continue; // 空行
            }

            [$code, $name, $level, $parentCode, $sort] = $row;
            $code = trim((string) $code);
            $parentCode = trim((string) $parentCode);

            if ($code === '') {
                continue;
            }

            // ⚠️ **父级 id 现在查不到就先记 0** —— 父行可能就在本批里（还没落库）→ 第二遍回填。
            //   （原来这里直接 `continue` 跳过 → 市级及以下全丢，只有 31 个省级进库。）
            $parentId = $parentCode === '' ? 0 : (int) ($codeToId[$parentCode] ?? 0);

            $batch[] = [
                'parent_id' => $parentId,
                'code' => $code,
                'name' => trim((string) $name),
                'level' => trim((string) $level),
                'weight' => $maxSort - (int) $sort,
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $batchCodes[] = $code;
            $batchParents[] = $parentCode;   // 与 $batch 同下标（不能用 code 当键 —— 数字字符串键会被 PHP 转 int）

            if (count($batch) >= self::CHUNK) {
                $flush();
            }
        }

        $flush();

        fclose($handle);

        $this->command?->info("RegionSeeder 完成：写入 {$written} 行（库内共 ".(Region::count())." 行）");
        if ($missing !== []) {
            $this->command?->warn('RegionSeeder: 部分行的父级缺失：'.implode(', ', array_slice(array_unique($missing), 0, 5)));
        }
    }

    /** 数据行数（不含表头）—— 流式数，不把整份文件读进内存。 */
    private function countRows(string $file): int
    {
        $handle = fopen($file, 'r');
        if ($handle === false) {
            return 0;
        }

        $n = 0;
        while (fgets($handle) !== false) {
            $n++;
        }
        fclose($handle);

        return max(0, $n - 1); // 去掉表头
    }
}
