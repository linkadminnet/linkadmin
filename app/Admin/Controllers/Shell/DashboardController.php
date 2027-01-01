<?php

namespace App\Admin\Controllers\Shell;

use App\Admin\Services\DashboardStatsService;
use App\Admin\Support\AdminController;
use App\Common\Support\PageConfig;
use Illuminate\Http\Request;

/** 后台仪表盘（`/admin/dashboard`）；统计全来自 `DashboardStatsService`（只查框架自己的表，不碰插件业务表）。 */
class DashboardController extends AdminController
{
    public function __construct(private DashboardStatsService $stats) {}

    public function index(Request $request)
    {
        // 视图变量先挂到构建器上再渲染；后面补变量直接 `$this->view->with(...)` 追加。
        $chart = $this->stats->registrationSeries();
        $breakdown = $this->stats->userBreakdown();

        $this->view->withMany([
            'cards' => $this->stats->cards(),
            'todos' => $this->stats->todos(),
            'chart' => $chart,
            'breakdown' => $breakdown,
            'users' => $this->stats->userStats(),
            'tones' => $this->stats->tones(),
            'env' => $this->stats->environment(),
        ]);

        // ⚠️ 图表由 **Chart.js** 画（框架 vendored 在 public/static/ext/chartjs/）；静态 JS 读不到 view 变量 → 数据走**页面级配置**。
        PageConfig::instance()->set('dashboard', [
            'chart' => $chart,
            'pies' => [
                'gender' => $this->piePayload($breakdown['gender']),
                'group' => $this->piePayload($breakdown['group']),
            ],
        ]);

        return $this->view->make('admin::dashboard');
    }

    /**
     * ⚠️ `colors` 是色相名（不是 hex）—— 前端按当前亮/暗模式取对应 hex。
     *
     * @param  array{title:string,total:int,slices:array<int,array{label:string,value:int,color:string}>}  $pie
     * @return array{labels:array<int,string>,values:array<int,int>,colors:array<int,string>}
     */
    private function piePayload(array $pie): array
    {
        return [
            'labels' => array_column($pie['slices'], 'label'),
            'values' => array_map('intval', array_column($pie['slices'], 'value')),
            'colors' => array_column($pie['slices'], 'color'),
        ];
    }
}
