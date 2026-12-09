<?php
declare(strict_types=1);

require_once __DIR__ . "/../../src/db.php";

$method = $_SERVER["REQUEST_METHOD"];
$path = rtrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH) ?: "/", "/");
$db = db();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function respond(int $status, array $data): never {
    http_response_code($status);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function getBody(): array {
    $data = json_decode(file_get_contents("php://input") ?: "", true);
    return is_array($data) ? $data : [];
}

function formatUser(array $row): array {
    return [
        "id" => (int)$row["id"],
        "username" => (string)$row["username"],
        "is_admin" => (int)$row["is_admin"],
    ];
}

// shared helper for other devs, gets the current user
function current_user(): ?array {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $userId = $_SESSION["user_id"] ?? null;
    if ($userId === null) {
        return null;
    }
    $s = db() -> prepare("SELECT id, username, is_admin FROM users WHERE id = ?");
    $s -> execute([$userId]);
    $row = $s -> fetch();
    return $row ? formatUser($row) : null;
}

function register(PDO $db): never {
    $data = getBody();
    $errors = [];

    $username = $data["username"] ?? null;
    if (!is_string($username) || trim($username) === "") {
        $errors["username"] = "required";
    } elseif (mb_strlen(trim($username)) > 50) {
        $errors["username"] = "too_long";
    }

    $password = $data["password"] ?? null;
    if (!is_string($password) || $password === "") {
        $errors["password"] = "required";
    }

    // optional, defaults to 0
    $isAdmin = 0;
    if (array_key_exists("is_admin", $data)) {
        $v = $data["is_admin"];
        if ($v === 0 || $v === 1 || $v === true || $v === false) {
            $isAdmin = (int)$v;
        } else {
            $errors["is_admin"] = "invalid";
        }
    }

    if ($errors) {
        respond(422, ["error" => "VALIDATION", "fields" => $errors]);
    }

    $username = trim($username);

    $s = $db -> prepare("SELECT 1 FROM users WHERE username = ?");
    $s -> execute([$username]);
    if ($s -> fetchColumn()) {
        respond(409, ["error" => "USERNAME_TAKEN"]);
    }

    try {
        $s = $db -> prepare("INSERT INTO users (username, password_hash, is_admin) VALUES (?, ?, ?)");
        $s -> execute([$username, password_hash($password, PASSWORD_DEFAULT), $isAdmin]);
    } catch (PDOException $e) {
        // someone else registered before the query executed (integrity constraint violation)
        if ($e -> getCode() === "23000") {
            respond(409, ["error" => "USERNAME_TAKEN"]);
        }
        throw $e;
    }

    respond(201, [
        "id" => (int)$db -> lastInsertId(),
        "username" => $username,
        "is_admin" => $isAdmin,
    ]);
}

function login(PDO $db): never {
    $data = getBody();
    $username = $data["username"] ?? null;
    $password = $data["password"] ?? null;

    if (!is_string($username) || !is_string($password)) {
        respond(401, ["error" => "INVALID_CREDENTIALS"]);
    }

    $s = $db -> prepare("SELECT id, username, password_hash, is_admin FROM users WHERE username = ?");
    $s -> execute([trim($username)]);
    $row = $s -> fetch();

    // prevent bruteforce by always hashing
    $hash = $row ? $row["password_hash"] : password_hash("dummy", PASSWORD_DEFAULT);
    $ok = password_verify($password, $hash);

    if (!$row || !$ok) {
        respond(401, ["error" => "INVALID_CREDENTIALS"]);
    }

    session_regenerate_id(true);
    $_SESSION["user_id"] = (int)$row["id"];
    $_SESSION["username"] = $row["username"];
    $_SESSION["token"] = bin2hex(random_bytes(16));

    respond(200, formatUser($row) + ["token" => $_SESSION["token"]]);
}

function logout(): never {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), "", time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
    }
    session_destroy();
    respond(200, ["ok" => true]);
}

function me(): never {
    $user = current_user();
    if ($user === null) {
        respond(401, ["error" => "AUTH_REQUIRED"]);
    }
    respond(200, $user);
}

// helpers done

if ($path === "/api/auth/register" && $method === "POST") {
    register($db);
}
if ($path === "/api/auth/login" && $method === "POST") {
    login($db);
}
if ($path === "/api/auth/logout" && $method === "POST") {
    logout();
}
if ($path === "/api/auth/me" && $method === "GET") {
    me();
}

respond(404, ["error" => "NOT_FOUND"]);
