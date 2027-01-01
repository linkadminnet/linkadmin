<?php

namespace App\Admin\Controllers\System;

use App\Admin\Support\AdminController;
use App\Admin\Support\SettingsSchema;
use App\Common\Http\ApiResponse;
use App\Common\Models\Setting;
use App\Common\Services\Config\MailConfigService;
use App\Common\Services\Config\SettingsProjector;
use App\Common\Services\Config\SettingsService;
use App\Common\Services\Config\SettingSchemaService;
use App\Common\Services\Log\OperationLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;

/**
 * 系统设置（分组独立表单 + Preline 页签）；一个分组 = 一个独立 form（保存只提交本组、落库只写本组）。
 * ⚠️ 字段定义在 `config/setting.php`（唯一 schema 真源）；`sys_setting` 是纯 KV 表（`key` + `value`），分组 / 类型 / 候选项都不入库。
 */
class SettingController extends AdminController
{
    public function index(Request $request)
    {
        $schema = app(SettingSchemaService::class);

        // 分组：文件声明的可见组（hidden 的剔除）· 空组不出现
        $groups = [];
        foreach ($schema->visibleGroups() as $gKey => $g) {
            $fields = $schema->fieldsOf($gKey);

            if ($fields === []) {
                continue;
            }

            $groups[$gKey] = [
                'label' => __($g['label']),
                'desc' => $g['desc'] === null ? null : __($g['desc']),
                'fields' => $this->translateFields($fields),
            ];
        }

        $values = $this->currentValues();
        $spec = SettingsSchema::viewSpec(
            $groups,
            $values,
            fn (string $gKey): string => route('admin.setting.save', ['group' => $gKey]),
        );

        // 摊成面板要的形状（补 desc / actions —— 这两样是运行期产物，进不了配置文件）
        $out = [];
        foreach ($spec as $g) {
            $out[] = [
                'key' => $g['key'],
                'label' => $g['label'],
                'desc' => $g['desc'] ?? ($g['key'] === 'mail' ? $this->mailGroupDesc() : null),
                'url' => $g['url'],
                'fields' => $g['fields'],
                'actions' => $g['key'] === 'mail' ? [$this->mailTestAction()] : [],
            ];
        }

        return $this->view->make('admin::settings.index', [
            'title' => __('common.common.system_settings'),
            'pageTitle' => __('common.common.system_settings'),
            'active' => 'admin.settings',
            'admin' => $this->adminPayload($request),
            'groups' => $out,
        ]);
    }

    /** 保存**一个分组** —— `POST /admin/setting/save?group={group}`。提交格式：`values[key] = value`。 */
    public function updateGroup(Request $request, string $group): JsonResponse|RedirectResponse
    {
        $schema = app(SettingSchemaService::class);

        if (! array_key_exists($group, $schema->visibleGroups())) {
            abort(404);
        }

        $fields = $schema->fieldsOf($group);
        if ($fields === []) {
            abort(404);
        }

        $values = (array) $request->input('values', []);
        if ($values === []) {
            throw ValidationException::withMessages(['values' => __('admin.common.submitted_data_empty')]);
        }

        $count = $this->applyGroup($request, $group, $fields, $values);

        if ($request->wantsJson()) {
            return ApiResponse::success(['count' => $count], __('admin.common.settings_saved'));
        }

        return redirect()->route('admin.setting.index')->with('status', __('admin.common.settings_saved'));
    }

    /** 「发送测试邮件」弹窗页 —— `GET /admin/setting/mail-test`；⚠️ 用的是当前生效的发信配置（`config('mail')`，boot 期由 SettingsProjector 投影）。 */
    public function mailTest()
    {
        $mailer = $this->currentMailer();

        return $this->view->make('admin::settings.mail-test', [
            'title' => __('admin.common.send_test_email'),
            'isLog' => $mailer['isLog'],
            'summary' => $this->mailSummary(),
            'notify' => $mailer['isLog']
                ? __('admin.common.current_channel_log_test_email_only')
                : __('admin.common.test_email_sent'),
        ]);
    }

    /** 真发一封测试邮件 —— `POST /admin/setting/mail-test`。 */
    public function sendTestMail(Request $request): JsonResponse
    {
        $email = trim((string) $request->input('email', ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ApiResponse::validationError(['email' => __('common.user.email_address_format_invalid')], __('common.user.email_address_format_invalid'));
        }

        // ⚠️ 先重新投影 + 丢弃已解析的 mailer —— `MailManager` 会把 config 快照进已解析的 mailer
        app(SettingsProjector::class)->apply();
        app('mail.manager')->forgetMailers();

        $mailer = $this->currentMailer();

        $siteName = (string) config('app.name');
        $data = [
            'email' => $email,
            'mailer' => $mailer['name'],
            'host' => (string) config('mail.mailers.smtp.host', ''),
            'from' => (string) config('mail.from.address', ''),
            'siteName' => $siteName,
            'sentAt' => date('Y-m-d H:i:s'),
        ];

        try {
            // ⚠️ 必须用 `Mail::send($view, $data, $callback)` —— `Mail::to($x)->send($view)` 走 `PendingMail::send()`，传视图名抛 TypeError。
            Mail::send('mail.test', $data, function ($message) use ($email, $siteName) {
                $message->to($email)->subject(__('admin.common.test_email_site', ['site' => $siteName ?: 'LinkAdmin']));
            });
        } catch (\Throwable $e) {
            Log::warning('mail.test.send failed', ['email' => $email, 'error' => $e->getMessage()]);
            OperationLogService::record('send', 'settings', null, [
                'group' => 'mail',
                'email' => $email,
            ], false, $e->getMessage());

            return ApiResponse::error(__('admin.common.failed_send_msg', ['msg' => $this->shortError($e)]));
        }

        OperationLogService::record('send', 'settings', null, [
            'group' => 'mail',
            'email' => $email,
        ]);

        return ApiResponse::success([
            'email' => $email,
            'mailer' => $mailer['name'],
            'logged' => $mailer['isLog'],
        ], $mailer['isLog']
            ? __('admin.common.current_channel_log_test_email_only')
            : __('admin.common.test_email_sent'));
    }

    /** 当前发信通道的状态（名字 / 是否只写日志）；⚠️ `log` 通道不真正发信 —— 页面与 toast 都要如实说明，不能让管理员以为邮件已送达。 */
    protected function currentMailer(): array
    {
        $name = (string) config('mail.default', 'log');

        return [
            'name' => $name,
            'isLog' => config('mail.mailers.'.$name.'.transport') === 'log',
        ];
    }

    /**
     * ⚠️ 告诉管理员当前生效的发信方式：通道下拉只有 SMTP 一项，真正生效的值是「后台填的 > `.env` 的 `MAIL_MAILER`（默认 `log`）」——后台留空时没人看得出当前其实是 `log`。
     */
    protected function mailGroupDesc(): ?string
    {
        $mail = app(MailConfigService::class);

        if ($mail->isConfigured()) {
            return null;
        }

        if (! $mail->isDeliveringTransport()) {
            return __('admin.common.current_mail_channel_channel_emails_only', ['channel' => $mail->transportName()]);
        }

        return __('admin.common.smtp_settings_incomplete_fill_host');
    }

    /** 弹窗里展示的「当前生效配置」摘要（发信前先核对一遍）。 */
    protected function mailSummary(): array
    {
        $scheme = (string) config('mail.mailers.smtp.scheme', '');

        return [
            ['label' => __('admin.common.mail_transport'), 'value' => (string) config('mail.default', 'log')],
            ['label' => __('common.common.smtp_host'),  'value' => (string) config('mail.mailers.smtp.host', '')],
            ['label' => __('common.common.smtp_port'),  'value' => (string) config('mail.mailers.smtp.port', '')],
            // scheme 是 Laravel 的内部名（smtp/smtps）→ 换成管理员认得的 SSL / TLS
            ['label' => __('admin.common.encryption'),   'value' => $scheme === 'smtps' ? 'SSL' : ($scheme === 'smtp' ? 'TLS' : __('admin.common.auto'))],
            ['label' => __('common.common.sender_address'),   'value' => (string) config('mail.from.address', '')],
        ];
    }

    /** 异常信息裁剪 —— SMTP 报错常带一长串路径，直接塞进 toast 会糊满屏。 */
    protected function shortError(\Throwable $e): string
    {
        $msg = trim($e->getMessage());

        return mb_strlen($msg) > 200 ? mb_substr($msg, 0, 200).'…' : $msg;
    }

    /** 邮件组页签里的「发送测试邮件」按钮（走全局 `[data-modal]` 委托 → iframe 弹窗）。 */
    protected function mailTestAction(): array
    {
        return [
            'label' => __('admin.common.send_test_email'),
            'url' => route('admin.setting.mail-test'),
            'title' => __('admin.common.send_test_email'),
            'modal' => true,
            // ⚠️ 尺寸贴着内容走：弹窗里只有「配置摘要 + 收件人输入 + 底部按钮」，宽 32rem 刚好，再宽两侧发空。
            'size' => 'md',
            'height' => '310px',
        ];
    }

    /**
     * 校验一个分组的提交值 → 归一化后的 payload（不落库）。
     *
     * @param  array<string, array<string, mixed>>  $fields  该分组的字段定义
     * @param  array<string, mixed>  $values  提交值（`values[key]`）
     */
    protected function prepareGroup(Request $request, string $group, array $fields, array $values): array
    {
        $schema = app(SettingSchemaService::class);

        // ⚠️ **只认本分组清单里的 key** —— 别的 key 一律拒（防止越权写别的设置）
        $errors = new MessageBag;
        $scoped = [];

        foreach ($values as $key => $val) {
            if (! isset($fields[(string) $key])) {
                $errors->add("values.$key", __('admin.common.unknown_key_key', ['key' => $key]));

                continue;
            }

            $scoped[(string) $key] = $val;
        }

        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages($errors->toArray());
        }

        // 规则 / 消息 / 属性名统一走 `SettingsSchema`（框架与插件共用同一份生成器）
        $groups = [$group => ['fields' => $this->translateFields($fields)]];

        $validated = $request->validate(
            SettingsSchema::rules($groups, $group, SettingsSchema::PREFIX),
            SettingsSchema::messages($groups, $group, SettingsSchema::PREFIX),
            SettingsSchema::attributes($groups, $group, SettingsSchema::PREFIX),
        );

        $payload = [];
        foreach ((array) ($validated[SettingsSchema::PREFIX] ?? []) as $key => $val) {
            // ⚠️ 归一交给 schema（开关 → '0'/'1'、数字 → 数字串、多选 → JSON）
            $payload[(string) $key] = $schema->normalizeValue((string) $key, $val);
        }

        return $payload;
    }

    /** 落库一个分组（**只写值**）。返回实际写入的条数。 */
    protected function writeGroup(array $payload): int
    {
        if ($payload === []) {
            return 0;
        }

        try {
            foreach ($payload as $key => $val) {
                SettingsService::set($key, $val);
            }
            SettingsService::flush();

            // ⚠️ **重投影** —— `config()` 里是 boot 期投影的旧值（同请求内读 `config('app.name')` 拿到旧名）。
            app(SettingsProjector::class)->apply();

            OperationLogService::record('update', 'settings', null, [
                'keys' => array_keys($payload),
                'count' => count($payload),
            ]);
        } catch (\Throwable $e) {
            OperationLogService::record('update', 'settings', null, [
                'keys' => array_keys($payload),
            ], false, $e->getMessage());
            throw $e;
        }

        return count($payload);
    }

    /** 校验并落库一个分组。返回实际写入的条数。 */
    protected function applyGroup(Request $request, string $group, array $fields, array $values): int
    {
        return $this->writeGroup($this->prepareGroup($request, $group, $fields, $values));
    }

    /**
     * ⚠️ 这些是「给人看的」文案，不是管理员填的数据 —— 统一在这里翻译，库里不再存。
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, array<string, mixed>>
     */
    protected function translateFields(array $fields): array
    {
        $out = [];

        foreach ($fields as $key => $field) {
            $field['label'] = __((string) ($field['label'] ?? $key));

            if (isset($field['desc'])) {
                $field['desc'] = __((string) $field['desc']);
            }

            $options = [];
            foreach ((array) ($field['options'] ?? []) as $optKey => $optText) {
                $options[$optKey] = __((string) $optText);
            }
            $field['options'] = $options;

            $out[$key] = $field;
        }

        return $out;
    }

    /**
     * ⚠️ 绕过 `SettingsService` 的 30 分钟缓存 —— 设置页要看到刚改完的值。
     *
     * @return array<string, string>
     */
    protected function currentValues(): array
    {
        try {
            $rows = Setting::query()->get(['key', 'value']);
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->key] = (string) ($row->value ?? '');
        }

        return $out;
    }
}
