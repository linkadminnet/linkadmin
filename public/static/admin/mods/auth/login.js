/*!
 * login.js —— admin/login 占位 mod。提交 / 422 渲染 / success 跳转全部交给 form.js autoBind。
 * 本 mod 仅挂空 index()，供后续扩展（Google 登录按钮 / 第三方 OAuth / 密码强度等）
 */

export default {
    /** action = 'index' —— 由 Admin.boot() 自动派发(/admin/login)。 */
    index() {
        // form.js 已自动接管本 form(无需手动 bind)。
    },
};
