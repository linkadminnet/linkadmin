<?php

namespace App\Common\Models;

use App\Common\Models\Traits\HasTableName;
use Illuminate\Database\Eloquent\Model;

/** common 层模型的基类 —— 框架与插件的 common 模型都继承它；⚠️ 认证用户模型（`User` / `Admin`）继承的是 `Authenticatable`，不是本类。 */
abstract class BaseModel extends Model
{
    use HasTableName;
}
