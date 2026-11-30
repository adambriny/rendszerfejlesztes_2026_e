<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/header.php';

// Ha nincs bejelentkezve a felhasználó, figyelmeztetést jelenítünk meg
if (!isset($_SESSION['user_id'])) {
    ?>
    <div class="auth-card" style="text-align: center;">
        <h1>Bejelentkezés szükséges</h1>
        <div class="alert alert-error" style="margin-top: 16px;">
            A hirdetések részletes adatainak megtekintéséhez bejelentkezve kell lenned.
        </div>
        <div style="display: flex; gap: 12px; justify-content: center; margin-top: 20px; flex-wrap: wrap;">
            <a href="login.php" class="btn-primary">Bejelentkezés</a>
            <a href="register.php" class="btn-secondary">Regisztráció</a>
        </div>
        <p style="margin-top: 16px;">
            <a href="index.php">Vissza a főoldalra</a>
        </p>
    </div>
    <?php
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$listingId = (int)($_GET['id'] ?? 0);
$currentUserId = (int)$_SESSION['user_id'];
$isAdmin = (($_SESSION['user_role'] ?? '') === 'admin');

$conditionLabels = [
    'new'      => 'Új',
    'like_new' => 'Újszerű',
    'good'     => 'Jó állapotú',
    'fair'     => 'Használt',
];

$listing = null;
$images = [];$error = '';

if ($listingId <= 0) {$error = 'Érvénytelen hirdetésazonosító.';
} else {
    try {
        $stmt =$pdo->prepare(
            "SELECT
                l.id,
                l.user_id,
                l.title,
                l.description,
                l.price,
                l.`condition`,
                l.status,
                l.created_at,
                c.name AS category_name,
                u.name AS seller_name,
                u.email AS seller_email,
                u.phone AS seller_phone,
                u.address AS seller_address,
                u.status AS seller_status
             FROM listings l
             INNER JOIN categories c ON l.category_id = c.id
             INNER JOIN users u ON l.user_id = u.id
             WHERE l.id = :id
             LIMIT 1"
        );
        $stmt->execute([':id' =>$listingId]);
        $listing =$stmt->fetch(PDO::FETCH_ASSOC);

        if (!$listing) {$error = 'A keresett hirdetés nem található.';
        } elseif ($listing['seller_status'] === 'banned' && !$isAdmin) {$error = 'Ez a hirdetés jelenleg nem elérhető.';
            $listing = null;
        } elseif ($listing['status'] === 'inactive' && (int)$listing['user_id'] !==$currentUserId && !$isAdmin) {$error = 'Ez a hirdetés jelenleg inaktív.';
            $listing = null;
        } else {
            $imgStmt =$pdo->prepare(
                'SELECT id, image_path
                 FROM listing_images
                 WHERE listing_id = :listing_id
                 ORDER BY sort_order ASC, id ASC'
            );
            $imgStmt->execute([':listing_id' =>$listingId]);
            $images =$imgStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {$error = 'Adatbázis hiba történt a hirdetés betöltésekor.';
    }
}
?>

<div style="margin-bottom: 16px;">
    <a href="index.php" class="btn-secondary btn-sm">&larr; Vissza a hirdetésekhez</a>
</div>

<?php if (!empty($_SESSION['flash_success'])): ?>
    <div class="alert alert-success">
        <?= htmlspecialchars($_SESSION['flash_success'], ENT_QUOTES, 'UTF-8') ?>
    </div>
    <?php unset($_SESSION['flash_success']); ?>
<?php endif; ?>

<?php if (!empty($_SESSION['flash_error'])): ?>
    <div class="alert alert-error">
        <?= htmlspecialchars($_SESSION['flash_error'], ENT_QUOTES, 'UTF-8') ?>
    </div>
    <?php unset($_SESSION['flash_error']); ?>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error">
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php elseif ($listing): ?>
    <div class="listing-detail-card">
        <div class="listing-detail-grid">
            <!-- Bal oldal: Képek -->
            <div class="listing-gallery">
                <?php if (!empty($images)): ?>
                    <div class="main-image-box">
                        <img
                            id="mainProductImage"
                            src="<?= htmlspecialchars($images[0]['image_path'], ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars($listing['title'], ENT_QUOTES, 'UTF-8') ?>"
                        >
                    </div>
                    <?php if (count($images) > 1): ?>
                        <div class="thumb-row">
                            <?php foreach ($images as $idx =>$img): ?>
                                <img
                                    src="<?= htmlspecialchars($img['image_path'], ENT_QUOTES, 'UTF-8') ?>"
                                    alt="Kép <?= $idx + 1 ?>"
                                    class="gallery-thumb <?= $idx === 0 ? 'active' : '' ?>"
                                    onclick="document.getElementById('mainProductImage').src = this.src;"
                                >
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="main-image-box no-image">Nincs feltöltött kép</div>
                <?php endif; ?>
            </div>

            <!-- Jobb oldal: Termék és eladó adatai -->
            <div class="listing-info">
                <div class="listing-meta">
                    <span class="badge"><?= htmlspecialchars($listing['category_name'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="condition-tag">
                        Állapot: <strong><?= htmlspecialchars($conditionLabels[$listing['condition']] ?? $listing['condition'], ENT_QUOTES, 'UTF-8') ?></strong>
                    </span>
                </div>

                <h1><?= htmlspecialchars($listing['title'], ENT_QUOTES, 'UTF-8') ?></h1>

                <p class="detail-price">
                    <?= number_format((float)$listing['price'], 0, ',', ' ') ?> Ft
                </p>

                <div class="detail-section">
                    <h3>Leírás</h3>
                    <p class="detail-description"><?= nl2br(htmlspecialchars($listing['description'], ENT_QUOTES, 'UTF-8')) ?></p>
                </div>

                <div class="seller-box">
                    <h3>Eladó adatai</h3>
                    <p><strong>Név:</strong> <?= htmlspecialchars($listing['seller_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    <p><strong>E-mail:</strong> <?= htmlspecialchars($listing['seller_email'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php if (!empty($listing['seller_phone'])): ?>
                        <p><strong>Telefon:</strong> <?= htmlspecialchars($listing['seller_phone'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <p class="muted-text" style="margin-top: 6px;">
                        Feladva: <?= htmlspecialchars(date('Y. m. d. H:i', strtotime($listing['created_at'])), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                </div>

                <div class="detail-actions">
                    <?php if ((int)$listing['user_id'] ===$currentUserId): ?>
                        <?php if ($listing['status'] !== 'sold'): ?>
                            <a href="edit_listing.php?id=<?= (int)$listing['id'] ?>&from=listing" class="btn-primary">Hirdetés szerkesztése</a>
                        <?php endif; ?>
                        <a href="profile.php" class="btn-secondary">Kezelés a profilban</a>
                    <?php elseif ($listing['status'] === 'sold'): ?>
                        <div class="alert alert-error" style="margin-bottom: 0;">Ez a termék már elkelt.</div>
                    <?php else: ?>
                        <a href="checkout.php?listing_id=<?= (int)$listing['id'] ?>" class="btn-primary btn-full" style="text-align: center;">
                            Megveszem
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>