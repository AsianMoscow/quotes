<?php
/**
 * Вход администратора.
 *
 * @var string $csrf
 * @var string|null $error
 * @var string $login
 */
$error = $error ?? null;
$login = (string) ($login ?? '');
?>
<section class="auth-wrap" aria-labelledby="login-heading">
    <div class="auth-card">
        <h1 id="login-heading">Вход для администратора</h1>
        <p class="auth-hint">Модерация цитат Quotes. Доступ только для персонала.</p>
        <?php if ($error !== null && $error !== ''): ?>
            <div class="form-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" action="/admin/login/" class="auth-form">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <label class="field">
                <span class="field-label">Логин</span>
                <input type="text" name="login" value="<?= e($login) ?>" maxlength="50" required autocomplete="username" autofocus>
            </label>
            <label class="field">
                <span class="field-label">Пароль</span>
                <input type="password" name="password" maxlength="200" required autocomplete="current-password">
            </label>
            <button type="submit" class="btn btn-primary btn-block">Войти</button>
        </form>
        <p class="auth-note">Администратора создаёт или сбрасывает пароль владелец сервера командой <code>php bin/create-admin.php</code>.</p>
    </div>
</section>
