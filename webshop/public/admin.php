<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Csak bejelentkezett adminisztrátor léphet be
if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    $_SESSION['flash_error'] = 'Nincs jogosultságod az adminisztrációs felület megtekintéséhez.';
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';

$currentAdminId = (int)$_SESSION['user_id'];

// Adatbázisból is ellenőrizzük, hogy a fiók még aktív és admin szerepkörű-e
$authStmt = $pdo->prepare('SELECT role, status FROM users WHERE id = :id LIMIT 1');
$authStmt->execute([':id' => $currentAdminId]);
$authUser = $authStmt->fetch(PDO::FETCH_ASSOC);

if (!$authUser || $authUser['role'] !== 'admin' || $authUser['status'] !== 'active') {
    $_SESSION['user_role'] = $authUser['role'] ?? 'user';
    $_SESSION['flash_error'] = 'Adminisztrátori jogosultságod megszűnt vagy a fiókod fel lett függesztve.';
    header('Location: index.php');
    exit;
}

// CSRF token generálása
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['admin_csrf'];

// Aktív fül kezelése
$allowedTabs = ['listings', 'users', 'categories', 'orders'];
$activeTab = $_GET['tab'] ?? $_POST['tab'] ?? 'listings';
if (!in_array($activeTab, $allowedTabs, true)) {
    $activeTab = 'listings';
}

// POST műveletek feldolgozása (PRG mintával)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['flash_error'] = 'Érvénytelen biztonsági token. Próbáld újra.';
        header('Location: admin.php?tab=' . urlencode($activeTab));
        exit;
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            // --- 1. FELHASZNÁLÓ TILTÁSA / FELOLDÁSA ---
            case 'toggle_user_status':
                $targetUserId = (int)($_POST['user_id'] ?? 0);
                if ($targetUserId === $currentAdminId) {
                    $_SESSION['flash_error'] = 'A saját fiókodat nem tilthatod ki.';
                    break;
                }

                $stmt = $pdo->prepare('SELECT name, status FROM users WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $targetUserId]);
                $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$targetUser) {
                    $_SESSION['flash_error'] = 'A felhasználó nem található.';
                    break;
                }

                $newStatus = ($targetUser['status'] === 'active') ? 'banned' : 'active';
                $upd = $pdo->prepare('UPDATE users SET status = :status WHERE id = :id');
                $upd->execute([':status' => $newStatus, ':id' => $targetUserId]);

                $_SESSION['flash_success'] = ($newStatus === 'banned')
                    ? "A felhasználó ({$targetUser['name']}) tiltva lett."
                    : "A felhasználó ({$targetUser['name']}) tiltása feloldva.";
                break;

            // --- 2. FELHASZNÁLÓ SZEREPKÖRÉNEK MÓDOSÍTÁSA ---
            case 'toggle_user_role':
                $targetUserId = (int)($_POST['user_id'] ?? 0);
                if ($targetUserId === $currentAdminId) {
                    $_SESSION['flash_error'] = 'A saját adminisztrátori jogosultságodat nem vonhatod vissza.';
                    break;
                }

                $stmt = $pdo->prepare('SELECT name, role FROM users WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $targetUserId]);
                $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$targetUser) {
                    $_SESSION['flash_error'] = 'A felhasználó nem található.';
                    break;
                }

                $newRole = ($targetUser['role'] === 'admin') ? 'user' : 'admin';
                $upd = $pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
                $upd->execute([':role' => $newRole, ':id' => $targetUserId]);

                $_SESSION['flash_success'] = "Szerepkör módosítva ({$targetUser['name']}): " . ($newRole === 'admin' ? 'Admin' : 'Felhasználó') . '.';
                break;

            // --- 3. HIRDETÉS FELFÜGGESZTÉSE / ÚJRAAKTIVÁLÁSA ---
            case 'toggle_listing_status':
                $listingId = (int)($_POST['listing_id'] ?? 0);
                $stmt = $pdo->prepare('SELECT title, status FROM listings WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $listingId]);
                $listing = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$listing) {
                    $_SESSION['flash_error'] = 'A hirdetés nem található.';
                    break;
                }

                if ($listing['status'] === 'sold') {
                    $_SESSION['flash_error'] = 'Eladott hirdetés státusza nem módosítható.';
                    break;
                }

                $newStatus = ($listing['status'] === 'active') ? 'inactive' : 'active';
                $upd = $pdo->prepare('UPDATE listings SET status = :status WHERE id = :id');
                $upd->execute([':status' => $newStatus, ':id' => $listingId]);

                $_SESSION['flash_success'] = ($newStatus === 'inactive')
                    ? "Hirdetés felfüggesztve: {$listing['title']}"
                    : "Hirdetés újraaktiválva: {$listing['title']}";
                break;

            // --- 4. HIRDETÉS VÉGLEGES TÖRLÉSE (KÉPEKKEL EGYÜTT) ---
            case 'delete_listing':
                $listingId = (int)($_POST['listing_id'] ?? 0);
                $stmt = $pdo->prepare('SELECT title, status FROM listings WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $listingId]);
                $listing = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$listing) {
                    $_SESSION['flash_error'] = 'A hirdetés nem található.';
                    break;
                }

                if ($listing['status'] === 'sold') {
                    $_SESSION['flash_error'] = 'Eladott hirdetés a rendelési előzmények megőrzése miatt nem törölhető véglegesen.';
                    break;
                }

                $pdo->beginTransaction();

                $imgStmt = $pdo->prepare('SELECT image_path FROM listing_images WHERE listing_id = :id');
                $imgStmt->execute([':id' => $listingId]);
                $imagePaths = $imgStmt->fetchAll(PDO::FETCH_COLUMN);

                $delImgs = $pdo->prepare('DELETE FROM listing_images WHERE listing_id = :id');
                $delImgs->execute([':id' => $listingId]);

                $delListing = $pdo->prepare('DELETE FROM listings WHERE id = :id');
                $delListing->execute([':id' => $listingId]);

                $pdo->commit();

                // Fizikai képfájlok törlése az uploads/ mappából
                foreach ($imagePaths as $relPath) {
                    $cleanRel = ltrim((string)$relPath, '/\\');
                    if (strpos($cleanRel, 'uploads/') === 0 && strpos($cleanRel, '..') === false) {
                        $fullPath = __DIR__ . '/' . $cleanRel;
                        if (is_file($fullPath)) {
                            @unlink($fullPath);
                        }
                    }
                }

                $_SESSION['flash_success'] = "A hirdetés véglegesen törölve: {$listing['title']}";
                break;

            // --- 5. ÚJ KATEGÓRIA LÉTREHOZÁSA ---
            case 'add_category':
                $catName = trim($_POST['name'] ?? '');
                $catDesc = trim($_POST['description'] ?? '');

                if (mb_strlen($catName) < 2) {
                    $_SESSION['flash_error'] = 'A kategória nevének legalább 2 karakter hosszúnak kell lennie.';
                    break;
                }

                $check = $pdo->prepare('SELECT id FROM categories WHERE LOWER(name) = LOWER(:name) LIMIT 1');
                $check->execute([':name' => $catName]);
                if ($check->fetch()) {
                    $_SESSION['flash_error'] = 'Már létezik ilyen nevű kategória.';
                    break;
                }

                $ins = $pdo->prepare('INSERT INTO categories (name, description) VALUES (:name, :description)');
                $ins->execute([
                    ':name'        => $catName,
                    ':description' => $catDesc !== '' ? $catDesc : null,
                ]);

                $_SESSION['flash_success'] = "Új kategória létrehozva: {$catName}";
                break;

            // --- 6. KATEGÓRIA SZERKESZTÉSE ---
            case 'update_category':
                $catId   = (int)($_POST['category_id'] ?? 0);
                $catName = trim($_POST['name'] ?? '');
                $catDesc = trim($_POST['description'] ?? '');

                if ($catId <= 0 || mb_strlen($catName) < 2) {
                    $_SESSION['flash_error'] = 'Érvénytelen kategória adatok.';
                    break;
                }

                $check = $pdo->prepare('SELECT id FROM categories WHERE LOWER(name) = LOWER(:name) AND id != :id LIMIT 1');
                $check->execute([':name' => $catName, ':id' => $catId]);
                if ($check->fetch()) {
                    $_SESSION['flash_error'] = 'Már létezik másik kategória ezzel a névvel.';
                    break;
                }

                $upd = $pdo->prepare('UPDATE categories SET name = :name, description = :description WHERE id = :id');
                $upd->execute([
                    ':name'        => $catName,
                    ':description' => $catDesc !== '' ? $catDesc : null,
                    ':id'          => $catId,
                ]);

                $_SESSION['flash_success'] = "Kategória frissítve: {$catName}";
                break;

            // --- 7. KATEGÓRIA TÖRLÉSE ---
            case 'delete_category':
                $catId = (int)($_POST['category_id'] ?? 0);

                $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM listings WHERE category_id = :id');
                $cntStmt->execute([':id' => $catId]);
                $listingCount = (int)$cntStmt->fetchColumn();

                if ($listingCount > 0) {
                    $_SESSION['flash_error'] = "A kategória nem törölhető, mert jelenleg {$listingCount} hirdetés tartozik hozzá.";
                    break;
                }

                $del = $pdo->prepare('DELETE FROM categories WHERE id = :id');
                $del->execute([':id' => $catId]);

                $_SESSION['flash_success'] = 'A kategória sikeresen törölve.';
                break;

            // --- 8. RENDELÉS STÁTUSZÁNAK MÓDOSÍTÁSA ---
            case 'update_order_status':
                $orderId   = (int)($_POST['order_id'] ?? 0);
                $newStatus = $_POST['status'] ?? '';
                $validOrderStatuses = ['pending', 'paid', 'shipped', 'completed', 'cancelled'];

                if ($orderId <= 0 || !in_array($newStatus, $validOrderStatuses, true)) {
                    $_SESSION['flash_error'] = 'Érvénytelen rendelési státusz.';
                    break;
                }

                $upd = $pdo->prepare('UPDATE orders SET status = :status WHERE id = :id');
                $upd->execute([':status' => $newStatus, ':id' => $orderId]);

                $_SESSION['flash_success'] = "A #{$orderId} rendelés státusza frissítve.";
                break;
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_error'] = 'Adatbázis hiba történt a művelet végrehajtása közben.';
    }

    header('Location: admin.php?tab=' . urlencode($activeTab));
    exit;
}

// --- KPI STATISZTIKÁK LEKÉRÉSE ---
$userStats = $pdo->query(
    "SELECT
        COUNT(*) AS total_users,
        COALESCE(SUM(status = 'active'), 0) AS active_users,
        COALESCE(SUM(status = 'banned'), 0) AS banned_users
     FROM users"
)->fetch(PDO::FETCH_ASSOC);

$listingStats = $pdo->query(
    "SELECT
        COALESCE(SUM(status = 'active'), 0) AS active_listings,
        COALESCE(SUM(CASE WHEN status = 'active' THEN price ELSE 0 END), 0) AS active_value,
        COALESCE(SUM(status = 'sold'), 0) AS sold_listings
     FROM listings"
)->fetch(PDO::FETCH_ASSOC);

$orderStats = $pdo->query(
    "SELECT
        COALESCE(SUM(CASE WHEN status IN ('paid', 'shipped', 'completed') THEN total_amount ELSE 0 END), 0) AS total_revenue,
        COALESCE(SUM(status IN ('pending', 'paid', 'shipped')), 0) AS open_orders
     FROM orders"
)->fetch(PDO::FETCH_ASSOC);

// --- TAB SPECIFIKUS ADATOK LEKÉRÉSE ---
$listingSearch = trim($_GET['lq'] ?? '');
$listingStatusFilter = $_GET['lstatus'] ?? 'all';

$userSearch = trim($_GET['uq'] ?? '');
$userStatusFilter = $_GET['ustatus'] ?? 'all';

$orderStatusFilter = $_GET['ostatus'] ?? 'all';
$editCategoryId = (int)($_GET['edit_cat'] ?? 0);

// 1. Hirdetések listája
$listings = [];
if ($activeTab === 'listings') {
    $where = [];
    $params = [];

    if (in_array($listingStatusFilter, ['active', 'inactive', 'sold'], true)) {
        $where[] = 'l.status = :lstatus';
        $params[':lstatus'] = $listingStatusFilter;
    }
    if ($listingSearch !== '') {
        $where[] = '(l.title LIKE :lq1 OR u.name LIKE :lq2)';
        $params[':lq1'] = '%' . $listingSearch . '%';
        $params[':lq2'] = '%' . $listingSearch . '%';
    }

    $sql = "SELECT
                l.id,
                l.title,
                l.price,
                l.status,
                l.created_at,
                c.name AS category_name,
                u.name AS seller_name,
                u.status AS seller_status,
                (
                    SELECT li.image_path
                    FROM listing_images li
                    WHERE li.listing_id = l.id
                    ORDER BY li.sort_order ASC, li.id ASC
                    LIMIT 1
                ) AS cover_image
            FROM listings l
            INNER JOIN categories c ON l.category_id = c.id
            INNER JOIN users u ON l.user_id = u.id";

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY l.created_at DESC, l.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $listings = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 2. Felhasználók listája
$users = [];
if ($activeTab === 'users') {
    $where = [];
    $params = [];

    if (in_array($userStatusFilter, ['active', 'banned'], true)) {
        $where[] = 'u.status = :ustatus';
        $params[':ustatus'] = $userStatusFilter;
    }
    if ($userSearch !== '') {
        $where[] = '(u.name LIKE :uq1 OR u.email LIKE :uq2)';
        $params[':uq1'] = '%' . $userSearch . '%';
        $params[':uq2'] = '%' . $userSearch . '%';
    }

    $sql = "SELECT
                u.id,
                u.name,
                u.email,
                u.phone,
                u.role,
                u.status,
                u.created_at,
                (SELECT COUNT(*) FROM listings l WHERE l.user_id = u.id) AS listing_count,
                (SELECT COUNT(*) FROM orders o WHERE o.buyer_id = u.id) AS order_count
            FROM users u";

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY u.id ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 3. Kategóriák listája
$categories = [];
$editingCategory = null;
if ($activeTab === 'categories') {
    $categories = $pdo->query(
        "SELECT
            c.id,
            c.name,
            c.description,
            COUNT(l.id) AS listing_count
         FROM categories c
         LEFT JOIN listings l ON l.category_id = c.id
         GROUP BY c.id, c.name, c.description
         ORDER BY c.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($editCategoryId > 0) {
        foreach ($categories as $cat) {
            if ((int)$cat['id'] === $editCategoryId) {
                $editingCategory = $cat;
                break;
            }
        }
    }
}

// 4. Rendelések listája
$orders = [];
$orderStatusLabels = [
    'pending'   => 'Függőben',
    'paid'      => 'Fizetve',
    'shipped'   => 'Szállítás alatt',
    'completed' => 'Teljesítve',
    'cancelled' => 'Törölve',
];

if ($activeTab === 'orders') {
    $where = [];
    $params = [];

    if (array_key_exists($orderStatusFilter, $orderStatusLabels)) {
        $where[] = 'o.status = :ostatus';
        $params[':ostatus'] = $orderStatusFilter;
    }

    $sql = "SELECT
                o.id,
                o.status,
                o.total_amount,
                o.delivery_address,
                o.created_at,
                buyer.name AS buyer_name,
                buyer.email AS buyer_email,
                l.id AS listing_id,
                l.title AS listing_title,
                seller.name AS seller_name
            FROM orders o
            INNER JOIN users buyer ON o.buyer_id = buyer.id
            LEFT JOIN order_items oi ON oi.order_id = o.id
            LEFT JOIN listings l ON oi.listing_id = l.id
            LEFT JOIN users seller ON oi.seller_id = seller.id";

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY o.created_at DESC, o.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-header">
    <div>
        <h1>Adminisztrációs vezérlőpult</h1>
        <p class="muted-text">Felhasználók, hirdetések, kategóriák és rendelések központi kezelése</p>
    </div>
</div>

<!-- Felső statisztikai KPI kártyák -->
<div class="admin-kpi-grid">
    <div class="kpi-card">
        <span class="kpi-label">Regisztrált felhasználók</span>
        <strong class="kpi-value"><?= (int)$userStats['total_users'] ?> fő</strong>
        <span class="kpi-sub">
            <?= (int)$userStats['active_users'] ?> aktív &bull; <?= (int)$userStats['banned_users'] ?> tiltott
        </span>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Aktív hirdetések</span>
        <strong class="kpi-value"><?= (int)$listingStats['active_listings'] ?> db</strong>
        <span class="kpi-sub">
            Kínálati érték: <?= number_format((float)$listingStats['active_value'], 0, ',', ' ') ?> Ft
        </span>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Eladott termékek és bevétel</span>
        <strong class="kpi-value"><?= number_format((float)$orderStats['total_revenue'], 0, ',', ' ') ?> Ft</strong>
        <span class="kpi-sub">
            Összesen <?= (int)$listingStats['sold_listings'] ?> eladott hirdetés
        </span>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Folyamatban lévő rendelések</span>
        <strong class="kpi-value"><?= (int)$orderStats['open_orders'] ?> db</strong>
        <span class="kpi-sub">Függőben, fizetve vagy szállítás alatt</span>
    </div>
</div>

<!-- Navigációs fülek -->
<nav class="admin-tabs" aria-label="Admin szekciók">
    <a href="admin.php?tab=listings" class="admin-tab <?= $activeTab === 'listings' ? 'active' : '' ?>">
        Hirdetések moderálása
    </a>
    <a href="admin.php?tab=users" class="admin-tab <?= $activeTab === 'users' ? 'active' : '' ?>">
        Felhasználók kezelése
    </a>
    <a href="admin.php?tab=categories" class="admin-tab <?= $activeTab === 'categories' ? 'active' : '' ?>">
        Kategóriák
    </a>
    <a href="admin.php?tab=orders" class="admin-tab <?= $activeTab === 'orders' ? 'active' : '' ?>">
        Rendelések
    </a>
</nav>

<div class="admin-panel">
    <?php if ($activeTab === 'listings'): ?>
        <!-- ==================== 1. HIRDETÉSEK MODERÁLÁSA ==================== -->
        <div class="admin-panel-header">
            <h2>Hirdetések moderálása (<?= count($listings) ?>)</h2>
            <form method="GET" action="admin.php" class="admin-filter-form">
                <input type="hidden" name="tab" value="listings">
                <input
                    type="text"
                    name="lq"
                    placeholder="Keresés címre vagy eladóra..."
                    value="<?= htmlspecialchars($listingSearch, ENT_QUOTES, 'UTF-8') ?>"
                >
                <select name="lstatus">
                    <option value="all" <?= $listingStatusFilter === 'all' ? 'selected' : '' ?>>Minden státusz</option>
                    <option value="active" <?= $listingStatusFilter === 'active' ? 'selected' : '' ?>>Aktív</option>
                    <option value="inactive" <?= $listingStatusFilter === 'inactive' ? 'selected' : '' ?>>Felfüggesztett</option>
                    <option value="sold" <?= $listingStatusFilter === 'sold' ? 'selected' : '' ?>>Eladott</option>
                </select>
                <button type="submit" class="btn-primary btn-sm">Szűrés</button>
            </form>
        </div>

        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Termék</th>
                        <th>Kategória</th>
                        <th>Ár</th>
                        <th>Eladó</th>
                        <th>Státusz</th>
                        <th>Műveletek</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($listings)): ?>
                        <tr>
                            <td colspan="7" class="empty-cell">Nincs a szűrésnek megfelelő hirdetés.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($listings as $item): ?>
                            <tr>
                                <td>#<?= (int)$item['id'] ?></td>
                                <td>
                                    <div class="table-product">
                                        <?php if (!empty($item['cover_image'])): ?>
                                            <img src="<?= htmlspecialchars($item['cover_image'], ENT_QUOTES, 'UTF-8') ?>" alt="" class="table-thumb">
                                        <?php else: ?>
                                            <div class="table-thumb no-image">Nincs</div>
                                        <?php endif; ?>
                                        <div>
                                            <a href="listing.php?id=<?= (int)$item['id'] ?>" target="_blank" class="table-link">
                                                <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                                            </a>
                                            <div class="muted-small"><?= htmlspecialchars($item['created_at'], ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($item['category_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><strong><?= number_format((float)$item['price'], 0, ',', ' ') ?> Ft</strong></td>
                                <td>
                                    <?= htmlspecialchars($item['seller_name'], ENT_QUOTES, 'UTF-8') ?>
                                    <?php if ($item['seller_status'] === 'banned'): ?>
                                        <span class="status-pill status-banned">Tiltott eladó</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($item['status'] === 'active'): ?>
                                        <span class="status-pill status-active">Aktív</span>
                                    <?php elseif ($item['status'] === 'inactive'): ?>
                                        <span class="status-pill status-inactive">Felfüggesztve</span>
                                    <?php else: ?>
                                        <span class="status-pill status-sold">Eladott</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="action-group">
                                        <?php if ($item['status'] !== 'sold'): ?>
                                            <form method="POST" action="admin.php?tab=listings">
                                                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                                <input type="hidden" name="tab" value="listings">
                                                <input type="hidden" name="action" value="toggle_listing_status">
                                                <input type="hidden" name="listing_id" value="<?= (int)$item['id'] ?>">
                                                <button type="submit" class="btn-secondary btn-sm">
                                                    <?= $item['status'] === 'active' ? 'Felfüggesztés' : 'Aktiválás' ?>
                                                </button>
                                            </form>

                                            <form method="POST" action="admin.php?tab=listings" onsubmit="return confirm('Biztosan véglegesen törlöd ezt a hirdetést és a hozzá tartozó képeket?');">
                                                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                                <input type="hidden" name="tab" value="listings">
                                                <input type="hidden" name="action" value="delete_listing">
                                                <input type="hidden" name="listing_id" value="<?= (int)$item['id'] ?>">
                                                <button type="submit" class="btn-danger btn-sm">Törlés</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="muted-small">Lezárt tétel</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($activeTab === 'users'): ?>
        <!-- ==================== 2. FELHASZNÁLÓK KEZELÉSE ==================== -->
        <div class="admin-panel-header">
            <h2>Felhasználók kezelése (<?= count($users) ?>)</h2>
            <form method="GET" action="admin.php" class="admin-filter-form">
                <input type="hidden" name="tab" value="users">
                <input
                    type="text"
                    name="uq"
                    placeholder="Keresés névre vagy e-mailre..."
                    value="<?= htmlspecialchars($userSearch, ENT_QUOTES, 'UTF-8') ?>"
                >
                <select name="ustatus">
                    <option value="all" <?= $userStatusFilter === 'all' ? 'selected' : '' ?>>Minden állapot</option>
                    <option value="active" <?= $userStatusFilter === 'active' ? 'selected' : '' ?>>Aktív</option>
                    <option value="banned" <?= $userStatusFilter === 'banned' ? 'selected' : '' ?>>Tiltott</option>
                </select>
                <button type="submit" class="btn-primary btn-sm">Szűrés</button>
            </form>
        </div>

        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Név / E-mail</th>
                        <th>Telefon</th>
                        <th>Aktivitás</th>
                        <th>Szerepkör</th>
                        <th>Állapot</th>
                        <th>Műveletek</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                        <tr>
                            <td colspan="7" class="empty-cell">Nincs a keresésnek megfelelő felhasználó.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($users as $u): ?>
                            <?php $isSelf = ((int)$u['id'] === $currentAdminId); ?>
                            <tr>
                                <td>#<?= (int)$u['id'] ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if ($isSelf): ?>
                                        <span class="badge">Te</span>
                                    <?php endif; ?>
                                    <div class="muted-small"><?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td><?= htmlspecialchars($u['phone'] ?: '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <span class="muted-small">
                                        <?= (int)$u['listing_count'] ?> hirdetés &bull; <?= (int)$u['order_count'] ?> vásárlás
                                    </span>
                                </td>
                                <td>
                                    <span class="status-pill <?= $u['role'] === 'admin' ? 'status-admin' : 'status-inactive' ?>">
                                        <?= $u['role'] === 'admin' ? 'Admin' : 'Felhasználó' ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="status-pill <?= $u['status'] === 'active' ? 'status-active' : 'status-banned' ?>">
                                        <?= $u['status'] === 'active' ? 'Aktív' : 'Tiltott' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($isSelf): ?>
                                        <span class="muted-small">Saját fiók</span>
                                    <?php else: ?>
                                        <div class="action-group">
                                            <form method="POST" action="admin.php?tab=users">
                                                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                                <input type="hidden" name="tab" value="users">
                                                <input type="hidden" name="action" value="toggle_user_status">
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="<?= $u['status'] === 'active' ? 'btn-danger' : 'btn-primary' ?> btn-sm">
                                                    <?= $u['status'] === 'active' ? 'Tiltás' : 'Feloldás' ?>
                                                </button>
                                            </form>

                                            <form method="POST" action="admin.php?tab=users">
                                                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                                <input type="hidden" name="tab" value="users">
                                                <input type="hidden" name="action" value="toggle_user_role">
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="btn-secondary btn-sm">
                                                    <?= $u['role'] === 'admin' ? 'Admin elvétele' : 'Adminná tétel' ?>
                                                </button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($activeTab === 'categories'): ?>
        <!-- ==================== 3. KATEGÓRIÁK MENEDZSELÉSE ==================== -->
        <div class="admin-panel-header">
            <h2>Kategóriák kezelése (<?= count($categories) ?>)</h2>
        </div>

        <!-- Új kategória felvétele vagy meglévő szerkesztése -->
        <div class="category-form-box">
            <h3><?= $editingCategory ? 'Kategória szerkesztése (#' . (int)$editingCategory['id'] . ')' : 'Új kategória hozzáadása' ?></h3>
            <form method="POST" action="admin.php?tab=categories" class="category-inline-form">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                <input type="hidden" name="tab" value="categories">
                <input type="hidden" name="action" value="<?= $editingCategory ? 'update_category' : 'add_category' ?>">
                <?php if ($editingCategory): ?>
                    <input type="hidden" name="category_id" value="<?= (int)$editingCategory['id'] ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label for="cat_name">Kategória neve *</label>
                    <input
                        type="text"
                        id="cat_name"
                        name="name"
                        placeholder="Pl. Játékok és konzolok"
                        value="<?= htmlspecialchars($editingCategory['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="cat_desc">Leírás</label>
                    <input
                        type="text"
                        id="cat_desc"
                        name="description"
                        placeholder="Rövid leírás a kategóriáról..."
                        value="<?= htmlspecialchars($editingCategory['description'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                    >
                </div>

                <div class="action-group" style="align-self: flex-end; margin-bottom: 14px;">
                    <button type="submit" class="btn-primary btn-sm">
                        <?= $editingCategory ? 'Módosítás mentése' : 'Hozzáadás' ?>
                    </button>
                    <?php if ($editingCategory): ?>
                        <a href="admin.php?tab=categories" class="btn-secondary btn-sm">Mégse</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Kategória neve</th>
                        <th>Leírás</th>
                        <th>Hirdetések</th>
                        <th>Műveletek</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($categories as $cat): ?>
                        <tr>
                            <td>#<?= (int)$cat['id'] ?></td>
                            <td><strong><?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                            <td><?= htmlspecialchars($cat['description'] ?: '—', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= (int)$cat['listing_count'] ?> db</td>
                            <td>
                                <div class="action-group">
                                    <a href="admin.php?tab=categories&edit_cat=<?= (int)$cat['id'] ?>" class="btn-secondary btn-sm">
                                        Szerkesztés
                                    </a>

                                    <?php if ((int)$cat['listing_count'] === 0): ?>
                                        <form method="POST" action="admin.php?tab=categories" onsubmit="return confirm('Biztosan törlöd ezt az üres kategóriát?');">
                                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                            <input type="hidden" name="tab" value="categories">
                                            <input type="hidden" name="action" value="delete_category">
                                            <input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
                                            <button type="submit" class="btn-danger btn-sm">Törlés</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="muted-small" title="Csak üres kategória törölhető">Használatban</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php elseif ($activeTab === 'orders'): ?>
        <!-- ==================== 4. RENDELÉSEK FELÜGYELETE ==================== -->
        <div class="admin-panel-header">
            <h2>Rendelések felügyelete (<?= count($orders) ?>)</h2>
            <form method="GET" action="admin.php" class="admin-filter-form">
                <input type="hidden" name="tab" value="orders">
                <select name="ostatus">
                    <option value="all" <?= $orderStatusFilter === 'all' ? 'selected' : '' ?>>Minden státusz</option>
                    <?php foreach ($orderStatusLabels as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $orderStatusFilter === $key ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn-primary btn-sm">Szűrés</button>
            </form>
        </div>

        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Rendelés</th>
                        <th>Termék</th>
                        <th>Vevő / Eladó</th>
                        <th>Szállítás és fizetés</th>
                        <th>Összeg</th>
                        <th>Státusz módosítása</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($orders)): ?>
                        <tr>
                            <td colspan="6" class="empty-cell">Nincs megjeleníthető rendelés.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $ord): ?>
                            <tr>
                                <td>
                                    <strong>#<?= (int)$ord['id'] ?></strong>
                                    <div class="muted-small"><?= htmlspecialchars($ord['created_at'], ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($ord['listing_id'])): ?>
                                        <a href="listing.php?id=<?= (int)$ord['listing_id'] ?>" target="_blank" class="table-link">
                                            <?= htmlspecialchars($ord['listing_title'], ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="muted-small">Törölt termék</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><strong>Vevő:</strong> <?= htmlspecialchars($ord['buyer_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="muted-small"><strong>Eladó:</strong> <?= htmlspecialchars($ord['seller_name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td style="max-width: 260px;">
                                    <span class="muted-small"><?= htmlspecialchars($ord['delivery_address'], ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td><strong><?= number_format((float)$ord['total_amount'], 0, ',', ' ') ?> Ft</strong></td>
                                <td>
                                    <form method="POST" action="admin.php?tab=orders" class="action-group">
                                        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                        <input type="hidden" name="tab" value="orders">
                                        <input type="hidden" name="action" value="update_order_status">
                                        <input type="hidden" name="order_id" value="<?= (int)$ord['id'] ?>">
                                        <select name="status" class="compact-select">
                                            <?php foreach ($orderStatusLabels as $key => $label): ?>
                                                <option value="<?= $key ?>" <?= $ord['status'] === $key ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn-primary btn-sm">Mentés</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>