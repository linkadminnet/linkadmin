<?php

namespace App\Admin\Support\Crud;

use App\Common\Helpers\RegexPattern;

/**
 * FormRequest → 派生前端 HTML5 约束（rules() → schema() 返回 FormSchema 值对象）：'required|min:2' → ['required'=>true, 'minlength'=>2]；'email:rfc' → ['type'=>'email']
 */
trait HasFieldConstraints
{
    /** 整张表推导成 FormSchema 值对象，给 view 一次性透传。 */
    public function schema(): FormSchema
    {
        return new FormSchema($this->allFieldHtmlConstraints());
    }

    /**
     * 单字段派生 HTML5 约束。
     *
     * @param  array<string, mixed>|null  $rules  已取好的 `rules()` 全量（省一次重跑）；null = 自己取
     */
    public function fieldHtmlConstraints(string $field, ?array $rules = null): array
    {
        $rawRules = ($rules ?? $this->rules())[$field] ?? [];

        // ⚠️ 拆 ['required', 'string', 'min:2|max:64'] 双写法；rules() 混入的 Closure / Rule 对象跳过（无 HTML5 等价物，(string) 强转会抛）；不能直接 explode('|') —— 正则参数里的 `|` 是「或」不是分隔符（半截正则 → 前端拼出非法正则 → Parsley 初始化抛异常）→ 拆分交给 RegexPattern::splitRules()。
        $pieces = [];
        foreach ((array) $rawRules as $r) {
            if (! is_string($r)) {
                continue;
            }
            foreach (RegexPattern::splitRules($r) as $p) {
                $pieces[] = $p;
            }
        }

        $has = fn (string $name) => (bool) array_filter(
            $pieces,
            fn ($r) => $r === $name || str_starts_with($r, $name.':')
        );

        $extractInt = function (string $name) use ($pieces) {
            foreach ($pieces as $r) {
                if (preg_match('/^'.preg_quote($name, '/').':([-\d,]+)/', $r, $m)) {
                    return (int) explode(',', $m[1])[0];
                }
            }

            return null;
        };

        $regex = null;
        foreach ($pieces as $r) {
            // ⚠️ HTML5 的 pattern 是**隐式整串匹配** → 只有「两端锚定」的正则才等价（见 RegexPattern::forHtml()）。
            $html = RegexPattern::forHtml($r);
            if ($html !== null) {
                $regex = $html;
            }
        }

        $type = 'text';
        if ($has('email')) {
            $type = 'email';
        } elseif ($has('url')) {
            $type = 'url';
        } elseif ($has('integer') || $has('numeric')) {
            $type = 'number';
        } elseif ($has('file') || $has('image')) {
            $type = 'file';
        }

        $isText = in_array($type, ['text', 'email', 'url', 'password', 'tel', 'textarea'], true);

        return [
            'required' => $has('required') && ! $has('nullable'),
            'type' => $type,
            'minlength' => $isText ? $extractInt('min') : null,
            'maxlength' => $isText ? $extractInt('max') : null,
            'min' => $type === 'number' ? $extractInt('min') : null,
            'max' => $type === 'number' ? $extractInt('max') : null,
            'step' => $type === 'number' ? ($has('integer') ? 1 : 'any') : null,
            'pattern' => $regex,
            'accept' => $type === 'file' ? $this->extractAccept($pieces) : null,
            'options' => $this->extractOptions($pieces),
            '_rules' => $pieces,
        ];
    }

    /** 全部字段一次拿（`rules()` 只跑一次 —— 它不是纯函数，逐字段重跑会拿到不同场景的规则）。 */
    public function allFieldHtmlConstraints(): array
    {
        $rules = $this->rules();

        $out = [];
        foreach (array_keys($rules) as $field) {
            $out[$field] = $this->fieldHtmlConstraints($field, $rules);
        }

        return $out;
    }

    /** mimes:ext1,ext2 / mimetypes:type1,type2 → accept。 */
    private function extractAccept(array $pieces): ?string
    {
        $mimeMap = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png', 'webp' => 'image/webp',
            'gif' => 'image/gif', 'svg' => 'image/svg+xml',
            'csv' => 'text/csv', 'txt' => 'text/plain',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
        ];

        foreach ($pieces as $r) {
            if (str_starts_with($r, 'mimetypes:')) {
                $types = array_unique(array_map('trim', explode(',', substr($r, strlen('mimetypes:')))));

                return implode(',', $types);
            }
            if (str_starts_with($r, 'mimes:')) {
                $exts = array_map('trim', explode(',', substr($r, strlen('mimes:'))));
                $mimes = [];
                foreach ($exts as $e) {
                    $mime = $mimeMap[$e] ?? null;
                    if ($mime) {
                        $mimes[$mime] = true;
                    }
                }

                return implode(',', array_keys($mimes));
            }
        }

        return null;
    }

    /** in:a,b,c → options（兜底；业务方用 FormRequest override 提供中文 label）。 */
    private function extractOptions(array $pieces): ?array
    {
        foreach ($pieces as $r) {
            if (preg_match('/^in:(.+)$/', $r, $m)) {
                $values = array_map('trim', explode(',', $m[1]));

                return array_combine($values, $values);
            }
        }

        return null;
    }
}
