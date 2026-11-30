<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Csak bejelentkezett felhasználók érhetik el
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';

$userId = (int)$_SESSION['user_id'];
$errors = [];

$listingStatusLabels = [
    'active'   => 'Aktív',
    'sold'     => 'Eladva',
    'inactive' => 'Inaktív',
];

$orderStatusLabels = [
    'pending'   => 'Függőben',
    'paid'      => 'Fizetve',
    'shipped'   => 'Szállítás alatt',
    'completed' => 'Teljesítve',
    'cancelled' => 'Törölve',
];

// Űrlapműveletek feldolgozása
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. Személyes adatok módosítása
    if ($action === 'update_profile') {
        $name    = trim($_POST['name'] ?? '');
        $phone   = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors[] = 'A névnek 2 és 100 karakter között kell lennie.';
        }

        if (mb_strlen($phone) > 30) {
            $errors[] = 'A telefonszám legfeljebb 30 karakter lehet.';
        }

        if (mb_strlen($address) > 255) {
            $errors[] = 'A szállítási cím legfeljebb 255 karakter lehet.';
        }

        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET name = :name, phone = :phone, address = :address
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':name'    => $name,
                    ':phone'   => $phone !== '' ? $phone : null,
                    ':address' => $address !== '' ? $address : null,
                    ':id'      => $userId,
                ]);

                // A fejlécben megjelenő név azonnali frissítése
                $_SESSION['user_name'] = $name;
                $_SESSION['flash_success'] = 'A profiladataid sikeresen frissültek.';
                header('Location: profile.php');
                exit;
            } catch (PDOException $e) {
                $errors[] = 'Nem sikerült menteni a profiladatokat.';
            }
        }
    }

    // 2. Saját hirdetés státuszának módosítása
    if ($action === 'update_status') {
        $listingId = (int)($_POST['listing_id'] ?? 0);
        $newStatus = $_POST['status'] ?? '';

        if ($listingId > 0 && array_key_exists($newStatus, $listingStatusLabels)) {
            try {
                $stmt = $pdo->prepare(
                    'UPDATE listings
                     SET status = :status
                     WHERE id = :id AND user_id = :user_id'
                );
                $stmt->execute([
                    ':status'  => $newStatus,
                    ':id'      => $listingId,
                    ':user_id' => $userId,
                ]);

                $_SESSION['flash_success'] = 'A hirdetés státusza módosítva.';
                header('Location: profile.php');
                exit;
            } catch (PDOException $e) {
                $errors[] = 'Nem sikerült módosítani a hirdetés státuszát.';
            }
        }
    }

    // 3. Saját hirdetés törlése
    if ($action === 'delete_listing') {
        $listingId = (int)($_POST['listing_id'] ?? 0);

        if ($listingId > 0) {
            try {
                // Ellenőrizzük, szerepel-e már rendelésben (FOREIGN KEY RESTRICT védelem)
                $orderCheck = $pdo->prepare(
                    'SELECT COUNT(*) FROM order_items WHERE listing_id = :listing_id'
                );
                $orderCheck->execute([':listing_id' => $listingId]);

                if ((int)$orderCheck->fetchColumn() > 0) {
                    $errors[] = 'Ez a hirdetés már szerepel egy korábbi rendelésben, ezért nem törölhető – állítsd Inaktív vagy Eladva státuszra.';
                } else {
                    // Képfájlok lekérése fizikai törléshez
                    $imgStmt = $pdo->prepare(
                        'SELECT li.image_path
                         FROM listing_images li
                         INNER JOIN listings l ON li.listing_id = l.id
                         WHERE l.id = :listing_id AND l.user_id = :user_id'
                    );
                    $imgStmt->execute([
                        ':listing_id' => $listingId,
                        ':user_id'    => $userId,
                    ]);
                    $images = $imgStmt->fetchAll(PDO::FETCH_COLUMN);

                    $delStmt = $pdo->prepare(
                        'DELETE FROM listings WHERE id = :id AND user_id = :user_id'
                    );
                    $delStmt->execute([
                        ':id'      => $listingId,
                        ':user_id' => $userId,
                    ]);

                    if ($delStmt->rowCount() > 0) {
                        foreach ($images as $relPath) {
                            $fullPath = __DIR__ . '/' . $relPath;
                            if (is_file($fullPath)) {
                                unlink($fullPath);
                            }
                        }
                        $_SESSION['flash_success'] = 'A hirdetés törölve lett.';
                        header('Location: profile.php');
                        exit;
                    }
                }
            } catch (PDOException $e) {
                $errors[] = 'Hiba történt a hirdetés törlése során.';
            }
        }
    }
}

// Felhasználó adatainak lekérése
$userStmt = $pdo->prepare(
    'SELECT name, email, phone, address, created_at FROM users WHERE id = :id LIMIT 1'
);
$userStmt->execute([':id' => $userId]);
$user = $userStmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    header('Location: logout.php');
    exit;
}

// Saját hirdetések lekérése
$myListingsStmt = $pdo->prepare(
    'SELECT
        l.id,
        l.title,
        l.price,
        l.status,
        l.created_at,
        c.name AS category_name,
        (
            SELECT li.image_path
            FROM listing_images li
            WHERE li.listing_id = l.id
            ORDER BY li.sort_order ASC, li.id ASC
            LIMIT 1
        ) AS cover_image
     FROM listings l
     INNER JOIN categories c ON l.category_id = c.id
     WHERE l.user_id = :user_id
     ORDER BY l.created_at DESC'
);
$myListingsStmt->execute([':user_id' => $userId]);
$myListings = $myListingsStmt->fetchAll(PDO::FETCH_ASSOC);

// Korábbi vásárlások lekérése (vevőként)
$purchasesStmt = $pdo->prepare(
    'SELECT
        o.id AS order_id,
        o.status AS order_status,
        o.total_amount,
        o.delivery_address,
        o.created_at,
        oi.unit_price,
        oi.quantity,
        l.id AS listing_id,
        l.title AS listing_title,
        u.name AS seller_name
     FROM orders o
     INNER JOIN order_items oi ON oi.order_id = o.id
     INNER JOIN listings l ON oi.listing_id = l.id
     INNER JOIN users u ON oi.seller_id = u.id
     WHERE o.buyer_id = :buyer_id
     ORDER BY o.created_at DESC, o.id DESC'
);
$purchasesStmt->execute([':buyer_id' => $userId]);
$purchases = $purchasesStmt->fetchAll(PDO::FETCH_ASSOC);

// Korábbi eladások lekérése (eladóként)
$salesStmt = $pdo->prepare(
    'SELECT
        o.id AS order_id,
        o.status AS order_status,
        o.delivery_address,
        o.created_at,
        oi.unit_price,
        oi.quantity,
        l.id AS listing_id,
        l.title AS listing_title,
        u.name AS buyer_name,
        u.email AS buyer_email,
        u.phone AS buyer_phone
     FROM order_items oi
     INNER JOIN orders o ON oi.order_id = o.id
     INNER JOIN listings l ON oi.listing_id = l.id
     INNER JOIN users u ON o.buyer_id = u.id
     WHERE oi.seller_id = :seller_id
     ORDER BY o.created_at DESC, o.id DESC'
);
$salesStmt->execute([':seller_id' => $userId]);
$sales = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<section class="page-header">
    <div>
        <h1>Profilom</h1>
        <p class="subtitle">Regisztrálva: <?= htmlspecialchars(date('Y. m. d.', strtotime($user['created_at'])), ENT_QUOTES, 'UTF-8') ?></p>
    </div>
    <a href="create_listing.php" class="btn-primary">+ Új hirdetés</a>
</section>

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

<?php if (!empty($errors)): ?>
    <div class="alert alert-error">
        <ul>
            <?php foreach ($errors as $error): ?>
                <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="profile-layout">
    <!-- 1. Személyes adatok -->
    <section class="profile-card">
        <h2>Személyes és szállítási adatok</h2>
        <form action="profile.php" method="POST" novalidate>
            <input type="hidden" name="action" value="update_profile">

            <div class="form-group">
                <label for="email">E-mail cím (nem módosítható)</label>
                <input
                    type="email"
                    id="email"
                    value="<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>"
                    disabled
                >
            </div>

            <div class="form-group">
                <label for="name">Teljes név *</label>
                <input
                    type="text"
                    id="name"
                    name="name"
                    value="<?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?>"
                    required
                >
            </div>

            <div class="form-group">
                <label for="phone">Telefonszám</label>
                <input
                    type="text"
                    id="phone"
                    name="phone"
                    value="<?= htmlspecialchars($user['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Pl. +36 30 123 4567"
                >
            </div>

            <div class="form-group">
                <label for="address">Alapértelmezett szállítási cím</label>
                <input
                    type="text"
                    id="address"
                    name="address"
                    value="<?= htmlspecialchars($user['address'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Pl. 6720 Szeged, Kárász utca 1."
                >
            </div>

            <button type="submit" class="btn-primary">Adatok mentése</button>
        </form>
    </section>

    <!-- 2. Saját hirdetések -->
    <section class="profile-card">
        <h2>Saját hirdetéseim (<?= count($myListings) ?>)</h2>

        <?php if (empty($myListings)): ?>
            <p class="muted-text">Még nincs feltöltött hirdetésed.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Termék</th>
                            <th>Kategória</th>
                            <th>Ár</th>
                            <th>Státusz</th>
                            <th>Műveletek</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($myListings as $item): ?>
                            <tr>
                                <td>
                                    <div class="table-product">
                                        <?php if (!empty($item['cover_image'])): ?>
                                            <img
                                                src="<?= htmlspecialchars($item['cover_image'], ENT_QUOTES, 'UTF-8') ?>"
                                                alt=""
                                                class="mini-thumb"
                                            >
                                        <?php endif; ?>
                                        <a href="listing.php?id=<?= (int)$item['id'] ?>">
                                            <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($item['category_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><strong><?= number_format((float)$item['price'], 0, ',', ' ') ?> Ft</strong></td>
                                <td>
                                    <form action="profile.php" method="POST" class="inline-form">
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="listing_id" value="<?= (int)$item['id'] ?>">
                                        <select name="status" onchange="this.form.submit()" class="status-select status-<?= htmlspecialchars($item['status'], ENT_QUOTES, 'UTF-8') ?>">
                                            <?php foreach ($listingStatusLabels as $key => $label): ?>
                                                <option value="<?= $key ?>" <?= ($item['status'] === $key) ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <?php if ($item['status'] !== 'sold'): ?>
                                            <a href="edit_listing.php?id=<?= (int)$item['id'] ?>&from=profile" class="btn-secondary btn-sm">Szerkesztés</a>
                                        <?php endif; ?>
                                        <form action="profile.php" method="POST" class="inline-form" onsubmit="return confirm('Biztosan törölni szeretnéd ezt a hirdetést?');">
                                            <input type="hidden" name="action" value="delete_listing">
                                            <input type="hidden" name="listing_id" value="<?= (int)$item['id'] ?>">
                                            <button type="submit" class="btn-danger btn-sm">Törlés</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <!-- 3. Korábbi vásárlások -->
    <section class="profile-card">
        <h2>Korábbi vásárlásaim (<?= count($purchases) ?>)</h2>

        <?php if (empty($purchases)): ?>
            <p class="muted-text">Még nem vásároltál terméket a piactéren.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Rendelés #</th>
                            <th>Dátum</th>
                            <th>Termék</th>
                            <th>Eladó</th>
                            <th>Összeg</th>
                            <th>Státusz</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($purchases as $row): ?>
                            <tr>
                                <td>#<?= (int)$row['order_id'] ?></td>
                                <td><?= htmlspecialchars(date('Y. m. d.', strtotime($row['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <a href="listing.php?id=<?= (int)$row['listing_id'] ?>">
                                        <?= htmlspecialchars($row['listing_title'], ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                </td>
                                <td><?= htmlspecialchars($row['seller_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= number_format((float)$row['unit_price'] * (int)$row['quantity'], 0, ',', ' ') ?> Ft</td>
                                <td>
                                    <span class="badge">
                                        <?= htmlspecialchars($orderStatusLabels[$row['order_status']] ?? $row['order_status'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <!-- 4. Korábbi eladások -->
    <section class="profile-card">
        <h2>Korábbi eladásaim (<?= count($sales) ?>)</h2>

        <?php if (empty($sales)): ?>
            <p class="muted-text">Még nem adtál el terméket.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Rendelés #</th>
                            <th>Dátum</th>
                            <th>Termék</th>
                            <th>Vevő és szállítási cím</th>
                            <th>Összeg</th>
                            <th>Státusz</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sales as $row): ?>
                            <tr>
                                <td>#<?= (int)$row['order_id'] ?></td>
                                <td><?= htmlspecialchars(date('Y. m. d.', strtotime($row['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <a href="listing.php?id=<?= (int)$row['listing_id'] ?>">
                                        <?= htmlspecialchars($row['listing_title'], ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($row['buyer_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if (!empty($row['buyer_phone'])): ?>
                                        (<?= htmlspecialchars($row['buyer_phone'], ENT_QUOTES, 'UTF-8') ?>)
                                    <?php endif; ?>
                                    <div class="muted-text"><?= htmlspecialchars($row['delivery_address'], ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td><?= number_format((float)$row['unit_price'] * (int)$row['quantity'], 0, ',', ' ') ?> Ft</td>
                                <td>
                                    <span class="badge">
                                        <?= htmlspecialchars($orderStatusLabels[$row['order_status']] ?? $row['order_status'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>