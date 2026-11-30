<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/header.php';

$searchQuery = trim($_GET['q'] ?? '');
$selectedCategory = (int)($_GET['category'] ?? 0);

$conditionLabels = [
    'new'      => 'Új',
    'like_new' => 'Újszerű',
    'good'     => 'Jó állapotú',
    'fair'     => 'Használt',
];

// Kategóriák lekérése a szűrőhöz
$categories = [];
try {
    $catStmt = $pdo->query('SELECT id, name FROM categories ORDER BY name ASC');
    $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $categories = [];
}

// Aktív hirdetések lekérése szűréssel
$listings = [];
$error = '';

try {
    $sql = "
        SELECT
            l.id,
            l.title,
            l.price,
            l.`condition`,
            l.created_at,
            c.name AS category_name,
            u.name AS seller_name,
            (
                SELECT li.image_path
                FROM listing_images li
                WHERE li.listing_id = l.id
                ORDER BY li.sort_order ASC, li.id ASC
                LIMIT 1
            ) AS cover_image
        FROM listings l
        INNER JOIN categories c ON l.category_id = c.id
        INNER JOIN users u ON l.user_id = u.id
        WHERE l.status = 'active'
          AND u.status = 'active'
    ";

    $params = [];

    if ($searchQuery !== '') {
        $sql .= " AND (l.title LIKE :q_title OR l.description LIKE :q_desc)";
        $likeValue = '%' . $searchQuery . '%';
        $params[':q_title'] = $likeValue;
        $params[':q_desc'] = $likeValue;
    }

    if ($selectedCategory > 0) {
        $sql .= " AND l.category_id = :category_id";
        $params[':category_id'] = $selectedCategory;
    }

    $sql .= " ORDER BY l.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $listings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error = 'Nem sikerült betölteni a hirdetéseket.';
}
?>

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

<section class="page-header">
    <div>
        <h1>Aktuális hirdetések</h1>
        <p class="subtitle">Böngéssz a meghirdetett termékek között, vagy add fel saját hirdetésedet.</p>
    </div>
    <?php if (isset($_SESSION['user_id'])): ?>
        <a href="create_listing.php" class="btn-primary">+ Új hirdetés</a>
    <?php endif; ?>
</section>

<form action="index.php" method="GET" class="filter-bar">
    <div class="filter-group filter-search">
        <input
            type="text"
            name="q"
            value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="Keresés név vagy leírás alapján..."
        >
    </div>

    <div class="filter-group">
        <select name="category">
            <option value="0">Minden kategória</option>
            <?php foreach ($categories as $cat): ?>
                <option
                    value="<?= (int)$cat['id'] ?>"
                    <?= ($selectedCategory === (int)$cat['id']) ? 'selected' : '' ?>
                >
                    <?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="filter-actions">
        <button type="submit" class="btn-primary">Keresés</button>
        <?php if ($searchQuery !== '' || $selectedCategory > 0): ?>
            <a href="index.php" class="btn-secondary">Szűrők törlése</a>
        <?php endif; ?>
    </div>
</form>

<?php if ($error !== ''): ?>
    <div class="alert alert-error">
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php elseif (empty($listings)): ?>
    <div class="empty-state">
        <p>Nincs a keresési feltételeknek megfelelő aktív hirdetés.</p>
        <?php if ($searchQuery !== '' || $selectedCategory > 0): ?>
            <a href="index.php" class="btn-primary">Összes hirdetés mutatása</a>
        <?php elseif (isset($_SESSION['user_id'])): ?>
            <a href="create_listing.php" class="btn-primary">Add fel az első hirdetést!</a>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="listings-grid">
        <?php foreach ($listings as $item): ?>
            <article class="listing-card">
                <a href="listing.php?id=<?= (int)$item['id'] ?>" class="listing-thumb">
                    <?php if (!empty($item['cover_image'])): ?>
                        <img
                            src="<?= htmlspecialchars($item['cover_image'], ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                        >
                    <?php else: ?>
                        <div class="no-image">Nincs kép</div>
                    <?php endif; ?>
                </a>

                <div class="listing-body">
                    <div class="listing-meta">
                        <span class="badge"><?= htmlspecialchars($item['category_name'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="condition-tag">
                            <?= htmlspecialchars($conditionLabels[$item['condition']] ?? $item['condition'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <h2 class="listing-title">
                        <a href="listing.php?id=<?= (int)$item['id'] ?>">
                            <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                    </h2>

                    <p class="listing-price">
                        <?= number_format((float)$item['price'], 0, ',', ' ') ?> Ft
                    </p>

                    <div class="listing-footer">
                        <span class="seller-name">Eladó: <?= htmlspecialchars($item['seller_name'], ENT_QUOTES, 'UTF-8') ?></span>
                        <a href="listing.php?id=<?= (int)$item['id'] ?>" class="btn-primary btn-sm">Megtekintés</a>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>