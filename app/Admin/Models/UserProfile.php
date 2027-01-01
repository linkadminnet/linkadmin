<?php

namespace App\Admin\Models;

use App\Common\Models\UserProfile as CommonUserProfile;

/** 后台用户档案模型 —— `sys_user_profile` 的后台 CRUD 视图；⚠️ 框架的 `sys_user_profile` 只留 `bio`（个人简介）—— 其余档案列在插件侧扩展。 */
class UserProfile extends CommonUserProfile {}
