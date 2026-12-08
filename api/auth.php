<?php
/**
 * SavePoint - Autenticação de Usuários (Login, Cadastro, Sessão e Logout)
 * Backend PHP 8+ com Sessions e Hash Seguro
 */

require_once __DIR__ . '/config.php';

$data = getRequestData();
$action = $_GET['action'] ?? ($data['action'] ?? '');
$db = getDB();

// ----------------------------------------------------
// 1. CHECAGEM DE SESSÃO ATIVA (ME / GET SESSION)
// ----------------------------------------------------
if ($action === 'session' || $action === 'me' || ($_SERVER['REQUEST_METHOD'] === 'GET' && empty($action))) {
    $userId = getCurrentUserId();
    if (!$userId) {
        jsonResponse([
            'authenticated' => false,
            'user' => null
        ]);
    }

    $stmt = $db->prepare("SELECT id, name, email, bio, avatar_url, created_at FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        // Usuário pode ter sido removido do banco
        session_unset();
        session_destroy();
        jsonResponse([
            'authenticated' => false,
            'user' => null
        ]);
    }

    jsonResponse([
        'authenticated' => true,
        'user' => $user
    ]);
}

// ----------------------------------------------------
// 2. CADASTRO DE NOVO USUÁRIO (REGISTER)
// ----------------------------------------------------
if ($action === 'register') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'error' => 'Método inválido.'], 405);
    }

    $data = getRequestData();
    $name = trim($data['name'] ?? '');
    $email = trim(strtolower($data['email'] ?? ''));
    $password = $data['password'] ?? '';
    $securityQuestion = trim($data['security_question'] ?? '');
    $securityAnswer = trim($data['security_answer'] ?? '');

    if (empty($name) || strlen($name) < 2) {
        jsonResponse(['success' => false, 'error' => 'Por favor, informe um nome válido (mínimo 2 caracteres).'], 400);
    }

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse(['success' => false, 'error' => 'Por favor, informe um e-mail válido.'], 400);
    }

    if (empty($password) || strlen($password) < 8 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        jsonResponse(['success' => false, 'error' => 'A senha deve ter no mínimo 8 caracteres, incluindo letra maiúscula, minúscula e número.'], 400);
    }

    if (empty($securityQuestion) || empty($securityAnswer)) {
        jsonResponse(['success' => false, 'error' => 'Informe uma pergunta e resposta de segurança.'], 400);
    }

    // Verifica se e-mail já existe
    $stmtCheck = $db->prepare("SELECT id FROM users WHERE LOWER(email) = ?");
    $stmtCheck->execute([$email]);
    if ($stmtCheck->fetch()) {
        jsonResponse(['success' => false, 'error' => 'Este e-mail já está cadastrado no sistema.'], 409);
    }

    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
    $hashedAnswer = password_hash(mb_strtolower($securityAnswer, 'UTF-8'), PASSWORD_DEFAULT);
    $defaultAvatar = "https://api.dicebear.com/7.x/bottts/svg?seed=" . urlencode($name);

    $stmtInsert = $db->prepare("
        INSERT INTO users (name, email, password, bio, avatar_url, security_question, security_answer)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtInsert->execute([$name, $email, $hashedPassword, '', $defaultAvatar, $securityQuestion, $hashedAnswer]);

    $newUserId = (int)$db->lastInsertId();
    $_SESSION['user_id'] = $newUserId;

    jsonResponse([
        'success' => true,
        'message' => 'Conta criada com sucesso!',
        'user' => [
            'id' => $newUserId,
            'name' => $name,
            'email' => $email,
            'bio' => '',
            'avatar_url' => $defaultAvatar
        ]
    ], 201);
}

// ----------------------------------------------------
// 3. LOGIN DE USUÁRIO (LOGIN)
// ----------------------------------------------------
if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'error' => 'Método inválido.'], 405);
    }

    $data = getRequestData();
    $email = trim(strtolower($data['email'] ?? ''));
    $password = $data['password'] ?? '';
    $securityQuestion = trim($data['security_question'] ?? '');
    $securityAnswer = trim($data['security_answer'] ?? '');

    if (empty($email) || empty($password)) {
        jsonResponse(['success' => false, 'error' => 'Informe o e-mail e a senha.'], 400);
    }

    $stmt = $db->prepare("SELECT id, name, email, password, bio, avatar_url FROM users WHERE LOWER(email) = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password'])) {
        jsonResponse(['success' => false, 'error' => 'E-mail ou senha inválidos.'], 401);
    }

    $_SESSION['user_id'] = (int)$user['id'];

    unset($user['password']);
    jsonResponse([
        'success' => true,
        'message' => 'Login realizado com sucesso!',
        'user' => $user
    ]);
}

// ----------------------------------------------------
// 4. LOGOUT (SAIR DA CONTA)
// ----------------------------------------------------
if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();

    jsonResponse([
        'success' => true,
        'message' => 'Você saiu da sua conta com sucesso.'
    ]);
}

// ----------------------------------------------------
// 5. BUSCAR PERGUNTA DE SEGURANÇA (ESQUECI A SENHA)
// ----------------------------------------------------
if ($action === 'forgot-question') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'error' => 'Método inválido.'], 405);
    }

    $data = getRequestData();
    $email = trim(strtolower($data['email'] ?? ''));

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse(['success' => false, 'error' => 'Informe um e-mail válido.'], 400);
    }

    $stmt = $db->prepare("SELECT security_question FROM users WHERE LOWER(email) = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || empty($user['security_question'])) {
        jsonResponse(['success' => false, 'error' => 'Nenhuma pergunta de segurança encontrada para este e-mail.'], 404);
    }

    jsonResponse([
        'success' => true,
        'security_question' => $user['security_question']
    ]);
}

// ----------------------------------------------------
// 6. REDEFINIR SENHA VIA PERGUNTA DE SEGURANÇA
// ----------------------------------------------------
if ($action === 'reset-password') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'error' => 'Método inválido.'], 405);
    }

    $data = getRequestData();
    $email = trim(strtolower($data['email'] ?? ''));
    $securityAnswer = trim($data['security_answer'] ?? '');
    $newPassword = $data['new_password'] ?? '';

    if (empty($email) || empty($securityAnswer) || empty($newPassword)) {
        jsonResponse(['success' => false, 'error' => 'Preencha todos os campos obrigatórios.'], 400);
    }

    if (strlen($newPassword) < 8 || !preg_match('/[A-Z]/', $newPassword) || !preg_match('/[a-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
        jsonResponse(['success' => false, 'error' => 'A nova senha deve ter no mínimo 8 caracteres, incluindo letra maiúscula, minúscula e número.'], 400);
    }

    $stmt = $db->prepare("SELECT id, security_answer FROM users WHERE LOWER(email) = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || empty($user['security_answer']) || !password_verify(mb_strtolower($securityAnswer, 'UTF-8'), $user['security_answer'])) {
        jsonResponse(['success' => false, 'error' => 'Resposta de segurança incorreta.'], 401);
    }

    $hashedNew = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmtUpd = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
    $stmtUpd->execute([$hashedNew, $user['id']]);

    jsonResponse([
        'success' => true,
        'message' => 'Senha redefinida com sucesso! Faça login com a nova senha.'
    ]);
}

jsonResponse(['error' => 'Ação não reconhecida.'], 400);
