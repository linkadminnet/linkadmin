<?php

namespace App\Web\Registries;

use Illuminate\Support\Facades\Log;

/** 用户中心左侧栏注册表 —— 插件追加菜单项的唯一入口（与 {@see UserSettingsRegistry} 同构）；sort 是顺序的唯一真相（小的排前，相同按 key 升序）；⚠️ 每个字段都必须是闭包（渲染期求值）—— 注册期求值永远拿到默认语言。 */
final class UserNavRegistry
{
    /** @var array<string, callable(): array<string, mixed>> key → item resolver */
    private array $items = [];

    /**
     * 登记一项。
     *
     * @param  string  $key  唯一键（同时是激活态判定键 —— 视图传 `active` = 本键即高亮）
     * @param  callable(): array  $resolver  返回 ['label', 'icon', 'href', 'sort', 'dropdown'（可选）] 渲染用数组
     */
    public function add(string $key, callable $resolver): static
    {
        $this->items[$key] = $resolver;

        return $this;
    }

    /** 全部已登记项 → 渲染用数组（按 sort 升序）；⚠️ 单条 resolver 抛异常 → 跳过该条（不让一个插件的 bug 搞挂整个侧栏）。 */
    public function items(): array
    {
        $out = [];

        foreach ($this->items as $key => $resolver) {
            try {
                $item = $resolver();
            } catch (\Throwable $e) {
                Log::warning('[user-nav] 菜单项 ['.$key.'] 的 resolver 抛异常 → 跳过', ['error' => $e->getMessage()]);

                continue;
            }

            if (! is_array($item)) {
                Log::warning('[user-nav] 菜单项 ['.$key.'] 的 resolver 未返回数组 → 跳过');

                continue;
            }

            $item['key'] = (string) ($item['key'] ?? $key);
            $item['label'] = (string) ($item['label'] ?? '');
            $item['icon'] = (string) ($item['icon'] ?? '');
            $item['href'] = (string) ($item['href'] ?? '');
            $item['sort'] = (int) ($item['sort'] ?? 100);
            // ⚠️ **可选**：这一项是否也出现在「右上角头像下拉菜单」里（默认不出现）。
            $item['dropdown'] = (bool) ($item['dropdown'] ?? false);

            // ⚠️ 缺文案或缺链接 → 不渲染（半截菜单项点了是死的）。
            if ($item['label'] === '' || $item['href'] === '') {
                Log::warning('[user-nav] 菜单项 ['.$item['key'].'] 缺 label / href → 跳过');

                continue;
            }

            $out[] = $item;
        }

        usort($out, static fn (array $a, array $b): int => [$a['sort'], $a['key']] <=> [$b['sort'], $b['key']]);

        return $out;
    }

    /** 只取「也出现在右上角头像下拉菜单里」的项（`dropdown => true`）；⚠️ 与侧栏同一张表、同一套顺序（同一个 sort）—— 插件登记一次，两处都出现。 */
    public function dropdownItems(): array
    {
        return array_values(array_filter(
            $this->items(),
            static fn (array $item): bool => (bool) $item['dropdown'],
        ));
    }
}
