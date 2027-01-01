<?php

namespace App\Admin\Support\Crud;

/** 表单上下文：entity + 派生约束 + label 一次性传给表单组件；⚠️ 下拉 options 不走这里 —— 由 controller 展开成独立视图变量。 */
final class FormData
{
    /**
     * @param  mixed  $entity  Eloquent 模型实例（create 时 null）
     * @param  array<string, string>  $labels  field => 中文 label
     */
    public function __construct(
        public readonly mixed $entity,
        public readonly FormSchema $schema,
        public readonly array $labels = [],
    ) {}

    public function id(): mixed
    {
        return $this->entity?->getKey();
    }

    public function value(string $field): mixed
    {
        if (old($field) !== null) {
            return old($field);
        }

        if ($this->entity === null) {
            return null;
        }

        return $this->entity->{$field} ?? null;
    }

    public function constraintsFor(string $field): array
    {
        return $this->schema->field($field);
    }

    /** 字段中文 label（表单字段组件通过 `@aware` 自动调用）。 */
    public function labelFor(string $field): ?string
    {
        return $this->labels[$field] ?? null;
    }

    public function field(string $name): array
    {
        return [
            'value' => $this->value($name),
            'constraints' => $this->constraintsFor($name),
        ];
    }
}
