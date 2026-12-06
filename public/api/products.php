<?php
declare(strict_types=1);

/**
 * ITCS333 A5 — Products CRUD API using PDO prepared statements.
 */

header('Content-Type: application/json');

require_once __DIR__ . '/../../src/db.php';

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function json_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function parse_positive_int(mixed $value): ?int
{
    if (!is_scalar($value) || is_bool($value)) {
        return null;
    }
    $str = trim((string) $value);
    if ($str === '' || !preg_match('/^\d+$/', $str)) {
        return null;
    }
    $num = (int) $str;
    return $num > 0 ? $num : null;
}

function read_json_payload(): ?array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function validate_product(array $input, bool $requireAll): array
{
    $errors = [];
    $clean = [];

    // name: required on create (or if provided on update), 1..100 chars
    if ($requireAll || array_key_exists('name', $input)) {
        if (!array_key_exists('name', $input) || !is_string($input['name'])) {
            $errors['name'] = 'Name is required and must be a string (1-100 chars).';
        } else {
            $name = trim($input['name']);
            $length = mb_strlen($name, 'UTF-8');
            if ($length < 1 || $length > 100) {
                $errors['name'] = 'Name must be between 1 and 100 characters.';
            } else {
                $clean['name'] = $name;
            }
        }
    }

    // price: required on create (or if provided on update), number >= 0
    if ($requireAll || array_key_exists('price', $input)) {
        $rawPrice = $input['price'] ?? null;
        $isNumber = is_int($rawPrice)
            || is_float($rawPrice)
            || (is_string($rawPrice) && is_numeric(trim($rawPrice)));

        if (is_bool($rawPrice) || !$isNumber) {
            $errors['price'] = 'Price is required and must be a number >= 0.';
        } else {
            $price = (float) $rawPrice;
            if (!is_finite($price) || $price < 0) {
                $errors['price'] = 'Price must be a number >= 0.';
            } else {
                $clean['price'] = $price;
            }
        }
    }

    // stock: optional int >= 0 (default 0 on create)
    if (array_key_exists('stock', $input) && $input['stock'] !== null) {
        $rawStock = $input['stock'];
        $isInt = is_int($rawStock)
            || (is_string($rawStock) && preg_match('/^-?\d+$/', trim($rawStock)));

        if (is_bool($rawStock) || !$isInt) {
            $errors['stock'] = 'Stock must be an integer >= 0.';
        } else {
            $stock = (int) $rawStock;
            if ($stock < 0) {
                $errors['stock'] = 'Stock must be an integer >= 0.';
            } else {
                $clean['stock'] = $stock;
            }
        }
    } elseif ($requireAll) {
        $clean['stock'] = 0;
    }

    return [$clean, $errors];
}

function format_product(array $row): array
{
    $formatted = $row;
    if (isset($formatted['id'])) {
        $formatted['id'] = (int) $formatted['id'];
    }
    if (isset($formatted['price'])) {
        $formatted['price'] = (float) $formatted['price'];
    }
    if (isset($formatted['stock'])) {
        $formatted['stock'] = (int) $formatted['stock'];
    }
    return $formatted;
}

try {
    $hasIdParam = array_key_exists('id', $_GET);
    $id = $hasIdParam ? parse_positive_int($_GET['id']) : null;

    if ($method === 'GET') {
        if ($hasIdParam) {
            if ($id === null) {
                json_response(404, ['error' => 'not found']);
            }

            $stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                json_response(404, ['error' => 'not found']);
            }

            json_response(200, format_product($row));
        }

        $stmt = $pdo->prepare('SELECT * FROM products ORDER BY id ASC');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = array_map('format_product', $rows);

        json_response(200, $result);
    }

    if ($method === 'POST') {
        $input = read_json_payload();
        if ($input === null) {
            json_response(422, [
                'error' => 'validation',
                'fields' => ['body' => 'Invalid JSON body.'],
            ]);
        }

        [$clean, $errors] = validate_product($input, true);
        if (!empty($errors)) {
            json_response(422, [
                'error' => 'validation',
                'fields' => $errors,
            ]);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)'
        );
        $stmt->execute([
            ':name' => $clean['name'],
            ':price' => $clean['price'],
            ':stock' => $clean['stock'],
        ]);

        $newId = (int) $pdo->lastInsertId();
        $fetch = $pdo->prepare('SELECT * FROM products WHERE id = :id');
        $fetch->execute([':id' => $newId]);
        $created = $fetch->fetch(PDO::FETCH_ASSOC);

        json_response(201, $created ? format_product($created) : [
            'id' => $newId,
            'name' => $clean['name'],
            'price' => $clean['price'],
            'stock' => $clean['stock'],
        ]);
    }

    if ($method === 'PUT') {
        if ($id === null) {
            json_response(404, ['error' => 'not found']);
        }

        $check = $pdo->prepare('SELECT * FROM products WHERE id = :id');
        $check->execute([':id' => $id]);
        $existing = $check->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            json_response(404, ['error' => 'not found']);
        }

        $input = read_json_payload();
        if ($input === null) {
            json_response(422, [
                'error' => 'validation',
                'fields' => ['body' => 'Invalid JSON body.'],
            ]);
        }

        [$clean, $errors] = validate_product($input, false);
        if (!empty($errors)) {
            json_response(422, [
                'error' => 'validation',
                'fields' => $errors,
            ]);
        }

        $nextName = $clean['name'] ?? (string) $existing['name'];
        $nextPrice = $clean['price'] ?? (float) $existing['price'];
        $nextStock = $clean['stock'] ?? (int) $existing['stock'];

        $update = $pdo->prepare(
            'UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id'
        );
        $update->execute([
            ':name' => $nextName,
            ':price' => $nextPrice,
            ':stock' => $nextStock,
            ':id' => $id,
        ]);

        $fetch = $pdo->prepare('SELECT * FROM products WHERE id = :id');
        $fetch->execute([':id' => $id]);
        $updated = $fetch->fetch(PDO::FETCH_ASSOC);

        json_response(200, format_product($updated));
    }

    if ($method === 'DELETE') {
        if ($id === null) {
            json_response(404, ['error' => 'not found']);
        }

        $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
        $stmt->execute([':id' => $id]);

        if ($stmt->rowCount() === 0) {
            json_response(404, ['error' => 'not found']);
        }

        json_response(200, ['deleted' => true]);
    }

    json_response(405, ['error' => 'method not allowed']);
} catch (Throwable $e) {
    json_response(500, ['error' => 'internal server error']);
}