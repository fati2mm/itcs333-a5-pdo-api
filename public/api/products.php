<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/db.php';

header('Content-Type: application/json; charset=utf-8');

/* ---------- helpers ---------- */

function respond(int $status, $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function get_connection(): PDO
{
    foreach (['db', 'getPDO', 'get_pdo', 'getDb', 'get_db', 'pdo', 'connect', 'db_connect'] as $fn) {
        if (function_exists($fn)) {
            $c = $fn();
            if ($c instanceof PDO) {
                return $c;
            }
        }
    }
    foreach (['pdo', 'db', 'conn'] as $var) {
        if (isset($GLOBALS[$var]) && $GLOBALS[$var] instanceof PDO) {
            return $GLOBALS[$var];
        }
    }
    throw new RuntimeException('No PDO connection available');
}

function normalize(array $row): array
{
    $row['id']    = (int)$row['id'];
    $row['price'] = (float)$row['price'];
    $row['stock'] = (int)$row['stock'];
    return $row;
}

function parse_id(): ?int
{
    if (!isset($_GET['id'])) {
        return null;
    }
    $raw = $_GET['id'];
    if (!is_string($raw) || !ctype_digit($raw) || strlen($raw) > 18) {
        respond(404, ['error' => 'not found']);
    }
    return (int)$raw;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        respond(422, [
            'error'  => 'validation',
            'fields' => ['body' => 'missing JSON body'],
        ]);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        respond(422, [
            'error'  => 'validation',
            'fields' => ['body' => 'invalid JSON body'],
        ]);
    }
    return $data;
}

function utf8_length(string $value): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
}

function validate(array $in, bool $partial = false): array
{
    $errors = [];
    $clean  = [];

    // name: required on POST, optional on PUT (validated when present)
    if (!$partial || array_key_exists('name', $in)) {
        if (!array_key_exists('name', $in) || $in['name'] === null) {
            $errors['name'] = 'required';
        } elseif (!is_string($in['name'])) {
            $errors['name'] = 'must be a string';
        } else {
            $name = trim($in['name']);
            $len  = utf8_length($name);
            if ($len < 1 || $len > 100) {
                $errors['name'] = 'must be 1-100 characters';
            } else {
                $clean['name'] = $name;
            }
        }
    }

    // price: required on POST, optional on PUT (validated when present)
    if (!$partial || array_key_exists('price', $in)) {
        $rawPrice = $in['price'] ?? null;
        $isNumber = !is_bool($rawPrice)
            && (is_int($rawPrice)
                || is_float($rawPrice)
                || (is_string($rawPrice) && is_numeric(trim($rawPrice))));

        if (!$isNumber) {
            $errors['price'] = array_key_exists('price', $in) && $in['price'] !== null
                ? 'must be a number >= 0'
                : 'required';
        } else {
            $price = (float)$rawPrice;
            if (!is_finite($price) || $price < 0) {
                $errors['price'] = 'must be a number >= 0';
            } else {
                $clean['price'] = $price;
            }
        }
    }

    // stock: optional int >= 0 (default 0 on POST; keeps existing value on partial PUT)
    if (array_key_exists('stock', $in)) {
        $rawStock = $in['stock'];
        if ($rawStock === null) {
            if (!$partial) {
                $clean['stock'] = 0;
            } else {
                $errors['stock'] = 'must be an integer >= 0';
            }
        } else {
            $isInt = !is_bool($rawStock)
                && (is_int($rawStock)
                    || (is_string($rawStock) && preg_match('/^-?\d+$/', trim($rawStock))));

            if (!$isInt || (int)$rawStock < 0) {
                $errors['stock'] = 'must be an integer >= 0';
            } else {
                $clean['stock'] = (int)$rawStock;
            }
        }
    } elseif (!$partial) {
        $clean['stock'] = 0;
    }

    return [$clean, $errors];
}

function find_product(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? normalize($row) : null;
}

/* ---------- routing ---------- */

try {
    $pdo = get_connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    switch ($method) {
        case 'GET':
            $id = parse_id();
            if ($id === null) {
                $stmt = $pdo->prepare('SELECT * FROM products ORDER BY id ASC');
                $stmt->execute();
                respond(200, array_map('normalize', $stmt->fetchAll(PDO::FETCH_ASSOC)));
            }
            $product = find_product($pdo, $id);
            if ($product === null) {
                respond(404, ['error' => 'not found']);
            }
            respond(200, $product);

        case 'POST':
            [$clean, $errors] = validate(read_json_body(), false);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $stmt = $pdo->prepare(
                'INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)'
            );
            $stmt->execute([
                ':name'  => $clean['name'],
                ':price' => $clean['price'],
                ':stock' => $clean['stock'],
            ]);
            $newId   = (int)$pdo->lastInsertId();
            $product = find_product($pdo, $newId);
            respond(201, $product ?? ['id' => $newId] + $clean);

        case 'PUT':
            $id = parse_id();
            if ($id === null) {
                respond(404, ['error' => 'not found']);
            }
            $existing = find_product($pdo, $id);
            if ($existing === null) {
                respond(404, ['error' => 'not found']);
            }
            [$clean, $errors] = validate(read_json_body(), true);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $stmt = $pdo->prepare(
                'UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id'
            );
            $stmt->execute([
                ':name'  => $clean['name']  ?? $existing['name'],
                ':price' => $clean['price'] ?? $existing['price'],
                ':stock' => $clean['stock'] ?? $existing['stock'],
                ':id'    => $id,
            ]);
            respond(200, find_product($pdo, $id));

        case 'DELETE':
            $id = parse_id();
            if ($id === null) {
                respond(404, ['error' => 'not found']);
            }
            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() === 0) {
                respond(404, ['error' => 'not found']);
            }
            respond(200, ['deleted' => true]);

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    respond(500, ['error' => 'server error']);
}