<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

const MAX_IMAGES_PER_UNIT = 10;
const MAX_IMAGE_BYTES = 2097152;   // 2 MB hard limit on the server (the browser sends ~300 KB)

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---------- GET ?id=  : return the picture itself. PUBLIC, so <img> tags and the share page work. ---------- */
if ($method === 'GET' && !empty($_GET['id'])) {
    $stmt = $pdo->prepare('SELECT image, mime_type FROM unit_images WHERE id = :id');
    $stmt->execute(['id' => (string)$_GET['id']]);
    $row = $stmt->fetch();
    if (!$row) {
        failJson(404, 'Picture not found.');
    }
    $bytes = is_resource($row['image']) ? stream_get_contents($row['image']) : (string)$row['image'];

    header('Content-Type: ' . $row['mime_type']);
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}

/* Everything below needs the landlord to be logged in. */
requireAuth();

/* ---------- GET ?unitId= : list picture ids of a unit ---------- */
if ($method === 'GET') {
    $unitId = (string)($_GET['unitId'] ?? '');
    if ($unitId === '') {
        failJson(400, 'Unit ID is required.');
    }
    $stmt = $pdo->prepare('SELECT id, sort_order FROM unit_images WHERE unit_id = :u ORDER BY sort_order ASC, created_at ASC');
    $stmt->execute(['u' => $unitId]);
    $list = [];
    foreach ($stmt->fetchAll() as $r) {
        $list[] = ['id' => $r['id'], 'sortOrder' => (int)$r['sort_order']];
    }
    sendJson(['images' => $list]);
}

/* ---------- POST : upload ONE picture (multipart form: unitId + image) ---------- */
if ($method === 'POST') {
    $unitId = trim((string)($_POST['unitId'] ?? ''));
    if ($unitId === '') {
        failJson(400, 'Unit ID is required.');
    }

    $file = $_FILES['image'] ?? null;
    if (!$file || !isset($file['error'])) {
        failJson(400, 'No picture was received. The picture may be larger than the server allows.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            failJson(413, 'The picture is larger than the server upload limit (check upload_max_filesize).');
        }
        failJson(400, 'The picture could not be uploaded (error code ' . (int)$file['error'] . ').');
    }
    if ((int)$file['size'] <= 0 || (int)$file['size'] > MAX_IMAGE_BYTES) {
        failJson(413, 'Each picture must be 2 MB or smaller.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        failJson(400, 'Only JPG, PNG or WebP pictures are allowed.');
    }

    $pdo->beginTransaction();
    try {
        // Lock the unit so two uploads at once cannot go past the limit of 10.
        $lock = $pdo->prepare('SELECT id FROM units WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $unitId]);
        if (!$lock->fetch()) {
            failJson(404, 'Unit not found.');
        }

        $count = $pdo->prepare('SELECT COUNT(*), COALESCE(MAX(sort_order), -1) FROM unit_images WHERE unit_id = :u');
        $count->execute(['u' => $unitId]);
        $info = $count->fetch(PDO::FETCH_NUM);
        if ((int)$info[0] >= MAX_IMAGES_PER_UNIT) {
            failJson(400, 'A unit can have at most ' . MAX_IMAGES_PER_UNIT . ' pictures.');
        }

        $imageId = bin2hex(random_bytes(12));
        $stream = fopen($file['tmp_name'], 'rb');
        if ($stream === false) {
            failJson(500, 'Could not read the uploaded picture.');
        }

        $ins = $pdo->prepare(
            'INSERT INTO unit_images (id, unit_id, image, mime_type, sort_order) VALUES (:id, :unit_id, :image, :mime, :sort)'
        );
        $ins->bindValue(':id', $imageId);
        $ins->bindValue(':unit_id', $unitId);
        $ins->bindParam(':image', $stream, PDO::PARAM_LOB);
        $ins->bindValue(':mime', $mime);
        $ins->bindValue(':sort', (int)$info[1] + 1, PDO::PARAM_INT);
        $ins->execute();
        fclose($stream);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('AMCK image upload error: ' . $e->getMessage());
        failJson(500, 'The picture could not be saved. If it keeps failing, check MySQL max_allowed_packet.');
    }

    sendJson(['image' => ['id' => $imageId, 'sortOrder' => (int)$info[1] + 1]], 201);
}

/* ---------- DELETE : remove one picture (?id= or JSON {id}) ---------- */
if ($method === 'DELETE') {
    $data = readJsonInput();
    $id = (string)($_GET['id'] ?? ($data['id'] ?? ''));
    if ($id === '') {
        failJson(400, 'Picture ID is required.');
    }
    $del = $pdo->prepare('DELETE FROM unit_images WHERE id = :id');
    $del->execute(['id' => $id]);
    sendJson(['deleted' => $del->rowCount()]);
}

/* ---------- PUT : change the order  {unitId, order: [imageId, ...]} ---------- */
if ($method === 'PUT' || $method === 'PATCH') {
    $data = readJsonInput();
    $unitId = (string)($data['unitId'] ?? '');
    $order = $data['order'] ?? null;
    if ($unitId === '' || !is_array($order)) {
        failJson(400, 'unitId and order are required.');
    }
    $upd = $pdo->prepare('UPDATE unit_images SET sort_order = :s WHERE id = :id AND unit_id = :u');
    foreach (array_values($order) as $index => $imageId) {
        $upd->execute(['s' => $index, 'id' => (string)$imageId, 'u' => $unitId]);
    }
    sendJson(['message' => 'Order updated.']);
}

failJson(405, 'Method not allowed.');
