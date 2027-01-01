{{-- ⚠️ 开关只渲染控件本体（标题 / 说明由外层行栅格给），与其它字段同一套栅格 → 标题排版（110px 列右对齐 + 冒号）与其它配置项完全一致；
     padding-top 8px 是让开关本体与标题文字同一行；hidden 的 0 由 [x-form.switch] 自带（保证「关」也提交）。 --}}
<x-form.switch
    :name="$name"
    :value="$value"
    class="pt-2"
/>
