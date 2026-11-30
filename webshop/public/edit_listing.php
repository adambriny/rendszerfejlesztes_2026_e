<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Csak bejelentkezett felhasználó léphet be
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';

$currentUserId = (int)$_SESSION['user_id'];
$isAdmin       = (($_SESSION['user_role'] ?? '') === 'admin');
$listingId     = (int)($_POST['listing_id'] ?? $_GET['id'] ?? 0);
$from          = ($_POST['from'] ?? $_GET['from'] ?? 'listing') === 'profile' ? 'profile' : 'listing';

if ($listingId <= 0) {
    $_SESSION['flash_error'] = 'Érvénytelen hirdetésazonosító.';
    header('Location: ' . ($from === 'profile' ? 'profile.php' : 'index.php'));
    exit;
}

$returnUrl = ($from === 'profile') ? 'profile.php' : 'listing.php?id=' . $listingId;

// Hirdetés adatainak lekérése
$stmt = $pdo->prepare('SELECT * FROM listings WHERE id = :id LIMIT 1');
$stmt->execute([':id' => $listingId]);
$listing = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$listing) {
    $_SESSION['flash_error'] = 'A keresett hirdetés nem található.';
    header('Location: ' . ($from === 'profile' ? 'profile.php' : 'index.php'));
    exit;
}

// Jogosultság ellenőrzése (csak a tulajdonos vagy admin szerkesztheti)
if ((int)$listing['user_id'] !== $currentUserId && !$isAdmin) {
    $_SESSION['flash_error'] = 'Nincs jogosultságod ennek a hirdetésnek a szerkesztéséhez.';
    header('Location: listing.php?id=' . $listingId);
    exit;
}

// Eladott hirdetés már nem szerkeszthető
if ($listing['status'] === 'sold') {
    $_SESSION['flash_error'] = 'Eladott hirdetés adatai már nem módosíthatók.';
    header('Location: ' . $returnUrl);
    exit;
}

// CSRF token
if (empty($_SESSION['edit_listing_csrf'])) {
    $_SESSION['edit_listing_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['edit_listing_csrf'];

// Kategóriák lekérése
$categories = $pdo->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$validCategoryIds = array_map('intval', array_column($categories, 'id'));

$conditionLabels = [
    'new'      => 'Új',
    'like_new' => 'Újszerű',
    'good'     => 'Megkímélt / Jó',
    'fair'     => 'Használt',
    'poor'     => 'Hibás / Felújítandó',
];

$statusLabels = [
    'active'   => 'Aktív (megjelenik a piactéren)',
    'inactive' => 'Szüneteltetett (rejtve)',
];

// Meglévő képek lekérése
$imgStmt = $pdo->prepare(
    'SELECT id, image_path, sort_order
     FROM listing_images
     WHERE listing_id = :id
     ORDER BY sort_order ASC, id ASC'
);
$imgStmt->execute([':id' => $listingId]);
$existingImages = $imgStmt->fetchAll(PDO::FETCH_ASSOC);

// Űrlap alapértékek az adatbázisból
$title       = $listing['title'];
$categoryId  = (int)$listing['category_id'];
$price       = (string)(int)$listing['price'];
$condition   = $listing['condition'];
$status      = $listing['status'];
$description = $listing['description'];

$errors = [];
$maxImages = 5;
$maxFileSize = 5 * 1024 * 1024; // 5 MB

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $postedToken)) {
        $errors[] = 'Érvénytelen biztonsági token. Frissítsd az oldalt és próbáld újra.';
    }

    $title       = trim($_POST['title'] ?? '');
    $categoryId  = (int)($_POST['category_id'] ?? 0);
    $priceRaw    = str_replace([' ', ','], ['', '.'], trim($_POST['price'] ?? ''));
    $condition   = $_POST['condition'] ?? '';
    $status      = $_POST['status'] ?? 'active';
    $description = trim($_POST['description'] ?? '');

    $deleteImageIds = array_map('intval', $_POST['delete_images'] ?? []);

    // Szöveges mezők validálása
    if (mb_strlen($title) < 3 || mb_strlen($title) > 150) {
        $errors[] = 'A hirdetés címének 3 és 150 karakter között kell lennie.';
    }
    if (!in_array($categoryId, $validCategoryIds, true)) {
        $errors[] = 'Válassz érvényes kategóriát.';
    }
    if (!is_numeric($priceRaw) || (float)$priceRaw <= 0) {
        $errors[] = 'Adj meg érvényes, 0-nál nagyobb árat.';
    }
    if (!array_key_exists($condition, $conditionLabels)) {
        $errors[] = 'Válaszd ki a termék állapotát.';
    }
    if (!array_key_exists($status, $statusLabels)) {
        $errors[] = 'Érvénytelen hirdetési státusz.';
    }
    if (mb_strlen($description) < 10) {
        $errors[] = 'A leírásnak legalább 10 karakter hosszúnak kell lennie.';
    }

    // Törlésre jelölt képek szűrése (csak ehhez a hirdetéshez tartozók)
    $existingMap = [];
    foreach ($existingImages as $img) {
        $existingMap[(int)$img['id']] = $img['image_path'];
    }
    $validDeleteIds = array_values(array_intersect($deleteImageIds, array_keys($existingMap)));
    $remainingCount = count($existingImages) - count($validDeleteIds);

    // Új feltöltött képek előellenőrzése
    $newFiles = [];
    if (!empty($_FILES['images']['name'][0])) {
        $fileCount = count($_FILES['images']['name']);

        if ($remainingCount + $fileCount > $maxImages) {
            $errors[] = "Egy hirdetéshez maximum {$maxImages} kép tartozhat (jelenleg {$remainingCount} maradna).";
        } else {
            $allowedMimes = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
            ];
            $finfo = finfo_open(FILEINFO_MIME_TYPE);

            for ($i = 0; $i < $fileCount; $i++) {
                $errCode = $_FILES['images']['error'][$i];
                if ($errCode === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($errCode !== UPLOAD_ERR_OK) {
                    $errors[] = 'Hiba történt az egyik kép feltöltése közben.';
                    continue;
                }
                if ($_FILES['images']['size'][$i] > $maxFileSize) {
                    $errors[] = 'Az egyik kiválasztott kép meghaladja az 5 MB-os méretkorlátot.';
                    continue;
                }

                $tmpName  = $_FILES['images']['tmp_name'][$i];
                $mimeType = finfo_file($finfo, $tmpName);

                if (!isset($allowedMimes[$mimeType])) {
                    $errors[] = 'Csak JPG, PNG vagy WEBP formátumú képek tölthetők fel.';
                    continue;
                }

                $newFiles[] = [
                    'tmp_name' => $tmpName,
                    'ext'      => $allowedMimes[$mimeType],
                ];
            }

            finfo_close($finfo);
        }
    }

    // Mentés adatbázisba és fájlrendszerbe
    if (empty($errors)) {
        $movedPaths = [];
        $uploadDir  = __DIR__ . '/uploads/';

        try {
            if (!empty($newFiles) && !is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            // Új képek mentése lemezre
            foreach ($newFiles as $file) {
                $fileName = uniqid('listing_', true) . '.' . $file['ext'];
                $destFull = $uploadDir . $fileName;

                if (!move_uploaded_file($file['tmp_name'], $destFull)) {
                    throw new RuntimeException('Nem sikerült elmenteni a feltöltött képet.');
                }
                $movedPaths[] = 'uploads/' . $fileName;
            }

            $pdo->beginTransaction();

            // 1. Hirdetés adatainak frissítése
            $updStmt = $pdo->prepare(
                'UPDATE listings
                 SET category_id = :category_id,
                     title = :title,
                     description = :description,
                     price = :price,
                     `condition` = :condition,
                     status = :status
                 WHERE id = :id'
            );
            $updStmt->execute([
                ':category_id' => $categoryId,
                ':title'       => $title,
                ':description' => $description,
                ':price'       => (float)$priceRaw,
                ':condition'   => $condition,
                ':status'      => $status,
                ':id'          => $listingId,
            ]);

            // 2. Törlésre jelölt képek törlése az adatbázisból
            if (!empty($validDeleteIds)) {
                $placeholders = implode(',', array_fill(0, count($validDeleteIds), '?'));
                $delImgStmt = $pdo->prepare(
                    "DELETE FROM listing_images WHERE listing_id = ? AND id IN ($placeholders)"
                );
                $delImgStmt->execute(array_merge([$listingId], $validDeleteIds));
            }

            // 3. Új képek beszúrása az adatbázisba
            if (!empty($movedPaths)) {
                $maxOrderStmt = $pdo->prepare(
                    'SELECT COALESCE(MAX(sort_order), -1) FROM listing_images WHERE listing_id = :id'
                );
                $maxOrderStmt->execute([':id' => $listingId]);
                $nextOrder = (int)$maxOrderStmt->fetchColumn() + 1;

                $insImgStmt = $pdo->prepare(
                    'INSERT INTO listing_images (listing_id, image_path, sort_order)
                     VALUES (:listing_id, :image_path, :sort_order)'
                );

                foreach ($movedPaths as $relPath) {
                    $insImgStmt->execute([
                        ':listing_id' => $listingId,
                        ':image_path' => $relPath,
                        ':sort_order' => $nextOrder++,
                    ]);
                }
            }

            $pdo->commit();

            // 4. Sikeres tranzakció után törölt képfájlok eltávolítása a szerverről
            foreach ($validDeleteIds as $delId) {
                $cleanRel = ltrim((string)$existingMap[$delId], '/\\');
                if (strpos($cleanRel, 'uploads/') === 0 && strpos($cleanRel, '..') === false) {
                    $fullPath = __DIR__ . '/' . $cleanRel;
                    if (is_file($fullPath)) {
                        @unlink($fullPath);
                    }
                }
            }

            $_SESSION['flash_success'] = 'A hirdetés módosításai sikeresen mentve!';
            header('Location: ' . $returnUrl);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Hiba esetén az újonnan feltöltött fájlok visszatörlése
            foreach ($movedPaths as $relPath) {
                $fullPath = __DIR__ . '/' . $relPath;
                if (is_file($fullPath)) {
                    @unlink($fullPath);
                }
            }
            $errors[] = 'Hiba történt a módosítások mentése közben. Próbáld újra.';
        }
    }

    $price = $priceRaw;
}

require_once __DIR__ . '/../includes/header.php';
?>

<div style="margin-bottom: 16px;">
    <a href="<?= htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn-secondary btn-sm">
        &larr; <?= $from === 'profile' ? 'Vissza a profilomhoz' : 'Vissza a hirdetéshez' ?>
    </a>
</div>

<div class="form-container" style="max-width: 720px; margin: 0 auto;">
    <h1>Hirdetés szerkesztése</h1>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form action="edit_listing.php" method="POST" enctype="multipart/form-data" novalidate>
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
        <input type="hidden" name="listing_id" value="<?= $listingId ?>">
        <input type="hidden" name="from" value="<?= htmlspecialchars($from, ENT_QUOTES, 'UTF-8') ?>">

        <div class="form-group">
            <label for="title">Hirdetés címe *</label>
            <input
                type="text"
                id="title"
                name="title"
                maxlength="150"
                value="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>"
                required
            >
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="category_id">Kategória *</label>
                <select id="category_id" name="category_id" required>
                    <option value="">-- Válassz kategóriát --</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= (int)$cat['id'] ?>" <?= ($categoryId === (int)$cat['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="price">Ár (Ft) *</label>
                <input
                    type="number"
                    id="price"
                    name="price"
                    min="1"
                    step="1"
                    value="<?= htmlspecialchars($price, ENT_QUOTES, 'UTF-8') ?>"
                    required
                >
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="condition">Termék állapota *</label>
                <select id="condition" name="condition" required>
                    <?php foreach ($conditionLabels as $key => $label): ?>
                        <option value="<?= $key ?>" <?= ($condition === $key) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="status">Hirdetés állapota *</label>
                <select id="status" name="status" required>
                    <?php foreach ($statusLabels as $key => $label): ?>
                        <option value="<?= $key ?>" <?= ($status === $key) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label for="description">Részletes leírás *</label>
            <textarea
                id="description"
                name="description"
                rows="6"
                required
            ><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>

        <!-- Meglévő képek kezelése -->
        <?php if (!empty($existingImages)): ?>
            <div class="form-group">
                <label>Jelenlegi képek (jelöld be, amelyiket törölni szeretnéd):</label>
                <div class="edit-images-grid">
                    <?php foreach ($existingImages as $img): ?>
                        <label class="edit-image-card">
                            <img
                                src="<?= htmlspecialchars($img['image_path'], ENT_QUOTES, 'UTF-8') ?>"
                                alt="Termékfotó"
                            >
                            <span class="delete-check">
                                <input
                                    type="checkbox"
                                    name="delete_images[]"
                                    value="<?= (int)$img['id'] ?>"
                                >
                                Törlés
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Új képek feltöltése -->
        <div class="form-group">
            <label for="images">Új képek hozzáadása (JPG, PNG, WEBP – max. <?= $maxImages ?> kép összesen, egyenként max. 5 MB)</label>
            <input
                type="file"
                id="images"
                name="images[]"
                accept="image/jpeg,image/png,image/webp"
                multiple
            >
        </div>

        <div style="display: flex; gap: 12px; margin-top: 20px;">
            <button type="submit" class="btn-primary" style="flex: 1;">Módosítások mentése</button>
            <a href="<?= htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn-secondary">Mégse</a>
        </div>
    </form>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>