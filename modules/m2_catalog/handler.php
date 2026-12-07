<?php
declare(strict_types=1);

$rest = $GLOBALS['__route']['rest'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$pdo = db();

function formatProduct($row)
{
    return [
        'id' => (int)$row['id'],
        'category_id' => (int)$row['category_id'],
        'name' => $row['name'],
        'price' => (float)$row['price'],
        'stock' => (int)$row['stock']
    ];
}

if ($method == 'GET' && $rest == '/products') {
    $sql = "SELECT * FROM products";
    $conditions = [];

    $cat = $_GET['category_id'] ?? '';
    $q = $_GET['q'] ?? '';
    if (!is_string($q)) {
        $q = '';
    }
    $q = trim($q);

    if (is_numeric($cat)) {
        $conditions[] = "category_id = :cat";
    }
    if ($q != '') {
        $conditions[] = "LOWER(name) LIKE :q";
    }

    if (count($conditions) > 0) {
        $sql .= " WHERE " . implode(" AND ", $conditions);
    }
    $sql .= " ORDER BY id";

    $statement = $pdo->prepare($sql);
    if (is_numeric($cat)) {
        $statement->bindValue(':cat', (int)$cat);
    }
    if ($q != '') {
        $statement->bindValue(':q', '%' . strtolower($q) . '%');
    }
    $statement->execute();

    $products = [];
    while ($row = $statement->fetch()) {
        $products[] = formatProduct($row);
    }
    send_json(200, ['data' => $products]);
}

if ($method == 'GET' && preg_match('/^\/products\/(\d+)$/', $rest, $matches)) {
    $sql = "SELECT * FROM products WHERE id = :id";
    $statement = $pdo->prepare($sql);
    $statement->bindValue(':id', (int)$matches[1]);
    $statement->execute();
    $product = $statement->fetch();

    if (!$product) {
        send_error(404, 'NOT_FOUND');
    }
    send_json(200, formatProduct($product));
}

if ($method == 'GET' && $rest == '/categories') {
    $sql = "SELECT id, name FROM categories ORDER BY id";
    $result = $pdo->query($sql);

    $categories = [];
    while ($row = $result->fetch()) {
        $categories[] = [
            'id' => (int)$row['id'],
            'name' => $row['name']
        ];
    }
    send_json(200, ['data' => $categories]);
}

send_error(404, 'NOT_FOUND');
