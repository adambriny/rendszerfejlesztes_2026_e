<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Csak bejelentkezett felhasználó vásárolhat
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';

$currentUserId = (int)$_SESSION['user_id'];
$listingId = (int)($_POST['listing_id'] ?? $_GET['listing_id'] ?? 0);

if ($listingId <= 0) {
    $_SESSION['flash_error'] = 'Érvénytelen termékazonosító.';
    header('Location: index.php');
    exit;
}

// Termék és eladó adatainak lekérése
try {
    $stmt = $pdo->prepare(
        "SELECT
            l.id,
            l.user_id AS seller_id,
            l.title,
            l.price,
            l.status,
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
         INNER JOIN users u ON l.user_id = u.id
         WHERE l.id = :id
         LIMIT 1"
    );
    $stmt->execute([':id' => $listingId]);
    $listing = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $listing = null;
}

if (!$listing) {
    $_SESSION['flash_error'] = 'A kiválasztott termék nem található.';
    header('Location: index.php');
    exit;
}

if ($listing['status'] !== 'active' || $listing['seller_status'] !== 'active') {
    $_SESSION['flash_error'] = 'Ez a termék már nem elérhető.';
    header('Location: index.php');
    exit;
}

if ((int)$listing['seller_id'] === $currentUserId) {
    $_SESSION['flash_error'] = 'A saját hirdetésedet nem vásárolhatod meg.';
    header('Location: listing.php?id=' . $listingId);
    exit;
}

$counties = [
    'Budapest',
    'Bács-Kiskun',
    'Baranya',
    'Békés',
    'Borsod-Abaúj-Zemplén',
    'Csongrád-Csanád',
    'Fejér',
    'Győr-Moson-Sopron',
    'Hajdú-Bihar',
    'Heves',
    'Jász-Nagykun-Szolnok',
    'Komárom-Esztergom',
    'Nógrád',
    'Pest',
    'Somogy',
    'Szabolcs-Szatmár-Bereg',
    'Tolna',
    'Vas',
    'Veszprém',
    'Zala',
];

$paymentMethods = [
    'cash'     => 'Készpénz (átvételkor)',
    'card'     => 'Bankkártya',
    'transfer' => 'Banki átutalás',
];

$errors = [];

// Űrlap mezők alapértékei
$billingZip     = '';
$billingCounty  = '';
$billingCity    = '';
$billingStreet  = '';

$shippingZip    = '';
$shippingCounty = '';
$shippingCity   = '';
$shippingStreet = '';

$paymentMethod  = 'cash';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $billingZip     = trim($_POST['billing_zip'] ?? '');
    $billingCounty  = trim($_POST['billing_county'] ?? '');
    $billingCity    = trim($_POST['billing_city'] ?? '');
    $billingStreet  = trim($_POST['billing_street'] ?? '');

    $shippingZip    = trim($_POST['shipping_zip'] ?? '');
    $shippingCounty = trim($_POST['shipping_county'] ?? '');
    $shippingCity   = trim($_POST['shipping_city'] ?? '');
    $shippingStreet = trim($_POST['shipping_street'] ?? '');

    $paymentMethod  = $_POST['payment_method'] ?? '';

    // Számlázási cím validálása
    if (!preg_match('/^\d{4}$/', $billingZip)) {
        $errors[] = 'A számlázási irányítószámnak 4 számjegyből kell állnia.';
    }
    if (!in_array($billingCounty, $counties, true)) {
        $errors[] = 'Válaszd ki a számlázási megyét.';
    }
    if (mb_strlen($billingCity) < 2) {
        $errors[] = 'Add meg a számlázási várost.';
    }
    if (mb_strlen($billingStreet) < 3) {
        $errors[] = 'Add meg a számlázási utcát és házszámot.';
    }

    // Szállítási cím validálása
    if (!preg_match('/^\d{4}$/', $shippingZip)) {
        $errors[] = 'A szállítási irányítószámnak 4 számjegyből kell állnia.';
    }
    if (!in_array($shippingCounty, $counties, true)) {
        $errors[] = 'Válaszd ki a szállítási megyét.';
    }
    if (mb_strlen($shippingCity) < 2) {
        $errors[] = 'Add meg a szállítási várost.';
    }
    if (mb_strlen($shippingStreet) < 3) {
        $errors[] = 'Add meg a szállítási utcát és házszámot.';
    }

    // Fizetési mód validálása
    if (!array_key_exists($paymentMethod, $paymentMethods)) {
        $errors[] = 'Válassz érvényes fizetési módot.';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // Hirdetés zárolása és újbóli státusz-ellenőrzése párhuzamos vásárlás ellen
            $lockStmt = $pdo->prepare(
                'SELECT id, user_id, price, status
                 FROM listings
                 WHERE id = :id
                 FOR UPDATE'
            );
            $lockStmt->execute([':id' => $listingId]);
            $lockedListing = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (!$lockedListing || $lockedListing['status'] !== 'active') {
                throw new RuntimeException('Sajnos ezt a terméket időközben már megvásárolták.');
            }

            $deliveryAddress = sprintf(
                '%s %s (%s), %s | Fizetés: %s',
                $shippingZip,
                $shippingCity,
                $shippingCounty,
                $shippingStreet,
                $paymentMethods[$paymentMethod]
            );
            $deliveryAddress = mb_substr($deliveryAddress, 0, 255);

            $orderStatus = ($paymentMethod === 'card') ? 'paid' : 'pending';
            $totalAmount = (float)$lockedListing['price'];

            // 1. Rendelés beszúrása
            $orderStmt = $pdo->prepare(
                'INSERT INTO orders (buyer_id, status, total_amount, delivery_address)
                 VALUES (:buyer_id, :status, :total_amount, :delivery_address)'
            );
            $orderStmt->execute([
                ':buyer_id'         => $currentUserId,
                ':status'           => $orderStatus,
                ':total_amount'     => $totalAmount,
                ':delivery_address' => $deliveryAddress,
            ]);

            $orderId = (int)$pdo->lastInsertId();

            // 2. Rendelési tétel rögzítése
            $itemStmt = $pdo->prepare(
                'INSERT INTO order_items (order_id, listing_id, seller_id, unit_price, quantity)
                 VALUES (:order_id, :listing_id, :seller_id, :unit_price, 1)'
            );
            $itemStmt->execute([
                ':order_id'   => $orderId,
                ':listing_id' => $listingId,
                ':seller_id'  => (int)$lockedListing['user_id'],
                ':unit_price' => $totalAmount,
            ]);

            // 3. Hirdetés státuszának módosítása eladottra
            $updateListingStmt = $pdo->prepare(
                "UPDATE listings SET status = 'sold' WHERE id = :id"
            );
            $updateListingStmt->execute([':id' => $listingId]);

            $pdo->commit();

            $_SESSION['flash_success'] = 'Sikeres rendelés! A rendelésedet rögzítettük (Rendelésszám: #' . $orderId . ').';
            header('Location: index.php');
            exit;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['flash_error'] = $e->getMessage();
            header('Location: index.php');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Adatbázis hiba történt a rendelés véglegesítése közben.';
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div style="margin-bottom: 16px;">
    <a href="listing.php?id=<?= (int)$listing['id'] ?>" class="btn-secondary btn-sm">&larr; Vissza a termékhez</a>
</div>

<div class="checkout-layout">
    <h1>Rendelés véglegesítése</h1>

    <!-- Kiválasztott termék összegzése -->
    <div class="checkout-summary">
        <div class="checkout-product">
            <?php if (!empty($listing['cover_image'])): ?>
                <img
                    src="<?= htmlspecialchars($listing['cover_image'], ENT_QUOTES, 'UTF-8') ?>"
                    alt="<?= htmlspecialchars($listing['title'], ENT_QUOTES, 'UTF-8') ?>"
                    class="checkout-thumb"
                >
            <?php else: ?>
                <div class="checkout-thumb no-image">Nincs kép</div>
            <?php endif; ?>

            <div>
                <span class="badge"><?= htmlspecialchars($listing['category_name'], ENT_QUOTES, 'UTF-8') ?></span>
                <h2><?= htmlspecialchars($listing['title'], ENT_QUOTES, 'UTF-8') ?></h2>
                <p class="muted-text">Eladó: <?= htmlspecialchars($listing['seller_name'], ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </div>

        <div class="checkout-total">
            <span>Fizetendő összeg:</span>
            <strong><?= number_format((float)$listing['price'], 0, ',', ' ') ?> Ft</strong>
        </div>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form action="checkout.php" method="POST" novalidate>
        <input type="hidden" name="listing_id" value="<?= (int)$listing['id'] ?>">

        <!-- 1. Számlázási cím -->
        <section class="checkout-section">
            <h3>1. Számlázási cím</h3>

            <div class="form-row">
                <div class="form-group">
                    <label for="billing_zip">Irányítószám *</label>
                    <input
                        type="text"
                        id="billing_zip"
                        name="billing_zip"
                        maxlength="4"
                        placeholder="Pl. 6720"
                        value="<?= htmlspecialchars($billingZip, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="billing_county">Megye *</label>
                    <select id="billing_county" name="billing_county" required>
                        <option value="">-- Válassz megyét --</option>
                        <?php foreach ($counties as $county): ?>
                            <option value="<?= htmlspecialchars($county, ENT_QUOTES, 'UTF-8') ?>" <?= ($billingCounty === $county) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($county, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="billing_city">Város *</label>
                    <input
                        type="text"
                        id="billing_city"
                        name="billing_city"
                        placeholder="Pl. Szeged"
                        value="<?= htmlspecialchars($billingCity, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="billing_street">Utca és házszám *</label>
                    <input
                        type="text"
                        id="billing_street"
                        name="billing_street"
                        placeholder="Pl. Kárász utca 12."
                        value="<?= htmlspecialchars($billingStreet, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                </div>
            </div>
        </section>

        <!-- 2. Szállítási cím -->
        <section class="checkout-section">
            <div class="section-header-row">
                <h3>2. Szállítási cím</h3>
                <button type="button" id="copyAddressBtn" class="btn-secondary btn-sm">
                    A két cím megegyezik
                </button>
            </div>
            <p id="copyFeedback" class="copy-feedback" aria-live="polite"></p>

            <div class="form-row">
                <div class="form-group">
                    <label for="shipping_zip">Irányítószám *</label>
                    <input
                        type="text"
                        id="shipping_zip"
                        name="shipping_zip"
                        maxlength="4"
                        placeholder="Pl. 6720"
                        value="<?= htmlspecialchars($shippingZip, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="shipping_county">Megye *</label>
                    <select id="shipping_county" name="shipping_county" required>
                        <option value="">-- Válassz megyét --</option>
                        <?php foreach ($counties as $county): ?>
                            <option value="<?= htmlspecialchars($county, ENT_QUOTES, 'UTF-8') ?>" <?= ($shippingCounty === $county) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($county, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="shipping_city">Város *</label>
                    <input
                        type="text"
                        id="shipping_city"
                        name="shipping_city"
                        placeholder="Pl. Szeged"
                        value="<?= htmlspecialchars($shippingCity, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="shipping_street">Utca és házszám *</label>
                    <input
                        type="text"
                        id="shipping_street"
                        name="shipping_street"
                        placeholder="Pl. Kárász utca 12."
                        value="<?= htmlspecialchars($shippingStreet, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                </div>
            </div>
        </section>

        <!-- 3. Fizetési mód -->
        <section class="checkout-section">
            <h3>3. Fizetési mód</h3>

            <div class="payment-options">
                <?php foreach ($paymentMethods as $key => $label): ?>
                    <label class="payment-option">
                        <input
                            type="radio"
                            name="payment_method"
                            value="<?= $key ?>"
                            <?= ($paymentMethod === $key) ? 'checked' : '' ?>
                        >
                        <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>

        <button type="submit" class="btn-primary btn-full checkout-submit">
            Rendelés véglegesítése
        </button>
    </form>
</div>

<script>
document.getElementById('copyAddressBtn').addEventListener('click', function () {
    document.getElementById('shipping_zip').value    = document.getElementById('billing_zip').value;
    document.getElementById('shipping_county').value = document.getElementById('billing_county').value;
    document.getElementById('shipping_city').value   = document.getElementById('billing_city').value;
    document.getElementById('shipping_street').value = document.getElementById('billing_street').value;

    const feedback = document.getElementById('copyFeedback');
    feedback.textContent = 'A számlázási cím adatai átmásolva a szállítási címhez.';
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>