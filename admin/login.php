<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/admin_auth.php';

use App\Security\AdminAuthenticator;
startAdminSession();
if (isAdminAuthenticated()) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $now = time();
    if (!verifyAdminCsrf()) {
        $error = 'Sessão inválida. Atualize a página e tente novamente.';
    } elseif (!empty($_SESSION['admin_lock_until']) && $now < (int)$_SESSION['admin_lock_until']) {
        $error = 'Muitas tentativas. Aguarde alguns minutos e tente novamente.';
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ((new AdminAuthenticator())->authenticate($username, $password)) {
            (new AdminAuthenticator())->beginAuthenticatedSession();
            header('Location: index.php');
            exit;
        }
        $_SESSION['admin_failed_attempts'] = (int)($_SESSION['admin_failed_attempts'] ?? 0) + 1;
        if ($_SESSION['admin_failed_attempts'] >= 5) {
            $_SESSION['admin_lock_until'] = $now + 300;
            $_SESSION['admin_failed_attempts'] = 0;
        }
        $error = 'Acesso ou senha incorretos.';
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Entrar no Admin — GÁS FACIL</title>
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-extras.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-extras.css') ?>">
    <link rel="stylesheet" href="../assets/css/brand.css?v=<?= filemtime(__DIR__ . '/../assets/css/brand.css') ?>">
</head>
<body class="admin-login-page">
    <main class="login-card">
        <a class="admin-brand" href="../index.php"><span class="gas-logo" aria-hidden="true"><i></i></span><span class="admin-brand-name">GÁS <strong>FACIL</strong></span></a>
        <p class="admin-kicker">ÁREA RESTRITA</p>
        <h1>Acesso administrativo</h1>
        <p class="muted">Entre para controlar preços e acompanhar os pedidos.</p>
        <?php if ($error !== ''): ?><div class="admin-alert" role="alert"><?= h($error) ?></div><?php endif; ?>
        <form method="post" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>">
            <label>Acesso<input name="username" type="text" autocomplete="username" required autofocus maxlength="60"></label>
            <label>Senha<input name="password" type="password" autocomplete="current-password" required maxlength="200"></label>
            <button class="admin-button" type="submit">Entrar no painel <span>→</span></button>
        </form>
        <a class="back-link" href="../index.php">← Voltar à loja</a>
    </main>
</body>
</html>