<?php

namespace App\Admin\Support\Crud;

/**
 * 表单动作常量。调用方直接用枚举名 / `->value`；`sort` 不是表单动作，是「列表拖动排序」的写端点 —— 但它跟 CRUD 走同一套路由注册。
 */
enum FormAction: string
{
    case Index = 'index';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case Sort = 'sort';
    case Bulk = 'bulk';
}
