<?php

namespace App\Admin\Support\Crud;

/** CRUD FormRequest 的场景样板；⚠️ `scenario()` 必须先看 `$forcedScenario` 再看路由参数（漏掉会走错 rules 分支且不报错）。 */
trait HandlesScenario
{
    protected ?string $forcedScenario = null;

    public function setScenario(FormAction $scenario): static
    {
        $this->forcedScenario = $scenario->value;

        return $this;
    }

    public function scenario(): string
    {
        if ($this->forcedScenario !== null) {
            return $this->forcedScenario;
        }

        return $this->route('id') ? FormAction::Update->value : FormAction::Create->value;
    }

    public function isCreate(): bool
    {
        return $this->scenario() === FormAction::Create->value;
    }
}
