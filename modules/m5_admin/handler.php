<?php
declare(strict_types=1);

require_once __DIR__ . "/../../src/db.php";

$method = $_SERVER["REQUEST_METHOD"];
$path = rtrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH) ?: "/", "/");
$db = db();

function respond(int $status, array $data): never {
    http_response_code($status);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function adminCheck(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    $userID = $_SESSION["user_id"] ?? null;
    if ($userID !== null) {
        $s = db() -> prepare("SELECT is_admin FROM users WHERE id = ?");
        $s->execute([$userID]);
        $row = $s -> fetch();
        if ($row && (int)$row["is_admin"] === 1) {
            return;
        }
    }
    respond(403, ["error" => "FORBIDDEN"]);
}

function getBody(): array {
    $data = json_decode(file_get_contents("php://input") ?: "", true);
    return is_array($data) ? $data : [];
}

function formatProduct(array $row): array {
    return [
        "id" => (int)$row["id"],
        "category_id" => (int)$row["category_id"],
        "name" => (string)$row["name"],
        "price" => (float)$row["price"],
        "stock" => (int)$row["stock"],
    ];
}

function findProduct(PDO $db, int $id): ?array {
    $s = $db -> prepare("SELECT id, category_id, name, price, stock FROM products WHERE id = ?");
    $s->execute([$id]);
    $row = $s -> fetch();
    return $row ? formatProduct($row) : null;
}

function validateProduct(PDO $db, array $data): array {
    $errors = [];
    $clean = [];

    $categoryID = $data["category_id"] ?? null;
    if ($categoryID === null) {
        $errors["category_id"] = "required";
    } elseif (!is_int($categoryID) || $categoryID < 1) {
        $errors["category_id"] = "invalid";
    } else {
        $s = $db -> prepare("SELECT 1 FROM categories WHERE id = ?");
        $s -> execute([$categoryID]);
        if ($s -> fetchColumn()) {
            $clean["category_id"] = $categoryID;
        } else {
            $errors["category_id"] = "invalid";
        }
    }

    $name = $data["name"] ?? null;
    if (!is_string($name) || trim($name) === "") {
        $errors["name"] = "required";
    } elseif (mb_strlen(trim($name)) > 255) {
        $errors["name"] = "too_long";
    } else {
        $clean["name"] = trim($name);
    }

    $price = $data["price"] ?? null;
    if ($price === null) {
        $errors["price"] = "required";
    } elseif ((!is_int($price) && !is_float($price)) || $price < 0) {
        $errors["price"] = "invalid";
    } else {
        $clean["price"] = round((float)$price, 2);
    }

    $stock = $data["stock"] ?? null;
    if ($stock === null) {
        $errors["stock"] = "required";
    } else if (!is_int($stock) || $stock < 0) {
        $errors["stock"] = "invalid";
    } else {
        $clean["stock"] = $stock;
    }

    return [$clean, $errors];
}

function createProduct(PDO $db): never {
    [$product, $errors] = validateProduct($db, getBody());
    if ($errors) {
        respond(422, ["error" => "VALIDATION", "fields" => $errors]);
    }

    $s = $db -> prepare("INSERT INTO products (category_id, name, price, stock) VALUES (?, ?, ?, ?)");
    $s -> execute([$product["category_id"], $product["name"], $product["price"], $product["stock"]]);
    respond(201, findProduct($db, (int)$db->lastInsertId()));
}

function updateProduct(PDO $db, int $id): never {
    if (findProduct($db, $id) === null) {
        respond(404, ["error" => "NOT_FOUND"]);
    }

    [$product, $errors] = validateProduct($db, getBody());
    if ($errors) {
        respond(422, ["error" => "VALIDATION", "fields" => $errors]);
    }

    $s = $db -> prepare("UPDATE products SET category_id = ?, name = ?, price = ?, stock = ? WHERE id = ?");
    $s -> execute([$product["category_id"], $product["name"], $product["price"], $product["stock"], $id]);
    respond(200, findProduct($db, $id));
}

function deleteProduct(PDO $db, int $id): never {
    if (findProduct($db, $id) === null) {
        respond(404, ["error" => "NOT_FOUND"]);
    }

    try {
        $s = $db -> prepare("DELETE FROM products WHERE id = ?");
        $s -> execute([$id]);
    } catch (PDOException $e) {
        // foreign key handling (order might have this)
        if ($e -> getCode() === "23000") {
            respond(409, ["error" => "CONFLICT"]);
        }
        throw $e;
    }
    respond(200, ["deleted" => true]);
}

function sendSalesReport(PDO $db): never {
    $rows = $db -> query("SELECT order_id, user_id, total, created_at FROM v_sales ORDER BY created_at DESC, order_id DESC")->fetchAll();

    $revenue = 0.0;
    $data = [];
    foreach ($rows as $row) {
        $total = (float)$row["total"];
        $revenue += $total;
        $data[] = [
            "order_id" => (int)$row["order_id"],
            "user_id" => (int)$row["user_id"],
            "total" => $total,
            "created_at" => $row["created_at"],
        ];
    }

    respond(200, ["data" => $data, "revenue" => round($revenue, 2)]);
}

// helpers done

adminCheck();

if ($path === "/api/admin/products" && $method === "POST") {
    createProduct($db);
}

if (preg_match("#^/api/admin/products/(\d+)$#", $path, $m)) {
    $id = (int)$m[1];
    if ($method === "PUT") {
        updateProduct($db, $id);
    }

    if ($method === "DELETE") {
        deleteProduct($db, $id);
    }
}

if ($path === "/api/admin/reports/sales" && $method === "GET") {
    sendSalesReport($db);
}

respond(404, ["error" => "NOT_FOUND"]);
