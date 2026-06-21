<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ─── ПУТЬ ────────────────────────────────────────────────────────────────────
// Работает и через RewriteRule ^api/(.*)$ api/index.php/$1
// и через RewriteRule ^api/(.*)$ api/index.php
function getPath(): string {
    // Сначала пробуем PATH_INFO (/rooms, /room/pool_a/stats...)
    if (!empty($_SERVER['PATH_INFO'])) {
        return trim($_SERVER['PATH_INFO'], '/');
    }
    // Фолбэк: вырезаем /api/ из REQUEST_URI
    $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $uri = preg_replace('#^.*?/api/?#', '', $uri);
    return trim($uri, '/');
}

// ─── БД ──────────────────────────────────────────────────────────────────────
define('DB_PATH', __DIR__ . '/../db/tekken.sqlite');

function getDB(): PDO {
    $dir = dirname(DB_PATH);
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $pdo = new PDO('sqlite:' . DB_PATH);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode=WAL');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS matches (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id   TEXT    NOT NULL,
            p1        TEXT    NOT NULL,
            p2        TEXT    NOT NULL,
            score_p1  INTEGER DEFAULT 0,
            score_p2  INTEGER DEFAULT 0,
            winner    TEXT    NOT NULL,
            played_at TEXT    DEFAULT (strftime(\'%d.%m.%Y %H:%M\', \'now\', \'localtime\'))
        )
    ');
    return $pdo;
}

function ok(mixed $data): never {
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function err(string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

// ─── РОУТИНГ ─────────────────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$path   = getPath();                  // например: "rooms" | "room/pool_a" | "room/pool_a/stats"
$parts  = $path !== '' ? explode('/', $path) : [];

// Отладка — раскомментируйте если снова будет ошибка:
// ok(['debug' => true, 'method' => $method, 'path' => $path, 'parts' => $parts]);

try {
    $db = getDB();

    // GET /rooms
    if ($method === 'GET' && $parts === ['rooms']) {
        $rows = $db->query("SELECT DISTINCT room_id FROM matches ORDER BY room_id")->fetchAll(PDO::FETCH_COLUMN);
        ok($rows);
    }

    // GET /room/{id}
    if ($method === 'GET' && count($parts) === 2 && $parts[0] === 'room') {
        $rid  = urldecode($parts[1]);
        $stmt = $db->prepare("SELECT * FROM matches WHERE room_id = ? ORDER BY id DESC");
        $stmt->execute([$rid]);
        ok(['room' => $rid, 'matches' => $stmt->fetchAll()]);
    }

    // GET /room/{id}/stats
    if ($method === 'GET' && count($parts) === 3 && $parts[0] === 'room' && $parts[2] === 'stats') {
        $rid  = urldecode($parts[1]);
        $stmt = $db->prepare("
            SELECT fighter,
                   SUM(CASE WHEN winner = fighter THEN 1 ELSE 0 END) AS wins,
                   COUNT(*) AS total
            FROM (
                SELECT p1 AS fighter, winner FROM matches WHERE room_id = ? AND winner != 'Ничья'
                UNION ALL
                SELECT p2 AS fighter, winner FROM matches WHERE room_id = ? AND winner != 'Ничья'
            )
            GROUP BY fighter ORDER BY wins DESC
        ");
        $stmt->execute([$rid, $rid]);
        ok($stmt->fetchAll());
    }

    // GET /room/{id}/csv
    if ($method === 'GET' && count($parts) === 3 && $parts[0] === 'room' && $parts[2] === 'csv') {
        $rid  = urldecode($parts[1]);
        $stmt = $db->prepare("SELECT * FROM matches WHERE room_id = ? ORDER BY id ASC");
        $stmt->execute([$rid]);
        $rows = $stmt->fetchAll();

        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $rid);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="room_' . $safe . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Room','Time','Player 1','Player 2','Score P1','Score P2','Winner'], ';');
        foreach ($rows as $m) {
            fputcsv($out, [$m['room_id'],$m['played_at'],$m['p1'],$m['p2'],$m['score_p1'],$m['score_p2'],$m['winner']], ';');
        }
        fclose($out);
        exit;
    }

    // POST /match
    if ($method === 'POST' && $parts === ['match']) {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!$body) err('Нет данных или неверный JSON');

        foreach (['room_id','p1','p2','score_p1','score_p2','winner'] as $k) {
            if (!isset($body[$k]) || $body[$k] === '') err("Поле «$k» обязательно");
        }

        $stmt = $db->prepare("
            INSERT INTO matches (room_id, p1, p2, score_p1, score_p2, winner)
            VALUES (:room_id, :p1, :p2, :score_p1, :score_p2, :winner)
        ");
        $stmt->execute([
            ':room_id'  => trim($body['room_id']),
            ':p1'       => trim($body['p1']),
            ':p2'       => trim($body['p2']),
            ':score_p1' => (int)$body['score_p1'],
            ':score_p2' => (int)$body['score_p2'],
            ':winner'   => trim($body['winner']),
        ]);
        $id  = $db->lastInsertId();
        $row = $db->query("SELECT * FROM matches WHERE id = $id")->fetch();
        ok(['success' => true, 'match' => $row]);
    }

    // DELETE /room/{id}
    if ($method === 'DELETE' && count($parts) === 2 && $parts[0] === 'room') {
        $rid  = urldecode($parts[1]);
        $stmt = $db->prepare("DELETE FROM matches WHERE room_id = ?");
        $stmt->execute([$rid]);
        ok(['success' => true, 'deleted' => $stmt->rowCount()]);
    }

    err('Маршрут не найден: ' . $method . ' /' . $path, 404);

} catch (PDOException $e) {
    err('Ошибка БД: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    err('Ошибка сервера: ' . $e->getMessage(), 500);
}
