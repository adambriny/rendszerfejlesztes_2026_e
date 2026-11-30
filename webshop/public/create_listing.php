<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Csak bejelentkezett felhasználók adhatnak fel hirdetést
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';

$errors = [];
$title = '';
$categoryId = '';
$price = '';
$condition = 'good';
$description = '';

$allowedConditions = [
    'new'      => 'Új',
    'like_new' => 'Újszerű',
    'good'     => 'Jó állapotú',
    'fair'     => 'Használt / kopott',
];

// Kategóriák lekérése az űrlaphoz
try {
    $catStmt = $pdo->query('SELECT id, name FROM categories ORDER BY id ASC');
    $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $categories = [];
    $errors[] = 'Nem sikerült betölteni a kategóriákat.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title       = trim($_POST['title'] ?? '');
    $categoryId  = (int)($_POST['category_id'] ?? 0);
    $priceRaw    = str_replace(',', '.', trim($_POST['price'] ?? ''));
    $condition   = $_POST['condition'] ?? '';
    $description = trim($_POST['description'] ?? '');

    // Szöveges mezők validálása
    if (mb_strlen($title) < 3 || mb_strlen($title) > 150) {
        $errors[] = 'A hirdetés címének 3 és 150 karakter között kell lennie.';
    }

    $validCategoryIds = array_column($categories, 'id');
    if (!in_array($categoryId, $validCategoryIds, true)) {
        $errors[] = 'Válassz érvényes kategóriát.';
    }

    if (!is_numeric($priceRaw) || (float)$priceRaw <= 0) {
        $errors[] = 'Adj meg 0-nál nagyobb érvényes árat.';
    } else {
        $price = round((float)$priceRaw, 2);
    }

    if (!array_key_exists($condition, $allowedConditions)) {
        $errors[] = 'Érvénytelen termékállapot.';
    }

    if (mb_strlen($description) < 10) {
        $errors[] = 'A leírásnak legalább 10 karakter hosszúnak kell lennie.';
    }

    // Feltöltött képek előzetes ellenőrzése (opcionális, max. 5 db, max. 5 MB/kép)
    $uploadedFiles = [];
    $allowedMimeTypes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    $maxFileSize = 5 * 1024 * 1024; // 5 MB

    if (!empty($_FILES['images']['name'][0])) {
        $fileCount = count($_FILES['images']['name']);
        if ($fileCount > 5) {
            $errors[] = 'Legfeljebb 5 képet tölthetsz fel egyszerre.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);

            for ($i = 0; $i < $fileCount; $i++) {
                if ($_FILES['images']['error'][$i] === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($_FILES['images']['error'][$i] !== UPLOAD_ERR_OK) {
                    $errors[] = 'Hiba történt az egyik kép feltöltése közben.';
                    break;
                }
                if ($_FILES['images']['size'][$i] > $maxFileSize) {
                    $errors[] = 'Minden kép mérete legfeljebb 5 MB lehet.';
                    break;
                }

                $tmpName = $_FILES['images']['tmp_name'][$i];
                $mime = $finfo->file($tmpName);

                if (!isset($allowedMimeTypes[$mime])) {
                    $errors[] = 'Csak JPG, PNG vagy WEBP formátumú képek engedélyezettek.';
                    break;
                }

                $uploadedFiles[] = [
                    'tmp_name' => $tmpName,
                    'ext'      => $allowedMimeTypes[$mime],
                ];
            }
        }
    }

    // Mentés az adatbázisba és a fájlrendszerbe
    if (empty($errors)) {
        $uploadDir = __DIR__ . '/uploads';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $savedPaths = [];

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'INSERT INTO listings (user_id, category_id, title, description, price, `condition`, status)
                 VALUES (:user_id, :category_id, :title, :description, :price, :condition, :status)'
            );
            $stmt->execute([
                ':user_id'     => $_SESSION['user_id'],
                ':category_id' => $categoryId,
                ':title'       => $title,
                ':description' => $description,
                ':price'       => $price,
                ':condition'   => $condition,
                ':status'      => 'active',
            ]);

            $listingId = (int)$pdo->lastInsertId();

            if (!empty($uploadedFiles)) {
                $imgStmt = $pdo->prepare(
                    'INSERT INTO listing_images (listing_id, image_path, sort_order)
                     VALUES (:listing_id, :image_path, :sort_order)'
                );

                foreach ($uploadedFiles as $index => $file) {
                    $newFileName = bin2hex(random_bytes(16)) . '.' . $file['ext'];
                    $destination = $uploadDir . '/' . $newFileName;
                    $relativePath = 'uploads/' . $newFileName;

                    if (!move_uploaded_file($file['tmp_name'], $destination)) {
                        throw new RuntimeException('A kép mentése sikertelen.');
                    }

                    $savedPaths[] = $destination;

                    $imgStmt->execute([
                        ':listing_id' => $listingId,
                        ':image_path' => $relativePath,
                        ':sort_order' => $index,
                    ]);
                }
            }

            $pdo->commit();

            $_SESSION['flash_success'] = 'A hirdetésed sikeresen megjelent!';
            header('Location: index.php');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Sikertelen tranzakció esetén töröljük a már lementett képeket
            foreach ($savedPaths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $errors[] = 'Hiba történt a hirdetés mentése során. Próbáld újra.';
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="form-card">
    <h1>Új hirdetés feladása</h1>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form action="create_listing.php" method="POST" enctype="multipart/form-data" novalidate>
        <div class="form-group">
            <label for="title">Termék megnevezése *</label>
            <input
                type="text"
                id="title"
                name="title"
                value="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>"
                placeholder="Pl. Apple MacBook Air M1 8GB/256GB"
                required
            >
        </div>

        <div class="form-group">
            <label for="category_id">Kategória *</label>
            <select id="category_id" name="category_id" required>
                <option value="">-- Válassz kategóriát --</option>
                <?php foreach ($categories as $cat): ?>
                    <option
                        value="<?= (int)$cat['id'] ?>"
                        <?= ((int)$categoryId === (int)$cat['id']) ? 'selected' : '' ?>
                    >
                        <?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="price">Ár (Ft) *</label>
                <input
                    type="number"
                    id="price"
                    name="price"
                    min="1"
                    step="1"
                    value="<?= htmlspecialchars((string)$price, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Pl. 25000"
                    required
                >
            </div>

            <div class="form-group">
                <label for="condition">Állapot *</label>
                <select id="condition" name="condition" required>
                    <?php foreach ($allowedConditions as $key => $label): ?>
                        <option value="<?= $key ?>" <?= ($condition === $key) ? 'selected' : '' ?>>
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
                rows="5"
                placeholder="Írd le a termék legfontosabb tulajdonságait, tartozékait, átvételi lehetőségeket..."
                required
            ><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>

        <div class="form-group">
            <label for="images">Képek feltöltése (opcionális, max. 5 db, JPG/PNG/WEBP)</label>
            <input
                type="file"
                id="images"
                name="images[]"
                accept="image/jpeg,image/png,image/webp"
                multiple
            >
        </div>

        <button type="submit" class="btn-primary btn-full">Hirdetés közzététele</button>
    </form>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>