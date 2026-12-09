<?php
declare(strict_types=1);

$method = http_method();
$path = $GLOBALS["__route"]["rest"] ?? "";
$db = db();

function formatUser(array $row): array {
    return [
        "id" => (int)$row["id"],
        "username" => (string)$row["username"],
        "is_admin" => (int)$row["is_admin"],
    ];
}

// shared helper for other devs, gets the current user
function current_user(): ?array {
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
    $data = json_body();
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
        send_error(422, "VALIDATION", ["fields" => $errors]);
    }

    $username = trim($username);

    $s = $db -> prepare("SELECT 1 FROM users WHERE username = ?");
    $s -> execute([$username]);
    if ($s -> fetchColumn()) {
        send_error(409, "USERNAME_TAKEN");
    }

    try {
        $s = $db -> prepare("INSERT INTO users (username, password_hash, is_admin) VALUES (?, ?, ?)");
        $s -> execute([$username, password_hash($password, PASSWORD_DEFAULT), $isAdmin]);
    } catch (PDOException $e) {
        // someone else registered before the query executed (integrity constraint violation)
        if ($e -> getCode() === "23000") {
            send_error(409, "USERNAME_TAKEN");
        }
        throw $e;
    }

    send_json(201, [
        "id" => (int)$db -> lastInsertId(),
        "username" => $username,
        "is_admin" => $isAdmin,
    ]);
}

function login(PDO $db): never {
    $data = json_body();
    $username = $data["username"] ?? null;
    $password = $data["password"] ?? null;

    if (!is_string($username) || !is_string($password)) {
        send_error(401, "INVALID_CREDENTIALS");
    }

    $s = $db -> prepare("SELECT id, username, password_hash, is_admin FROM users WHERE username = ?");
    $s -> execute([trim($username)]);
    $row = $s -> fetch();

    // prevent bruteforce by always hashing
    $hash = $row ? $row["password_hash"] : password_hash("dummy", PASSWORD_DEFAULT);
    $ok = password_verify($password, $hash);

    if (!$row || !$ok) {
        send_error(401, "INVALID_CREDENTIALS");
    }

    session_regenerate_id(true);
    $_SESSION["user_id"] = (int)$row["id"];
    $_SESSION["username"] = $row["username"];
    $_SESSION["token"] = bin2hex(random_bytes(16));

    send_json(200, formatUser($row) + ["token" => $_SESSION["token"]]);
}

function logout(): never {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), "", time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
    }
    session_destroy();
    send_json(200, ["ok" => true]);
}

function me(): never {
    $user = current_user();
    if ($user === null) {
        send_error(401, "AUTH_REQUIRED");
    }
    send_json(200, $user);
}

// helpers done

if ($path === "/register" && $method === "POST") {
    register($db);
}

if ($path === "/login" && $method === "POST") {
    login($db);
}

if ($path === "/logout" && $method === "POST") {
    logout();
}

if ($path === "/me" && $method === "GET") {
    me();
}

send_error(404, "NOT_FOUND");
