<?php

use Illuminate\Support\Facades\Schedule;

/* 框架自己的定时任务；插件的调度由插件自己的 ServiceProvider 注册 —— 框架硬编码业务命令名 → 插件没装/没启用时 schedule:run 直接失败，且违反「框架零业务」。 */
Schedule::command('system:purge-verify-codes')->dailyAt('04:20')->withoutOverlapping();

// 分片上传的临时目录兜底清理（没传完的文件会一直留在盘上）
Schedule::command('system:purge-upload-chunks')->hourly()->withoutOverlapping();
