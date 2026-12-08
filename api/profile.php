<?php
/**
 * SavePoint - Gerenciamento de Perfil e Upload de Foto
 * Backend PHP 8+ com PDO e Armazenamento Local de Arquivos
 */

require_once __DIR__ . '/config.php';

$userId = requireAuth();
$db = getDB();

// ----------------------------------------------------
// 1. CONSULTA DE PERFIL (GET)
// ----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->prepare("SELECT id, name, email, bio, avatar_url, security_question, created_at FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        jsonResponse(['success' => false, 'error' => 'Usuário não encontrado.'], 404);
    }

    jsonResponse(['success' => true, 'profile' => $user]);
}

// ----------------------------------------------------
// 2. EXCLUSÃO DA PRÓPRIA CONTA (POST ?action=delete)
// ----------------------------------------------------
$action = $_GET['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete') {
    $data = getRequestData();
    $password = $data['password'] ?? '';
    $securityAnswer = trim($data['security_answer'] ?? '');

    if (empty($password) || empty($securityAnswer)) {
        jsonResponse(['success' => false, 'error' => 'Informe sua senha e resposta de segurança para excluir a conta.'], 400);
    }

    $stmtUser = $db->prepare("SELECT password, security_answer FROM users WHERE id = ?");
    $stmtUser->execute([$userId]);
    $user = $stmtUser->fetch();

    if (!$user || !password_verify($password, $user['password'])) {
        jsonResponse(['success' => false, 'error' => 'Senha incorreta.'], 401);
    }

    if (empty($user['security_answer']) || !password_verify(mb_strtolower($securityAnswer, 'UTF-8'), $user['security_answer'])) {
        jsonResponse(['success' => false, 'error' => 'Resposta de segurança incorreta.'], 401);
    }

    $stmtDel = $db->prepare("DELETE FROM users WHERE id = ?");
    $stmtDel->execute([$userId]);
    session_unset();
    session_destroy();
    jsonResponse(['success' => true, 'message' => 'Conta excluída com sucesso.']);
}

// ----------------------------------------------------
// 2.5. ALTERAÇÃO DE SENHA NO PERFIL (POST ?action=change-password)
// ----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'change-password') {
    $data = getRequestData();
    $currentPassword = $data['current_password'] ?? '';
    $newPassword = $data['new_password'] ?? '';

    if (empty($currentPassword) || empty($newPassword)) {
        jsonResponse(['success' => false, 'error' => 'Informe a senha atual e a nova senha.'], 400);
    }

    if (strlen($newPassword) < 8 || !preg_match('/[A-Z]/', $newPassword) || !preg_match('/[a-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
        jsonResponse(['success' => false, 'error' => 'A nova senha deve ter no mínimo 8 caracteres, incluindo letra maiúscula, minúscula e número.'], 400);
    }

    $stmtUser = $db->prepare("SELECT password FROM users WHERE id = ?");
    $stmtUser->execute([$userId]);
    $user = $stmtUser->fetch();

    if (!$user || !password_verify($currentPassword, $user['password'])) {
        jsonResponse(['success' => false, 'error' => 'Senha atual incorreta.'], 401);
    }

    $hashedNew = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmtUpd = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
    $stmtUpd->execute([$hashedNew, $userId]);

    jsonResponse(['success' => true, 'message' => 'Senha alterada com sucesso!']);
}

// ----------------------------------------------------
// 3. ATUALIZAÇÃO DE PERFIL E AVATAR (POST)
// ----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = getRequestData();

    $name = trim($data['name'] ?? '');
    $bio = trim($data['bio'] ?? '');
    $incomingAvatar = trim($data['avatar_url'] ?? ($data['avatar'] ?? ''));

    if (empty($name)) {
        jsonResponse(['success' => false, 'error' => 'O nome de exibição é obrigatório.'], 400);
    }

    // Busca dados atuais do usuário
    $stmtCurrent = $db->prepare("SELECT avatar_url FROM users WHERE id = ?");
    $stmtCurrent->execute([$userId]);
    $currentUser = $stmtCurrent->fetch();
    $avatarUrl = $currentUser['avatar_url'] ?? '';

    $uploadDir = __DIR__ . '/../uploads/avatars';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    // Caso A: Arquivo enviado via formulário tradicional ($_FILES)
    if (isset($_FILES['avatar']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['avatar'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif'
        ];

        if (!isset($allowedMimes[$mime])) {
            jsonResponse(['success' => false, 'error' => 'Formato de imagem não suportado. Use JPG, PNG, WebP ou GIF.'], 400);
        }

        $ext = $allowedMimes[$mime];
        $filename = "avatar_{$userId}_" . time() . "_{$ext}";
        $targetPath = $uploadDir . '/' . $filename;

        if (move_uploaded_file($file['tmp_name'], $targetPath)) {
            $avatarUrl = 'uploads/avatars/' . $filename;
        }
    }
    // Caso B: Imagem enviada em Base64 pelo Canvas
    elseif (!empty($incomingAvatar) && preg_match('/^data:image\/(\w+);base64,/', $incomingAvatar, $matches)) {
        $type = strtolower($matches[1]);
        $base64Data = substr($incomingAvatar, strpos($incomingAvatar, ',') + 1);
        $decoded = base64_decode($base64Data);

        if ($decoded !== false) {
            $ext = ($type === 'png' || $type === 'webp' || $type === 'gif') ? $type : 'jpg';
            $filename = "avatar_{$userId}_" . time() . ".{$ext}";
            $targetPath = $uploadDir . '/' . $filename;

            if (file_put_contents($targetPath, $decoded) !== false) {
                $avatarUrl = 'uploads/avatars/' . $filename;
            }
        }
    }
    // Caso C: URL externa ou predefinição (ex: Dicebear)
    elseif (!empty($incomingAvatar)) {
        $avatarUrl = $incomingAvatar;
    }

    // Salva alterações no banco de dados
    $stmtUpdate = $db->prepare("
        UPDATE users 
        SET name = ?, bio = ?, avatar_url = ?, updated_at = CURRENT_TIMESTAMP 
        WHERE id = ?
    ");
    $stmtUpdate->execute([$name, $bio, $avatarUrl, $userId]);

    // Retorna perfil atualizado
    $stmtGet = $db->prepare("SELECT id, name, email, bio, avatar_url, created_at FROM users WHERE id = ?");
    $stmtGet->execute([$userId]);
    $updatedUser = $stmtGet->fetch();

    jsonResponse([
        'success' => true,
        'message' => 'Perfil atualizado com sucesso!',
        'profile' => $updatedUser
    ]);
}

jsonResponse(['error' => 'Método inválido.'], 405);

