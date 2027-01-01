@extends('admin::layouts.embed', ['title' => 'Dashboard'])

@section('content')
    {{-- ① 统计卡：一行 4 个；⚠️ 断点用 lg 档（1024）不是 xl 档（1280）—— 仪表盘跑在后台壳的 iframe 里，1440 的窗口只有 ~1140，xl 档不生效 → 掉成 2 列。 --}}
    <div data-dash-region="cards" class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @include('admin::dashboard._cards')
    </div>

    {{-- ② 主区：注册用户数图表（左 2/3）+ 用户活跃 6 项（右 1/3）--}}
    <div class="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="lg:col-span-2">
            {{-- ⚠️ 区域挂在面板容器上：JS 换的是整块面板内容（标题 + 天数按钮 + 折线图），天数按钮的「选中态」由服务端渲染 → 换片段后不用再对账。 --}}
            <div data-dash-region="chart" class="flex h-full flex-col rounded-card border border-line bg-surface p-5">
                @include('admin::dashboard._chart')
            </div>
        </div>

        <div class="rounded-card border border-line bg-surface p-5">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="text-sm font-semibold text-fg">{{ __('admin.administrator.user_activity') }}</h2>
            </div>
            @include('admin::dashboard._users')
        </div>
    </div>

    {{-- ③ 次区：用户统计（左 2/3）+ 待办（右 1/3）；⚠️ 栅格行默认按内容长高 → 待办一多就把整行撑开、列表永远滚不了 → 大屏上给这行定高（行高 = 1fr，不跟内容走）：两块等高 + 待办列表内部滚。 --}}
    <div class="mb-4 grid grid-cols-1 gap-4 lg:h-[320px] lg:grid-cols-3 lg:grid-rows-1">
        <div class="lg:col-span-2">
            <div class="flex h-full flex-col rounded-card border border-line bg-surface p-5">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-fg">{{ __('admin.administrator.user_statistics') }}</h2>
                </div>
                <div class="grid flex-1 grid-cols-1 gap-4 md:grid-cols-2">
                    @include('admin::dashboard._pie', ['pie' => $breakdown['gender'], 'pieKey' => 'gender'])
                    @include('admin::dashboard._pie', ['pie' => $breakdown['group'], 'pieKey' => 'group'])
                </div>
            </div>
        </div>

        <div class="h-full">
            <div class="flex h-full flex-col rounded-card border border-line bg-surface p-5">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-fg">{{ __('admin.administrator.dos') }}</h2>
                    <span
                        class="rounded-full bg-amber-50 dark:bg-amber-500/10 px-2 py-0.5 text-xs font-semibold text-amber-700 dark:text-amber-300">{{ count($todos) }}</span>
                </div>
                {{-- ⚠️ 待办多时**列表内滚**（不撑高面板）→ flex 子项要 min-h-0，否则 min-height:auto 挡不住溢出 --}}
                <div data-dash-region="todos" class="min-h-0 flex-1 space-y-2.5 overflow-y-auto pr-1">
                    @include('admin::dashboard._todos')
                </div>
            </div>
        </div>
    </div>

    {{-- ④ 底部：版本 / 运行时 --}}
    <div
        class="flex flex-col items-center justify-between gap-2 border-t border-line pt-4 text-xs text-faint md:flex-row"
    >
        <span>LinkAdmin {{ $env['version'] }} · Laravel {{ $env['laravel'] }} · PHP {{ $env['php'] }} · {{ strtoupper($env['database']) }}</span>
        <span>{{ __('admin.administrator.stats_updated_time', ['time' => date('H:i:s')]) }}</span>
    </div>
@endsection

@adminModule('shell/dashboard', 'index')

@pushOnce('libs')
    {{-- ⚠️ chart.js 用框架 vendored 的那份（不引 CDN），且必须是同步 script：图表 mod 是 type=module（defer）→ 晚于普通脚本执行 → 画图时全局已就绪。 --}}
    <script src="{{ asset('static/ext/chartjs/chart.umd.min.js') }}"></script>
@endpushOnce
