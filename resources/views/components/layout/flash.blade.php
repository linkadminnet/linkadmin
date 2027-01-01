{{-- flash —— 提示条；★ 额外渲染校验错误包（$errors）—— 非 AJAX 提交校验失败时 Laravel 会 redirect back + 带 error bag，AJAX 路径则由 form.js 渲染字段级错误。
⚠️ **key 口径与 `App\Common\Middleware\JsonSuccessRedirect` 对齐** —— 成功：status / success；失败：error / danger / warning；⚠️ **`info` 不在失败集合里**（中间件不认它 → 不会把 code 设成 1 → 表单仍照常跳 `data.redirect`），「请先登录后再回复」这类**提示**走 `info`、**别用 `error`**（用了就不跳转了）；⚠️ `wrap` 非空才套一层容器（留空 = 后台页自带外层间距）。 --}}
@props([
    'success' => null,
    'error'   => null,
    'info'    => null,
    'wrap'    => null,
])

@php
    $okMsg   = $success ?? session('status') ?? session('success');
    $errMsg  = $error   ?? session('error')  ?? session('danger')  ?? session('warning');
    $warnMsg = $info    ?? session('info');
    $errBag  = $errors ?? null;
@endphp

@if ($okMsg || $errMsg || $warnMsg || ($errBag && $errBag->any()))
    @if ($wrap)
        <div class="{{ $wrap }}">
    @endif

    @if ($okMsg)
        <div class="rounded-md border border-emerald-200 dark:border-emerald-500/30 bg-emerald-50 dark:bg-emerald-500/10 px-4 py-2 text-sm text-emerald-700 dark:text-emerald-300" role="status">
            {{ $okMsg }}
        </div>
    @endif

    @if ($warnMsg)
        <div class="rounded-md border border-amber-200 dark:border-amber-500/30 bg-amber-50 dark:bg-amber-500/10 px-4 py-2 text-sm text-amber-700 dark:text-amber-300" role="status">
            {{ $warnMsg }}
        </div>
    @endif

    @if ($errMsg)
        <div class="rounded-md border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 px-4 py-2 text-sm text-rose-700 dark:text-rose-300" role="alert">
            {{ $errMsg }}
        </div>
    @endif

    @if ($errBag && $errBag->any())
        <div class="rounded-md border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 px-4 py-2 text-sm text-rose-700 dark:text-rose-300" role="alert">
            <ul class="list-disc pl-5">
                @foreach ($errBag->all() as $msg)
                    <li>{{ $msg }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($wrap)
        </div>
    @endif
@endif
