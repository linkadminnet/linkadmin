<?php

namespace App\Admin\Support\Crud;

/** 表单字段约束值对象 —— FormRequest::rules() 经 HasFieldConstraints 推导成 HTML5 attr 数组；不可变（offsetSet / offsetUnset 抛异常）。 */
final class FormSchema implements \ArrayAccess, \Countable, \IteratorAggregate
{
    /** @param array<string, array<string, mixed>> $fields */
    public function __construct(public readonly array $fields = []) {}

    /** 单字段约束（不存在返空 array）。 */
    public function field(string $name): array
    {
        return $this->fields[$name] ?? [];
    }

    /** 整张表（调试 / 文档生成用）。 */
    public function all(): array
    {
        return $this->fields;
    }

    public function count(): int
    {
        return count($this->fields);
    }

    public function getIterator(): \Generator
    {
        yield from $this->fields;
    }

    // ArrayAccess — 让 Blade 里写 $schema['nickname'] 工作
    public function offsetExists($offset): bool
    {
        return isset($this->fields[$offset]);
    }

    public function offsetGet($offset): mixed
    {
        return $this->fields[$offset] ?? null;
    }

    public function offsetSet($offset, $value): void
    {
        throw new \LogicException('FormSchema 是不可变值对象，不能修改');
    }

    public function offsetUnset($offset): void
    {
        throw new \LogicException('FormSchema 是不可变值对象，不能修改');
    }

    // __get — 让 Blade 里写 $schema->nickname 工作
    public function __get(string $name): mixed
    {
        return $this->fields[$name] ?? null;
    }
}
