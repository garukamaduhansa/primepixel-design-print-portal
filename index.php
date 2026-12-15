<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$host = 'localhost';
$dbname = 'primepixel_db';
$dbUser = 'root';
$dbPass = '';

const DEFAULT_HERO_IMAGE = 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=800&q=85';
const DEFAULT_SERVICE_IMAGE = 'https://images.unsplash.com/photo-1626785774573-4b799315345d?w=600&q=80';
const ADMIN_SECURITY_CODE = 'YOUR CODE';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $dbUser, $dbPass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Database Connection Failed: " . $e->getMessage());
}

// Auto-create hero_settings table if not exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS hero_settings (
        id INT PRIMARY KEY,
        hero_image VARCHAR(255) NOT NULL
    )");
    $heroCount = (int)$pdo->query("SELECT COUNT(*) FROM hero_settings WHERE id = 1")->fetchColumn();
    if ($heroCount === 0) {
        $pdo->prepare("INSERT INTO hero_settings (id, hero_image) VALUES (1, ?)")
            ->execute([DEFAULT_HERO_IMAGE]);
    }
} catch (PDOException $e) {
    // Ignore if already initialized
}

// Auto-create special_messages table for Contact Us inquiries
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS special_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NULL,
        sender_name VARCHAR(120) NOT NULL,
        sender_contact VARCHAR(120) NOT NULL,
        message TEXT NOT NULL,
        is_seen TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
} catch (PDOException $e) {
    // Ignore if already initialized
}

// Ensure orders table has user_notified column
try {
    $cols = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('user_notified', $cols, true)) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN user_notified TINYINT(1) NOT NULL DEFAULT 1");
    }
} catch (PDOException $e) {
    // Ignore
}

// Ensure services table has sort_order column
try {
    $sCols = $pdo->query("SHOW COLUMNS FROM services")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('sort_order', $sCols, true)) {
        $pdo->exec("ALTER TABLE services ADD COLUMN sort_order INT NOT NULL DEFAULT 0");
        $existingSrvs = $pdo->query("SELECT id FROM services ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $pos = 1;
        foreach ($existingSrvs as $sid) {
            $pdo->prepare("UPDATE services SET sort_order = ? WHERE id = ?")->execute([$pos++, intval($sid)]);
        }
    }
} catch (PDOException $e) {
    // Ignore
}

// Auto-seed default admin ONLY if no admin exists yet
try {
    $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    if ($adminCount === 0) {
        $hash = password_hash('admin123', PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO users (username, email, phone, password, role) VALUES ('admin', 'admin@primepixel.lk', '0762566641', ?, 'admin')")
            ->execute([$hash]);
    }
} catch (PDOException $e) {
    // Ignore
}

function logActivity($pdo, $action) {
    try {
        $userId = $_SESSION['user_id'] ?? null;
        $uname = $_SESSION['username'] ?? 'Guest Visitor';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $stmt = $pdo->prepare("INSERT INTO activity_logs (user_id, username, action, ip_address) VALUES (?, ?, ?, ?)");
        $stmt->execute([$userId, $uname, $action, $ip]);
    } catch (PDOException $e) {
        // Ignore logging error
    }
}

function uploadAllowedImage($fileInputName, $targetSubdir, $prefix) {
    if (!isset($_FILES[$fileInputName]) || $_FILES[$fileInputName]['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => null];
    }
    $allowedExt = ['jpg', 'jpeg', 'png', 'webp'];
    $origName = $_FILES[$fileInputName]['name'];
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        return ['ok' => false, 'error' => 'Only JPG, PNG, and WEBP images are allowed.'];
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $_FILES[$fileInputName]['tmp_name']);
    finfo_close($finfo);
    $allowedMime = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMime, true)) {
        return ['ok' => false, 'error' => 'Invalid image file format.'];
    }

    $dir = __DIR__ . '/' . trim($targetSubdir, '/') . '/';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $fileName = $prefix . '_' . time() . '_' . rand(100, 999) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$fileInputName]['tmp_name'], $dir . $fileName)) {
        return ['ok' => false, 'error' => 'Failed to save uploaded image.'];
    }
    return ['ok' => true, 'filename' => $fileName];
}

function deleteLocalFileIfExists($subdir, $filename) {
    if (!$filename || strpos($filename, 'http') === 0) {
        return;
    }
    $safeName = basename($filename);
    $path = __DIR__ . '/' . trim($subdir, '/') . '/' . $safeName;
    if (is_file($path)) {
        @unlink($path);
    }
}

// Logout handler
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    session_destroy();
    header('Location: index.php');
    exit;
}

// AJAX handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $ajax = $_POST['ajax_action'];

    if ($ajax === 'register') {
        $username = trim($_POST['username'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === '' || $email === '' || $password === '') {
            echo json_encode(['status' => 'error', 'message' => 'Please fill username, email, and password.']);
            exit;
        }
        if (strlen($password) < 4) {
            echo json_encode(['status' => 'error', 'message' => 'Password must be at least 4 characters.']);
            exit;
        }

        try {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (username, email, phone, password, role) VALUES (?, ?, ?, ?, 'user')");
            $stmt->execute([$username, $email, $phone, $hashed]);

            session_regenerate_id(true);
            $_SESSION['user_id'] = $pdo->lastInsertId();
            $_SESSION['username'] = $username;
            $_SESSION['role'] = 'user';

            logActivity($pdo, "Registered customer account ($email)");
            echo json_encode([
                'status' => 'success',
                'role' => 'user',
                'show_promo' => true,
                'message' => 'Account created! You can now place orders.'
            ]);
        } catch (PDOException $e) {
            echo json_encode(['status' => 'error', 'message' => 'Username or Email already exists!']);
        }
        exit;
    }

    if ($ajax === 'login') {
        $loginInput = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?) LIMIT 1");
        $stmt->execute([$loginInput, $loginInput]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];

            logActivity($pdo, "Logged into account");
            echo json_encode([
                'status' => 'success',
                'role' => $user['role'],
                'show_promo' => ($user['role'] !== 'admin'),
                'message' => 'Welcome back, ' . $user['username'] . '!'
            ]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Invalid username/email or password!']);
        }
        exit;
    }

    if ($ajax === 'change_user_password') {
        if (!isset($_SESSION['user_id'])) {
            echo json_encode(['status' => 'error', 'message' => 'Please sign in first.']);
            exit;
        }
        $currentPass = $_POST['current_password'] ?? '';
        $newPass = $_POST['new_password'] ?? '';

        if (strlen($newPass) < 4) {
            echo json_encode(['status' => 'error', 'message' => 'New password must be at least 4 characters.']);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([intval($_SESSION['user_id'])]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($currentPass, $user['password'])) {
            echo json_encode(['status' => 'error', 'message' => 'Current password is incorrect!']);
            exit;
        }

        $newHash = password_hash($newPass, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$newHash, intval($user['id'])]);
        logActivity($pdo, "Changed account password");
        echo json_encode(['status' => 'success', 'message' => 'Password updated! Use your new password next time you sign in.']);
        exit;
    }

    if ($ajax === 'admin_login') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = LOWER(?) AND role = 'admin' LIMIT 1");
        $stmt->execute([$username]);
        $admin = $stmt->fetch();

        if ($admin && password_verify($password, $admin['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $admin['id'];
            $_SESSION['username'] = $admin['username'];
            $_SESSION['role'] = 'admin';

            logActivity($pdo, "Admin logged in");
            echo json_encode(['status' => 'success', 'message' => 'Admin panel unlocked!']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Invalid admin username or password!']);
        }
        exit;
    }

    if ($ajax === 'reset_admin_password') {
        $securityCode = trim($_POST['security_code'] ?? '');
        $targetUsername = trim($_POST['target_username'] ?? 'admin');

        if ($securityCode !== ADMIN_SECURITY_CODE) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid Admin Security Code!']);
            exit;
        }

        $resetHash = password_hash('admin123', PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("SELECT id, username FROM users WHERE role = 'admin' AND LOWER(username) = LOWER(?) LIMIT 1");
        $stmt->execute([$targetUsername !== '' ? $targetUsername : 'admin']);
        $admin = $stmt->fetch();

        if (!$admin) {
            $admin = $pdo->query("SELECT id, username FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetch();
        }

        if ($admin) {
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$resetHash, intval($admin['id'])]);
            logActivity($pdo, "Admin password reset to default via security code ({$admin['username']})");
            echo json_encode(['status' => 'success', 'message' => 'Password reset to admin123! You can sign in now.']);
        } else {
            $pdo->prepare("INSERT INTO users (username, email, phone, password, role) VALUES ('admin', 'admin@primepixel.lk', '0762566641', ?, 'admin')")
                ->execute([$resetHash]);
            echo json_encode(['status' => 'success', 'message' => 'Admin account created with password admin123!']);
        }
        exit;
    }

    if ($ajax === 'change_admin_credentials') {
        if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin' || !isset($_SESSION['user_id'])) {
            echo json_encode(['status' => 'error', 'message' => 'Unauthorized! Please sign in again.']);
            exit;
        }

        $currentPass = $_POST['current_password'] ?? '';
        $newUsername = trim($_POST['new_username'] ?? '');
        $newPassword = $_POST['new_password'] ?? '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'admin' LIMIT 1");
        $stmt->execute([intval($_SESSION['user_id'])]);
        $admin = $stmt->fetch();

        if (!$admin) {
            $admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetch();
        }

        if (!$admin || !password_verify($currentPass, $admin['password'])) {
            echo json_encode(['status' => 'error', 'message' => 'Current password is incorrect!']);
            exit;
        }

        if ($newPassword !== '' && strlen($newPassword) < 4) {
            echo json_encode(['status' => 'error', 'message' => 'New password must be at least 4 characters!']);
            exit;
        }

        $finalUsername = $newUsername !== '' ? $newUsername : $admin['username'];
        $finalHash = $newPassword !== '' ? password_hash($newPassword, PASSWORD_DEFAULT) : $admin['password'];

        try {
            $upd = $pdo->prepare("UPDATE users SET username = ?, password = ? WHERE id = ?");
            $upd->execute([$finalUsername, $finalHash, intval($admin['id'])]);
            $_SESSION['user_id'] = intval($admin['id']);
            $_SESSION['username'] = $finalUsername;
            logActivity($pdo, "Admin updated credentials ($finalUsername)");
            echo json_encode([
                'status' => 'success',
                'message' => $newPassword !== '' ? 'Admin password updated! Old password is no longer valid.' : 'Admin username updated!'
            ]);
        } catch (PDOException $e) {
            echo json_encode(['status' => 'error', 'message' => 'Username already exists!']);
        }
        exit;
    }

    if ($ajax === 'place_order') {
        if (!isset($_SESSION['user_id'])) {
            echo json_encode(['status' => 'auth_required', 'message' => 'Please sign in or create an account first to place an order.']);
            exit;
        }

        $customerName = trim($_POST['customer_name'] ?? '');
        $customerPhone = trim($_POST['customer_phone'] ?? '');
        $orderType = $_POST['order_type'] ?? 'service';
        $serviceTitle = trim($_POST['service_title'] ?? '');
        $details = trim($_POST['details'] ?? '');
        $estimatedPrice = floatval($_POST['estimated_price'] ?? 0);
        $userId = intval($_SESSION['user_id']);

        if ($customerName === '' || $customerPhone === '' || $serviceTitle === '') {
            echo json_encode(['status' => 'error', 'message' => 'Please enter your name and contact number.']);
            exit;
        }

        $stmt = $pdo->prepare("INSERT INTO orders (user_id, customer_name, customer_phone, order_type, service_title, details, estimated_price, reference_file, is_seen, user_notified) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 0, 1)");
        $stmt->execute([$userId, $customerName, $customerPhone, $orderType, $serviceTitle, $details, $estimatedPrice]);
        $orderId = $pdo->lastInsertId();

        logActivity($pdo, "Placed Order #$orderId ($serviceTitle - LKR $estimatedPrice)");

        $ownerWhatsApp = "94762566641";
        $waMessage = "NEW ORDER - PrimePixel (#ORD-$orderId)\n"
                   . "Customer: $customerName\n"
                   . "Phone: $customerPhone\n"
                   . "Service: $serviceTitle\n"
                   . "Details: $details\n"
                   . "Estimated Total: LKR " . number_format($estimatedPrice, 2);

        $waUrl = "https://api.whatsapp.com/send?phone=" . $ownerWhatsApp . "&text=" . rawurlencode($waMessage);

        echo json_encode([
            'status' => 'success',
            'order_id' => $orderId,
            'whatsapp_url' => $waUrl,
            'message' => "Order #$orderId saved to your account & Admin Panel!"
        ]);
        exit;
    }

    if ($ajax === 'delete_my_order') {
        if (!isset($_SESSION['user_id'])) {
            echo json_encode(['status' => 'error', 'message' => 'Please sign in first.']);
            exit;
        }
        $orderId = intval($_POST['order_id'] ?? 0);
        $userId = intval($_SESSION['user_id']);

        $ordStmt = $pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? LIMIT 1");
        $ordStmt->execute([$orderId, $userId]);
        $ordInfo = $ordStmt->fetch();

        if (!$ordInfo) {
            echo json_encode(['status' => 'error', 'message' => 'Order not found.']);
            exit;
        }

        $delStmt = $pdo->prepare("DELETE FROM orders WHERE id = ? AND user_id = ?");
        $delStmt->execute([$orderId, $userId]);

        if ($delStmt->rowCount() > 0) {
            $custName = $ordInfo['customer_name'] ?: ($_SESSION['username'] ?? 'Customer');
            $srvName = $ordInfo['service_title'];
            logActivity($pdo, "DELETED Order #$orderId ($srvName by $custName)");
            echo json_encode(['status' => 'success', 'message' => "Order #$orderId deleted. Admin has been notified."]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Could not delete order.']);
        }
        exit;
    }

    if ($ajax === 'ack_completed_orders') {
        if (isset($_SESSION['user_id'])) {
            $stmt = $pdo->prepare("UPDATE orders SET user_notified = 1 WHERE user_id = ? AND status = 'Completed' AND user_notified = 0");
            $stmt->execute([intval($_SESSION['user_id'])]);
        }
        echo json_encode(['status' => 'success']);
        exit;
    }

    if ($ajax === 'send_special_message') {
        $senderName = trim($_POST['sender_name'] ?? '');
        $senderContact = trim($_POST['sender_contact'] ?? '');
        $msgText = trim($_POST['message'] ?? '');

        if ($senderName === '' || $senderContact === '' || $msgText === '') {
            echo json_encode(['status' => 'error', 'message' => 'Please enter your name, contact, and question/message.']);
            exit;
        }

        $uid = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : null;
        $stmt = $pdo->prepare("INSERT INTO special_messages (user_id, sender_name, sender_contact, message, is_seen) VALUES (?, ?, ?, ?, 0)");
        $stmt->execute([$uid, $senderName, $senderContact, $msgText]);
        $msgId = $pdo->lastInsertId();

        logActivity($pdo, "Sent Special Message #$msgId from $senderName");
        echo json_encode(['status' => 'success', 'message' => 'Your message has been sent to Admin as a special notification!']);
        exit;
    }

    if ($ajax === 'save_service_order') {
        if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
            echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
            exit;
        }
        $orderedIds = json_decode($_POST['ordered_ids'] ?? '[]', true);
        if (is_array($orderedIds) && count($orderedIds) > 0) {
            $pos = 1;
            $upd = $pdo->prepare("UPDATE services SET sort_order = ? WHERE id = ?");
            foreach ($orderedIds as $sid) {
                $upd->execute([$pos++, intval($sid)]);
            }
            logActivity($pdo, "Updated service display order via drag & drop");
            echo json_encode(['status' => 'success', 'message' => 'Service display order saved! Website updated.']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'No service order received.']);
        }
        exit;
    }

    echo json_encode(['status' => 'error', 'message' => 'Unknown action.']);
    exit;
}

$isLoggedIn = isset($_SESSION['user_id']);
$isAdmin = $isLoggedIn && (($_SESSION['role'] ?? '') === 'admin');
$currentUser = $_SESSION['username'] ?? 'Guest';

logActivity($pdo, $isAdmin ? "Opened Admin Console" : "Visited PrimePixel");

// Admin POST handlers
if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_action'])) {
    $act = $_POST['admin_action'];

    if ($act === 'update_hero_image') {
        $currentHero = $pdo->query("SELECT hero_image FROM hero_settings WHERE id = 1")->fetchColumn();
        $res = uploadAllowedImage('hero_image', 'uploads/hero', 'hero');
        if ($res['ok']) {
            deleteLocalFileIfExists('uploads/hero', $currentHero);
            $pdo->prepare("UPDATE hero_settings SET hero_image = ? WHERE id = 1")->execute([$res['filename']]);
            logActivity($pdo, "Updated dashboard hero image");
            $_SESSION['flash_msg'] = 'Dashboard showcase image updated!';
            $_SESSION['flash_type'] = 'success';
        } else {
            $_SESSION['flash_msg'] = $res['error'] ?: 'Please choose a JPG, PNG, or WEBP file.';
            $_SESSION['flash_type'] = 'error';
        }
    } elseif ($act === 'reset_hero_image') {
        $currentHero = $pdo->query("SELECT hero_image FROM hero_settings WHERE id = 1")->fetchColumn();
        deleteLocalFileIfExists('uploads/hero', $currentHero);
        $pdo->prepare("UPDATE hero_settings SET hero_image = ? WHERE id = 1")->execute([DEFAULT_HERO_IMAGE]);
        logActivity($pdo, "Deleted custom dashboard banner & restored default");
        $_SESSION['flash_msg'] = 'Dashboard banner deleted & default image restored!';
        $_SESSION['flash_type'] = 'info';
    } elseif ($act === 'update_rates') {
        $stmt = $pdo->prepare("UPDATE printing_rates SET pass_4_rate = ?, pass_6_rate = ?, min_charge = ? WHERE id = 1");
        $stmt->execute([$_POST['pass_4_rate'], $_POST['pass_6_rate'], $_POST['min_charge']]);
        logActivity($pdo, "Updated Digital Printing Rates");
        $_SESSION['flash_msg'] = 'Digital printing rates updated!';
        $_SESSION['flash_type'] = 'success';
    } elseif ($act === 'add_service') {
        $imgName = DEFAULT_SERVICE_IMAGE;
        $uploadRes = uploadAllowedImage('service_image', 'uploads/services', 'srv');
        if ($uploadRes['error']) {
            $_SESSION['flash_msg'] = $uploadRes['error'];
            $_SESSION['flash_type'] = 'error';
        } else {
            if ($uploadRes['ok']) {
                $imgName = $uploadRes['filename'];
            }
            $placement = $_POST['placement'] ?? 'last';
            if ($placement === 'first') {
                $minOrder = (int)$pdo->query("SELECT COALESCE(MIN(sort_order), 1) FROM services")->fetchColumn();
                $newSort = $minOrder - 1;
            } else {
                $maxOrder = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM services")->fetchColumn();
                $newSort = $maxOrder + 1;
            }
            $stmt = $pdo->prepare("INSERT INTO services (title, category, description, base_price, price_prefix, price_suffix, image_path, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$_POST['title'], $_POST['category'], $_POST['description'], $_POST['base_price'], $_POST['price_prefix'], $_POST['price_suffix'], $imgName, $newSort]);
            logActivity($pdo, "Added new service: " . $_POST['title']);
            $_SESSION['flash_msg'] = 'New service added!';
            $_SESSION['flash_type'] = 'success';
        }
    } elseif ($act === 'edit_service') {
        $id = intval($_POST['service_id']);
        $existing = $pdo->prepare("SELECT image_path FROM services WHERE id = ?");
        $existing->execute([$id]);
        $oldImg = $existing->fetchColumn();

        $uploadRes = uploadAllowedImage('new_image', 'uploads/services', 'srv');
        if ($uploadRes['error']) {
            $_SESSION['flash_msg'] = $uploadRes['error'];
            $_SESSION['flash_type'] = 'error';
        } else {
            $stmt = $pdo->prepare("UPDATE services SET title = ?, base_price = ?, price_prefix = ?, price_suffix = ? WHERE id = ?");
            $stmt->execute([$_POST['title'], $_POST['base_price'], $_POST['price_prefix'], $_POST['price_suffix'], $id]);
            if ($uploadRes['ok']) {
                deleteLocalFileIfExists('uploads/services', $oldImg);
                $pdo->prepare("UPDATE services SET image_path = ? WHERE id = ?")->execute([$uploadRes['filename'], $id]);
            }
            logActivity($pdo, "Updated service #$id");
            $_SESSION['flash_msg'] = 'Service updated!';
            $_SESSION['flash_type'] = 'success';
        }
    } elseif ($act === 'reset_service_image') {
        $id = intval($_POST['service_id']);
        $existing = $pdo->prepare("SELECT image_path FROM services WHERE id = ?");
        $existing->execute([$id]);
        $oldImg = $existing->fetchColumn();

        deleteLocalFileIfExists('uploads/services', $oldImg);
        $pdo->prepare("UPDATE services SET image_path = ? WHERE id = ?")->execute([DEFAULT_SERVICE_IMAGE, $id]);
        logActivity($pdo, "Deleted banner image for service #$id & restored default");
        $_SESSION['flash_msg'] = 'Service banner deleted & default image restored!';
        $_SESSION['flash_type'] = 'info';
    } elseif ($act === 'delete_service') {
        $id = intval($_POST['service_id']);
        $existing = $pdo->prepare("SELECT image_path FROM services WHERE id = ?");
        $existing->execute([$id]);
        $oldImg = $existing->fetchColumn();
        deleteLocalFileIfExists('uploads/services', $oldImg);

        $pdo->prepare("DELETE FROM services WHERE id = ?")->execute([$id]);
        logActivity($pdo, "Deleted service #$id");
        $_SESSION['flash_msg'] = 'Service deleted!';
        $_SESSION['flash_type'] = 'info';
    } elseif ($act === 'add_popup') {
        $popupImg = '';
        $uploadRes = uploadAllowedImage('popup_image', 'uploads/popups', 'pop');
        if ($uploadRes['error']) {
            $_SESSION['flash_msg'] = $uploadRes['error'];
            $_SESSION['flash_type'] = 'error';
        } else {
            if ($uploadRes['ok']) {
                $popupImg = $uploadRes['filename'];
            }
            $pdo->query("UPDATE popups SET is_active = 0");
            $stmt = $pdo->prepare("INSERT INTO popups (title, description, discount_badge, image_path, is_active) VALUES (?, ?, ?, ?, 1)");
            $stmt->execute([$_POST['title'], $_POST['description'], $_POST['discount_badge'], $popupImg]);
            logActivity($pdo, "Published popup offer: " . $_POST['title']);
            $_SESSION['flash_msg'] = 'Popup offer published!';
            $_SESSION['flash_type'] = 'success';
        }
    } elseif ($act === 'toggle_popup') {
        $pdo->prepare("UPDATE popups SET is_active = NOT is_active WHERE id = ?")->execute([intval($_POST['popup_id'])]);
        $_SESSION['flash_msg'] = 'Popup status updated!';
        $_SESSION['flash_type'] = 'info';
    } elseif ($act === 'update_order') {
        $orderId = intval($_POST['order_id']);
        $newStatus = $_POST['status'] ?? 'Pending';
        $notifiedFlag = ($newStatus === 'Completed') ? 0 : 1;
        $pdo->prepare("UPDATE orders SET status = ?, is_seen = 1, user_notified = ? WHERE id = ?")
            ->execute([$newStatus, $notifiedFlag, $orderId]);
        logActivity($pdo, "Updated Order #$orderId status to $newStatus");
        $_SESSION['flash_msg'] = ($newStatus === 'Completed') ? "Order #$orderId marked as Completed!" : "Order #$orderId status updated!";
        $_SESSION['flash_type'] = 'success';
    } elseif ($act === 'complete_order_instant') {
        $orderId = intval($_POST['order_id']);
        $pdo->prepare("UPDATE orders SET status = 'Completed', is_seen = 1, user_notified = 0 WHERE id = ?")
            ->execute([$orderId]);
        logActivity($pdo, "Completed Order #$orderId");
        $_SESSION['flash_msg'] = "Order #$orderId marked as Completed!";
        $_SESSION['flash_type'] = 'success';
    } elseif ($act === 'delete_order_admin') {
        $orderId = intval($_POST['order_id']);
        $pdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$orderId]);
        logActivity($pdo, "Admin deleted Order #$orderId");
        $_SESSION['flash_msg'] = "Order #$orderId deleted!";
        $_SESSION['flash_type'] = 'info';
    } elseif ($act === 'mark_special_msg_seen') {
        $msgId = intval($_POST['msg_id']);
        $pdo->prepare("UPDATE special_messages SET is_seen = 1 WHERE id = ?")->execute([$msgId]);
        $_SESSION['flash_msg'] = 'Special message marked as read!';
        $_SESSION['flash_type'] = 'info';
    } elseif ($act === 'delete_special_msg') {
        $msgId = intval($_POST['msg_id']);
        $pdo->prepare("DELETE FROM special_messages WHERE id = ?")->execute([$msgId]);
        logActivity($pdo, "Deleted special message #$msgId");
        $_SESSION['flash_msg'] = 'Special message deleted!';
        $_SESSION['flash_type'] = 'info';
    } elseif ($act === 'reset_system_records') {
        try {
            $pdo->exec("DELETE FROM orders");
            $pdo->exec("DELETE FROM special_messages");
            $pdo->exec("DELETE FROM activity_logs");
            $pdo->exec("DELETE FROM users WHERE role <> 'admin'");
            $_SESSION['flash_msg'] = 'System records reset! Services & settings kept clean.';
            $_SESSION['flash_type'] = 'success';
        } catch (PDOException $e) {
            $_SESSION['flash_msg'] = 'Could not reset system records: ' . $e->getMessage();
            $_SESSION['flash_type'] = 'error';
        }
    }

    header("Location: index.php");
    exit;
}

$flashMessage = '';
$flashType = 'success';
if (!empty($_SESSION['flash_msg'])) {
    $flashMessage = $_SESSION['flash_msg'];
    $flashType = $_SESSION['flash_type'] ?? 'success';
    unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
}

$heroRow = $pdo->query("SELECT hero_image FROM hero_settings WHERE id = 1")->fetch();
$heroRaw = $heroRow['hero_image'] ?? DEFAULT_HERO_IMAGE;
$hasCustomHero = ($heroRaw !== DEFAULT_HERO_IMAGE) && (strpos($heroRaw, 'http') !== 0);
$heroSrc = (strpos($heroRaw, 'http') === 0) ? $heroRaw : 'uploads/hero/' . $heroRaw;

$services   = $pdo->query("SELECT * FROM services ORDER BY sort_order ASC, id ASC")->fetchAll();
$categories = $pdo->query("SELECT DISTINCT category FROM services")->fetchAll(PDO::FETCH_COLUMN);
$rates      = $pdo->query("SELECT * FROM printing_rates WHERE id = 1")->fetch();
$popup      = $pdo->query("SELECT * FROM popups WHERE is_active = 1 ORDER BY id DESC LIMIT 1")->fetch();

$serviceCategoryMap = [];
foreach ($services as $srvItem) {
    $serviceCategoryMap[$srvItem['title']] = $srvItem['category'];
}

$myOrders = [];
$unseenCompletedOrders = [];
$completedNotifications = [];
if ($isLoggedIn && !$isAdmin) {
    $stmtMy = $pdo->prepare("SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC");
    $stmtMy->execute([intval($_SESSION['user_id'])]);
    $myOrders = $stmtMy->fetchAll();

    foreach ($myOrders as $mo) {
        if ($mo['status'] === 'Completed') {
            $completedNotifications[] = $mo;
            if (intval($mo['user_notified'] ?? 1) === 0) {
                $unseenCompletedOrders[] = $mo;
            }
        }
    }
}

$unseenOrdersCount = 0;
$unseenSpecialMsgCount = 0;
$totalUsersCount   = 0;
$totalOrdersCount  = 0;
$orders = $popups = $users = $logs = $specialMessages = $deletedOrderAlerts = [];

if ($isAdmin) {
    $unseenOrdersCount = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE is_seen = 0")->fetchColumn();
    $unseenSpecialMsgCount = (int)$pdo->query("SELECT COUNT(*) FROM special_messages WHERE is_seen = 0")->fetchColumn();
    $totalUsersCount   = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user'")->fetchColumn();
    $totalOrdersCount  = (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
    $orders = $pdo->query("SELECT * FROM orders ORDER BY id DESC")->fetchAll();
    foreach ($orders as &$ordRow) {
        $ordRow['resolved_category'] = $serviceCategoryMap[$ordRow['service_title']] ?? ucfirst(str_replace('_', ' ', $ordRow['order_type'] ?? 'Service'));
    }
    unset($ordRow);
    $popups = $pdo->query("SELECT * FROM popups ORDER BY id DESC")->fetchAll();
    $users  = $pdo->query("SELECT * FROM users WHERE role = 'user' ORDER BY id DESC")->fetchAll();
    $logs   = $pdo->query("SELECT * FROM activity_logs ORDER BY id DESC LIMIT 40")->fetchAll();
    $specialMessages = $pdo->query("SELECT * FROM special_messages ORDER BY id DESC")->fetchAll();

    foreach ($logs as $lg) {
        if (stripos($lg['action'], 'DELETED Order') !== false) {
            $deletedOrderAlerts[] = $lg;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="dark scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PrimePixel | <?= $isAdmin ? 'Admin Console' : 'Creative Graphic Design & Digital Printing' ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script>
        (function() {
            const savedTheme = localStorage.getItem('primepixel_theme') || 'dark';
            if (savedTheme === 'light') {
                document.documentElement.classList.remove('dark');
                document.documentElement.classList.add('light');
            }
        })();
    </script>
    <style>
        :root {
            --bg-main: #09080D;
            --text-main: #F3F4F6;
            --text-muted: #9CA3AF;
            --card-bg: rgba(21, 19, 32, 0.82);
            --card-border: rgba(255, 255, 255, 0.1);
            --surface-soft: rgba(255, 255, 255, 0.05);
            --input-bg: rgba(0, 0, 0, 0.58);
            --mesh-opacity: 0.16;
        }
        html.light {
            --bg-main: #F4F5FA;
            --text-main: #111827;
            --text-muted: #4B5563;
            --card-bg: rgba(255, 255, 255, 0.96);
            --card-border: rgba(17, 24, 39, 0.14);
            --surface-soft: rgba(17, 24, 39, 0.05);
            --input-bg: #FFFFFF;
            --mesh-opacity: 0.16;
        }
        body {
            background-color: var(--bg-main);
            color: var(--text-main);
            font-family: 'Plus Jakarta Sans', sans-serif;
            overflow-x: hidden;
            transition: background-color 0.3s ease, color 0.3s ease;
        }
        h1, h2, h3, .brand-font {
            font-family: 'Space Grotesk', sans-serif;
        }
        .neon-gradient-text {
            background: linear-gradient(135deg, #FF2E93 0%, #A855F7 55%, #EC4899 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .neon-btn {
            background: linear-gradient(135deg, #FF2E93 0%, #8B5CF6 100%);
            box-shadow: 0 0 22px rgba(255, 46, 147, 0.3);
            transition: all 0.25s ease;
        }
        .neon-btn:hover {
            box-shadow: 0 0 30px rgba(255, 46, 147, 0.55);
            transform: translateY(-1px);
        }
        .glass-card {
            background: var(--card-bg);
            backdrop-filter: blur(16px);
            border: 1px solid var(--card-border);
            transition: background-color 0.3s ease, border-color 0.3s ease;
        }
        .quote-summary-box {
            background: linear-gradient(135deg, #191627 0%, #100E18 100%);
            border: 1px solid rgba(255, 255, 255, 0.15);
            transition: background 0.3s ease, border-color 0.3s ease;
        }
        html.light .quote-summary-box {
            background: linear-gradient(135deg, #FFFFFF 0%, #F8FAFC 100%) !important;
            border: 1px solid rgba(17, 24, 39, 0.16) !important;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.08);
        }
        html.light .text-white {
            color: #111827 !important;
        }
        html.light .text-gray-200,
        html.light .text-gray-300 {
            color: #1F2937 !important;
        }
        html.light .text-gray-400,
        html.light .text-gray-500 {
            color: #4B5563 !important;
        }
        html.light input,
        html.light textarea,
        html.light select {
            background-color: var(--input-bg) !important;
            color: #111827 !important;
            border-color: rgba(17, 24, 39, 0.22) !important;
        }
        html.light .bg-black\/35,
        html.light .bg-black\/40,
        html.light .bg-black\/50,
        html.light .bg-black\/60,
        html.light .bg-black\/70,
        html.light .bg-black\/75,
        html.light .bg-black\/80 {
            background-color: rgba(241, 245, 249, 0.92) !important;
            border-color: rgba(17, 24, 39, 0.12) !important;
        }
        html.light table thead {
            background-color: rgba(226, 232, 240, 0.75);
        }
        html.light table tbody tr {
            background-color: rgba(255, 255, 255, 0.72);
        }
        html.light .drag-item {
            background-color: #FFFFFF !important;
            border-color: rgba(17, 24, 39, 0.15) !important;
        }

        .mesh-bg {
            position: fixed;
            inset: 0;
            z-index: -1;
            overflow: hidden;
            pointer-events: none;
            opacity: var(--mesh-opacity);
        }
        .mesh-blob {
            position: absolute;
            border-radius: 9999px;
            filter: blur(95px);
            will-change: transform;
        }
        .blob-1 {
            width: 440px;
            height: 440px;
            top: -80px;
            left: -80px;
            background: #FF2E93;
            animation: meshDrift1 18s ease-in-out infinite alternate;
        }
        .blob-2 {
            width: 480px;
            height: 480px;
            bottom: -100px;
            right: -90px;
            background: #8B5CF6;
            animation: meshDrift2 22s ease-in-out infinite alternate;
        }
        .blob-3 {
            width: 360px;
            height: 360px;
            top: 40%;
            left: 42%;
            background: #EC4899;
            animation: meshDrift3 26s ease-in-out infinite alternate;
        }
        @keyframes meshDrift1 {
            0% { transform: translate(0px, 0px) scale(1); }
            100% { transform: translate(110px, 75px) scale(1.12); }
        }
        @keyframes meshDrift2 {
            0% { transform: translate(0px, 0px) scale(1); }
            100% { transform: translate(-120px, -85px) scale(1.15); }
        }
        @keyframes meshDrift3 {
            0% { transform: translate(0px, 0px) scale(0.95); }
            100% { transform: translate(70px, -90px) scale(1.1); }
        }

        @keyframes marquee {
            0% { transform: translateX(0%); }
            100% { transform: translateX(-50%); }
        }
        .animate-marquee {
            display: flex;
            width: max-content;
            animation: marquee 24s linear infinite;
        }
        @keyframes toastProgress {
            from { width: 100%; }
            to { width: 0%; }
        }
        .toast-bar {
            animation: toastProgress 3.5s linear forwards;
        }
    </style>
</head>
<body class="min-h-screen flex flex-col relative">

    <div class="mesh-bg" aria-hidden="true">
        <div class="mesh-blob blob-1"></div>
        <div class="mesh-blob blob-2"></div>
        <div class="mesh-blob blob-3"></div>
    </div>

    <div id="toastContainer" class="fixed top-20 right-4 left-4 sm:left-auto sm:w-96 z-[80] flex flex-col gap-2.5 pointer-events-none"></div>

    <!-- Navbar -->
    <nav class="sticky top-0 z-40 glass-card border-b border-white/10">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 sm:h-20 flex items-center justify-between gap-2">
            <a href="index.php" class="flex items-center gap-2.5 shrink-0">
                <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-xl neon-btn flex items-center justify-center font-bold text-lg sm:text-xl text-white">P</div>
                <span class="text-xl sm:text-2xl font-bold tracking-tight brand-font">Prime<span class="neon-gradient-text">Pixel</span></span>
            </a>

            <?php if (!$isAdmin): ?>
            <div class="hidden lg:flex items-center gap-6 text-sm font-medium text-gray-300">
                <a href="#services" class="hover:text-pink-400 transition">Services & Rates</a>
                <a href="#calculator" class="hover:text-pink-400 transition">Digital Printing Quote</a>
                <?php if ($isLoggedIn): ?>
                    <a href="#myOrders" class="hover:text-emerald-400 transition">My Account & Orders (<?= count($myOrders) ?>)</a>
                <?php endif; ?>
                <a href="#contact" class="hover:text-pink-400 transition">Contact Us</a>
                <a href="#tools" class="hover:text-pink-400 transition">Tools</a>
            </div>
            <?php else: ?>
            <div class="hidden lg:flex items-center gap-5 text-xs font-semibold text-gray-300">
                <a href="#adminOrders" class="hover:text-pink-400 transition">Orders & Alerts</a>
                <a href="#adminSpecialMessages" class="hover:text-amber-400 transition">Special Messages<?php if ($unseenSpecialMsgCount > 0): ?> (<?= $unseenSpecialMsgCount ?>)<?php endif; ?></a>
                <a href="#adminSettings" class="hover:text-purple-400 transition">Showcase & Rates</a>
                <a href="#adminServices" class="hover:text-pink-400 transition">Services & Order</a>
                <a href="#adminUsersLogs" class="hover:text-emerald-400 transition">Security & Reset</a>
            </div>
            <?php endif; ?>

            <div class="flex items-center gap-2">
                <button type="button" onclick="toggleTheme()" id="themeToggleBtn"
                        class="w-9 h-9 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 flex items-center justify-center text-amber-300 transition"
                        title="Switch Dark / Light Theme">
                    <i id="themeIcon" class="fa-solid fa-sun text-sm"></i>
                </button>

                <?php if ($isLoggedIn && !$isAdmin): ?>
                <div class="relative">
                    <button type="button" onclick="toggleNotifPanel()" class="relative w-9 h-9 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 flex items-center justify-center text-gray-200 transition" title="Notifications">
                        <i class="fa-solid fa-bell text-sm"></i>
                        <?php if (count($completedNotifications) > 0): ?>
                            <span class="absolute -top-1 -right-1 w-4 h-4 rounded-full bg-emerald-500 text-white text-[10px] font-bold flex items-center justify-center">
                                <?= count($completedNotifications) ?>
                            </span>
                        <?php endif; ?>
                    </button>
                    <div id="notifPanel" class="hidden absolute right-0 mt-2 w-72 sm:w-80 glass-card rounded-2xl border border-white/15 shadow-2xl p-3.5 z-50 space-y-2">
                        <div class="flex items-center justify-between border-b border-white/10 pb-2">
                            <span class="text-xs font-bold text-white"><i class="fa-solid fa-bell text-emerald-400 mr-1"></i> Notifications</span>
                            <span class="text-[10px] text-gray-400"><?= count($completedNotifications) ?> Completed</span>
                        </div>
                        <div class="max-h-56 overflow-y-auto space-y-2 text-xs">
                            <?php if (count($completedNotifications) === 0): ?>
                                <p class="text-gray-400 py-3 text-center">No completed order notifications yet.</p>
                            <?php else: ?>
                                <?php foreach ($completedNotifications as $cn): ?>
                                <div class="p-2.5 rounded-xl bg-emerald-500/10 border border-emerald-500/25">
                                    <div class="font-bold text-emerald-300">Order #<?= $cn['id'] ?> Completed!</div>
                                    <div class="text-gray-200 mt-0.5"><?= htmlspecialchars($cn['service_title']) ?> — LKR <?= number_format($cn['estimated_price'], 2) ?></div>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($isLoggedIn): ?>
                    <span class="hidden sm:inline-flex items-center gap-1.5 text-xs bg-white/5 px-3 py-1.5 rounded-full border border-white/10 text-gray-200">
                        <i class="fa-solid fa-user-check text-pink-400"></i>
                        <?= htmlspecialchars($currentUser) ?>
                        <?php if ($isAdmin): ?><span class="text-[10px] px-1.5 py-0.5 rounded bg-pink-600 text-white font-bold">ADMIN</span><?php endif; ?>
                    </span>
                    <?php if ($isAdmin && ($unseenOrdersCount + $unseenSpecialMsgCount + count($deletedOrderAlerts)) > 0): ?>
                        <a href="#adminOrders" class="text-xs bg-pink-600 text-white px-3 py-2 rounded-xl font-semibold">
                            <i class="fa-solid fa-bell mr-1"></i><?= $unseenOrdersCount + $unseenSpecialMsgCount ?> Alerts
                        </a>
                    <?php endif; ?>
                    <button type="button" onclick="openLogoutModal()" class="text-xs bg-white/5 hover:bg-white/15 border border-white/10 text-gray-300 px-3 py-2 rounded-xl">Logout</button>
                <?php else: ?>
                    <button type="button" onclick="openAuthModal('login')" class="text-xs sm:text-sm font-medium text-gray-300 hover:text-white px-2.5 py-2">Sign In</button>
                    <button type="button" onclick="openAuthModal('register')" class="neon-btn text-xs sm:text-sm font-semibold px-3.5 sm:px-5 py-2 rounded-full text-white">Sign Up</button>
                    <button type="button" onclick="openAdminLoginModal()" class="text-xs bg-white/5 hover:bg-white/10 border border-purple-500/30 text-purple-300 px-2.5 sm:px-3 py-2 rounded-xl" title="Admin Login">
                        <i class="fa-solid fa-shield-halved"></i> <span class="hidden sm:inline">Admin</span>
                    </button>
                <?php endif; ?>

                <button type="button" onclick="toggleMobileMenu()" class="lg:hidden p-2 rounded-xl bg-white/5 border border-white/10 text-gray-200">
                    <i class="fa-solid fa-bars"></i>
                </button>
            </div>
        </div>

        <div id="mobileMenu" class="hidden lg:hidden border-t border-white/10 px-4 py-3 space-y-2 text-sm">
            <?php if (!$isAdmin): ?>
                <a href="#services" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-pink-400">Services & Rates</a>
                <a href="#calculator" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-pink-400">Digital Printing Quote</a>
                <?php if ($isLoggedIn): ?>
                    <a href="#myOrders" onclick="toggleMobileMenu()" class="block py-2 text-emerald-400">My Account & Orders (<?= count($myOrders) ?>)</a>
                <?php endif; ?>
                <a href="#contact" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-pink-400">Contact Us</a>
                <a href="#tools" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-pink-400">Tools</a>
            <?php else: ?>
                <a href="#adminOrders" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-pink-400">Orders & Alerts</a>
                <a href="#adminSpecialMessages" onclick="toggleMobileMenu()" class="block py-2 text-amber-400">Special Messages</a>
                <a href="#adminSettings" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-purple-400">Showcase & Rates</a>
                <a href="#adminServices" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-pink-400">Services & Order</a>
                <a href="#adminUsersLogs" onclick="toggleMobileMenu()" class="block py-2 text-gray-300 hover:text-emerald-400">Security & Reset</a>
            <?php endif; ?>
        </div>
    </nav>

    <main class="flex-1">
        <?php if ($isAdmin): ?>
        <!-- ADMIN CONSOLE -->
        <section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-10 space-y-8">
            <div class="glass-card rounded-3xl p-5 sm:p-8 border border-pink-500/40 space-y-8">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 pb-4">
                    <div>
                        <span class="text-xs font-bold uppercase text-pink-400">Admin Control Center</span>
                        <h1 class="text-2xl sm:text-3xl font-bold text-white">PrimePixel Admin Panel</h1>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <?php if ($unseenOrdersCount > 0): ?>
                            <span class="bg-pink-600 text-white text-xs font-bold px-3.5 py-1.5 rounded-full">
                                <i class="fa-solid fa-bell mr-1"></i> <?= $unseenOrdersCount ?> New Order(s)
                            </span>
                        <?php endif; ?>
                        <?php if ($unseenSpecialMsgCount > 0): ?>
                            <span class="bg-amber-600 text-white text-xs font-bold px-3.5 py-1.5 rounded-full">
                                <i class="fa-solid fa-envelope mr-1"></i> <?= $unseenSpecialMsgCount ?> Special Message(s)
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="bg-black/40 p-4 rounded-2xl border border-white/10">
                        <span class="text-xs text-gray-400">Registered Users</span>
                        <div class="text-2xl font-bold text-white mt-1"><?= $totalUsersCount ?></div>
                    </div>
                    <div class="bg-black/40 p-4 rounded-2xl border border-white/10">
                        <span class="text-xs text-pink-400">Total Orders</span>
                        <div class="text-2xl font-bold text-white mt-1"><?= $totalOrdersCount ?></div>
                    </div>
                    <div class="bg-black/40 p-4 rounded-2xl border border-white/10">
                        <span class="text-xs text-purple-400">Active Services</span>
                        <div class="text-2xl font-bold text-white mt-1"><?= count($services) ?></div>
                    </div>
                </div>

                <!-- Deleted Order Alerts Banner -->
                <?php if (count($deletedOrderAlerts) > 0): ?>
                <div class="bg-rose-500/10 border border-rose-500/35 rounded-2xl p-4 space-y-2">
                    <h3 class="text-sm font-bold text-rose-400"><i class="fa-solid fa-trash-can mr-1.5"></i> Customer Deleted Order Notifications</h3>
                    <div class="space-y-1.5 max-h-32 overflow-y-auto text-xs">
                        <?php foreach (array_slice($deletedOrderAlerts, 0, 8) as $delAlert): ?>
                        <div class="flex items-center justify-between gap-2 bg-black/40 px-3 py-1.5 rounded-xl">
                            <span><strong class="text-rose-300"><?= htmlspecialchars($delAlert['username']) ?>:</strong> <?= htmlspecialchars($delAlert['action']) ?></span>
                            <span class="text-[10px] text-gray-400 shrink-0"><?= htmlspecialchars($delAlert['created_at']) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- 1. Orders & Notifications + Multi-Filter + Instant Complete + Delete Completed -->
                <div id="adminOrders" class="bg-black/35 p-4 sm:p-5 rounded-2xl border border-white/10 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-lg font-bold"><i class="fa-solid fa-bell text-pink-400 mr-2"></i> Orders & Notifications</h2>
                        <span id="filteredOrderCount" class="text-xs text-gray-400">Showing <?= count($orders) ?> order(s)</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 bg-black/40 p-3.5 rounded-2xl border border-white/10">
                        <div>
                            <label class="block text-[11px] text-gray-400 mb-1">Filter by Customer</label>
                            <select id="filterCustomer" onchange="applyAdminOrderFilters()" class="w-full bg-black/70 border border-white/15 rounded-xl px-3 py-2 text-xs">
                                <option value="all">All Customers</option>
                                <?php
                                $uniqueCustomers = [];
                                foreach ($orders as $o) {
                                    $key = $o['customer_name'] . '|' . $o['customer_phone'];
                                    if (!isset($uniqueCustomers[$key])) {
                                        $uniqueCustomers[$key] = $o['customer_name'] . ($o['customer_phone'] ? " ({$o['customer_phone']})" : '');
                                    }
                                }
                                foreach ($uniqueCustomers as $cVal => $cLabel):
                                ?>
                                    <option value="<?= htmlspecialchars(strtolower($cVal)) ?>"><?= htmlspecialchars($cLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label class="block text-[11px] text-gray-400 mb-1">Filter by Category / Type</label>
                            <select id="filterCategory" onchange="applyAdminOrderFilters()" class="w-full bg-black/70 border border-white/15 rounded-xl px-3 py-2 text-xs">
                                <option value="all">All Categories & Types</option>
                                <option value="digital printing">Digital Printing</option>
                                <?php foreach ($categories as $catName): ?>
                                    <option value="<?= htmlspecialchars(strtolower($catName)) ?>"><?= htmlspecialchars($catName) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label class="block text-[11px] text-gray-400 mb-1">Filter by Status</label>
                            <select id="filterStatus" onchange="applyAdminOrderFilters()" class="w-full bg-black/70 border border-white/15 rounded-xl px-3 py-2 text-xs">
                                <option value="all">All Statuses</option>
                                <option value="pending">Pending</option>
                                <option value="in progress">In Progress</option>
                                <option value="completed">Completed</option>
                                <option value="cancelled">Cancelled</option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-[11px] text-gray-400 mb-1">Search Order / Service</label>
                            <div class="flex gap-1.5">
                                <input type="text" id="filterSearch" oninput="applyAdminOrderFilters()" placeholder="#ID, service, notes..." class="w-full bg-black/70 border border-white/15 rounded-xl px-3 py-2 text-xs">
                                <button type="button" onclick="resetAdminOrderFilters()" class="px-2.5 py-2 rounded-xl bg-white/10 hover:bg-white/15 text-xs text-gray-300" title="Reset Filters">
                                    <i class="fa-solid fa-rotate-left"></i>
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs sm:text-sm min-w-[760px]">
                            <thead class="text-xs uppercase text-gray-400 border-b border-white/10">
                                <tr>
                                    <th class="py-2.5 px-2">ID</th>
                                    <th class="py-2.5 px-2">Customer</th>
                                    <th class="py-2.5 px-2">Service / Category</th>
                                    <th class="py-2.5 px-2">Details</th>
                                    <th class="py-2.5 px-2">Price (LKR)</th>
                                    <th class="py-2.5 px-2">Status & Actions</th>
                                </tr>
                            </thead>
                            <tbody id="adminOrdersBody" class="divide-y divide-white/5">
                                <?php foreach ($orders as $ord):
                                    $custKey = strtolower($ord['customer_name'] . '|' . $ord['customer_phone']);
                                    $catKey  = strtolower($ord['resolved_category'] . ' ' . $ord['order_type'] . ' ' . $ord['service_title']);
                                    $stKey   = strtolower($ord['status']);
                                    $srchKey = strtolower('#' . $ord['id'] . ' ' . $ord['customer_name'] . ' ' . $ord['service_title'] . ' ' . $ord['details']);
                                ?>
                                <tr class="admin-order-row <?= $ord['is_seen'] == 0 ? 'bg-pink-500/10' : '' ?>"
                                    data-customer="<?= htmlspecialchars($custKey) ?>"
                                    data-category="<?= htmlspecialchars($catKey) ?>"
                                    data-status="<?= htmlspecialchars($stKey) ?>"
                                    data-search="<?= htmlspecialchars($srchKey) ?>">
                                    <td class="py-2.5 px-2 font-mono">
                                        #<?= $ord['id'] ?>
                                        <?php if ($ord['is_seen'] == 0): ?><span class="ml-1 px-1.5 py-0.5 text-[10px] bg-pink-600 rounded-full text-white">NEW</span><?php endif; ?>
                                    </td>
                                    <td class="py-2.5 px-2">
                                        <div class="font-semibold"><?= htmlspecialchars($ord['customer_name']) ?></div>
                                        <div class="text-xs text-gray-400"><?= htmlspecialchars($ord['customer_phone']) ?></div>
                                    </td>
                                    <td class="py-2.5 px-2">
                                        <div class="text-pink-300 font-medium"><?= htmlspecialchars($ord['service_title']) ?></div>
                                        <span class="inline-block mt-0.5 text-[10px] px-2 py-0.5 rounded bg-white/10 text-gray-300"><?= htmlspecialchars($ord['resolved_category']) ?></span>
                                    </td>
                                    <td class="py-2.5 px-2 text-xs text-gray-300 max-w-xs">
                                        <?= htmlspecialchars($ord['details']) ?>
                                    </td>
                                    <td class="py-2.5 px-2 font-bold"><?= number_format($ord['estimated_price'], 2) ?></td>
                                    <td class="py-2.5 px-2">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <form method="POST" class="flex items-center gap-1">
                                                <input type="hidden" name="admin_action" value="update_order">
                                                <input type="hidden" name="order_id" value="<?= $ord['id'] ?>">
                                                <select name="status" class="bg-black/70 border border-white/15 rounded-lg px-2 py-1 text-xs">
                                                    <?php foreach (['Pending', 'In Progress', 'Completed', 'Cancelled'] as $st): ?>
                                                        <option value="<?= $st ?>" <?= $ord['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button type="submit" class="px-2 py-1 bg-white/10 hover:bg-white/20 text-white rounded-lg text-xs font-semibold">Save</button>
                                            </form>

                                            <?php if ($ord['status'] !== 'Completed'): ?>
                                            <form method="POST">
                                                <input type="hidden" name="admin_action" value="complete_order_instant">
                                                <input type="hidden" name="order_id" value="<?= $ord['id'] ?>">
                                                <button type="submit" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-500 text-white rounded-lg text-xs font-bold transition">
                                                    <i class="fa-solid fa-check mr-1"></i>Complete
                                                </button>
                                            </form>
                                            <?php else: ?>
                                                <span class="px-2 py-0.5 rounded-lg bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 text-[11px] font-semibold">
                                                    <i class="fa-solid fa-circle-check mr-1"></i>Completed
                                                </span>
                                                <form method="POST">
                                                    <input type="hidden" name="admin_action" value="delete_order_admin">
                                                    <input type="hidden" name="order_id" value="<?= $ord['id'] ?>">
                                                    <button type="submit" class="px-2.5 py-1 bg-rose-600/25 hover:bg-rose-600 text-rose-300 hover:text-white rounded-lg text-xs font-semibold transition" title="Delete completed order">
                                                        <i class="fa-solid fa-trash mr-1"></i>Delete
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Special Message Notifications from Contact Us -->
                <div id="adminSpecialMessages" class="bg-black/35 p-4 sm:p-5 rounded-2xl border border-amber-500/30 space-y-3">
                    <div class="flex items-center justify-between">
                        <h2 class="text-lg font-bold text-amber-400"><i class="fa-solid fa-envelope-open-text mr-2"></i> Special Message Notifications (Contact Us)</h2>
                        <span class="text-xs px-2.5 py-1 rounded-full bg-amber-500/20 text-amber-300 font-semibold"><?= $unseenSpecialMsgCount ?> Unread</span>
                    </div>
                    <?php if (count($specialMessages) === 0): ?>
                        <p class="text-xs text-gray-400 py-2">No special messages received yet.</p>
                    <?php else: ?>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <?php foreach ($specialMessages as $sm): ?>
                            <div class="p-3.5 rounded-2xl border <?= $sm['is_seen'] == 0 ? 'bg-amber-500/15 border-amber-400/50' : 'bg-black/45 border-white/10' ?> space-y-2">
                                <div class="flex items-center justify-between gap-2">
                                    <div>
                                        <span class="font-bold text-sm text-white"><?= htmlspecialchars($sm['sender_name']) ?></span>
                                        <span class="text-xs text-pink-400 ml-2"><?= htmlspecialchars($sm['sender_contact']) ?></span>
                                        <?php if ($sm['is_seen'] == 0): ?>
                                            <span class="ml-2 px-2 py-0.5 text-[10px] rounded-full bg-amber-500 text-black font-bold">SPECIAL</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="text-[10px] text-gray-400"><?= htmlspecialchars($sm['created_at']) ?></span>
                                </div>
                                <p class="text-xs text-gray-200 leading-relaxed"><?= nl2br(htmlspecialchars($sm['message'])) ?></p>
                                <div class="flex items-center gap-2 pt-1">
                                    <?php if ($sm['is_seen'] == 0): ?>
                                    <form method="POST">
                                        <input type="hidden" name="admin_action" value="mark_special_msg_seen">
                                        <input type="hidden" name="msg_id" value="<?= $sm['id'] ?>">
                                        <button type="submit" class="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-500 text-white text-[11px] font-semibold">Mark as Read</button>
                                    </form>
                                    <?php else: ?>
                                    <form method="POST">
                                        <input type="hidden" name="admin_action" value="delete_special_msg">
                                        <input type="hidden" name="msg_id" value="<?= $sm['id'] ?>">
                                        <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-600/25 hover:bg-rose-600 text-rose-300 hover:text-white text-[11px] font-semibold transition">
                                            <i class="fa-solid fa-trash mr-1"></i>Delete
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 2. Dashboard Showcase Image + Printing Rates + Popup Offers -->
                <div id="adminSettings" class="grid lg:grid-cols-3 gap-6">
                    <div class="bg-black/35 p-5 rounded-2xl border border-white/10 space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-base font-bold text-sky-400"><i class="fa-solid fa-image mr-1"></i> Dashboard Main Image</h3>
                            <?php if ($hasCustomHero): ?>
                            <form method="POST">
                                <input type="hidden" name="admin_action" value="reset_hero_image">
                                <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-500/20 hover:bg-rose-600 text-rose-300 hover:text-white border border-rose-400/30 text-[11px] font-semibold transition" title="Delete custom image & restore default">
                                    <i class="fa-solid fa-trash mr-1"></i>Delete Banner
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <img src="<?= htmlspecialchars($heroSrc) ?>" alt="Current Hero" class="w-full h-32 object-cover rounded-xl border border-white/10">
                        <form method="POST" enctype="multipart/form-data" class="space-y-2.5">
                            <input type="hidden" name="admin_action" value="update_hero_image">
                            <label class="block text-[11px] text-gray-400">Upload local JPG, PNG, or WEBP</label>
                            <input type="file" name="hero_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required class="w-full text-xs text-gray-400">
                            <button type="submit" class="w-full py-2.5 rounded-xl bg-sky-600 hover:bg-sky-500 text-white text-xs font-bold">Update Main Image</button>
                        </form>
                    </div>

                    <div class="bg-black/35 p-5 rounded-2xl border border-white/10">
                        <h3 class="text-base font-bold text-purple-400 mb-3"><i class="fa-solid fa-print mr-1"></i> Printing Rates (/ sq.ft)</h3>
                        <form method="POST" class="space-y-3">
                            <input type="hidden" name="admin_action" value="update_rates">
                            <div>
                                <label class="block text-xs text-gray-400 mb-1">4-Pass Rate (LKR)</label>
                                <input type="number" step="0.01" name="pass_4_rate" value="<?= $rates['pass_4_rate'] ?>" required class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs text-gray-400 mb-1">6-Pass Rate (LKR)</label>
                                <input type="number" step="0.01" name="pass_6_rate" value="<?= $rates['pass_6_rate'] ?>" required class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs text-gray-400 mb-1">Minimum Charge (LKR)</label>
                                <input type="number" step="0.01" name="min_charge" value="<?= $rates['min_charge'] ?>" required class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-sm">
                            </div>
                            <button type="submit" class="w-full py-2.5 rounded-xl bg-purple-600 hover:bg-purple-500 text-white text-xs font-bold">Save Print Rates</button>
                        </form>
                    </div>

                    <div class="bg-black/35 p-5 rounded-2xl border border-white/10">
                        <h3 class="text-base font-bold text-pink-400 mb-3"><i class="fa-solid fa-bullhorn mr-1"></i> Center Offer Popup</h3>
                        <form method="POST" enctype="multipart/form-data" class="space-y-2.5 mb-3">
                            <input type="hidden" name="admin_action" value="add_popup">
                            <input type="text" name="title" placeholder="Offer Title" required class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                            <input type="text" name="discount_badge" placeholder="Badge (e.g. 20% OFF)" required class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                            <textarea name="description" rows="2" placeholder="Offer details..." required class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs"></textarea>
                            <input type="file" name="popup_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" class="text-[11px] text-gray-400">
                            <button type="submit" class="w-full py-2 rounded-xl bg-pink-600 hover:bg-pink-500 text-white text-xs font-bold">Publish Popup</button>
                        </form>
                        <div class="space-y-1.5 max-h-24 overflow-y-auto">
                            <?php foreach ($popups as $p): ?>
                            <div class="flex items-center justify-between bg-black/50 px-2.5 py-1.5 rounded-lg text-xs">
                                <span class="truncate mr-2"><?= htmlspecialchars($p['title']) ?></span>
                                <form method="POST">
                                    <input type="hidden" name="admin_action" value="toggle_popup">
                                    <input type="hidden" name="popup_id" value="<?= $p['id'] ?>">
                                    <button class="px-2 py-0.5 rounded text-[10px] text-white <?= $p['is_active'] ? 'bg-green-600' : 'bg-gray-700' ?>">
                                        <?= $p['is_active'] ? 'Active' : 'Off' ?>
                                    </button>
                                </form>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- 3. Drag & Drop Service Order + Add/Edit/Delete Services & Banners -->
                <div id="adminServices" class="bg-black/35 p-4 sm:p-5 rounded-2xl border border-white/10 space-y-5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-lg font-bold"><i class="fa-solid fa-layer-group text-pink-400 mr-2"></i> Services, Drag & Drop Order & Banners</h2>
                        <button type="button" onclick="saveDragOrder()" id="saveOrderBtn" class="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold transition">
                            <i class="fa-solid fa-arrows-up-down mr-1"></i>Save Display Order
                        </button>
                    </div>

                    <form method="POST" enctype="multipart/form-data" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-7 gap-2.5 bg-black/40 p-3.5 rounded-xl border border-white/10">
                        <input type="hidden" name="admin_action" value="add_service">
                        <input type="text" name="title" placeholder="New Service Title" required class="sm:col-span-2 bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                        <input type="text" name="category" placeholder="Category" required class="bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                        <input type="number" step="0.01" name="base_price" placeholder="Price (LKR)" required class="bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                        <input type="text" name="price_prefix" placeholder="Starting from " class="bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                        <input type="text" name="price_suffix" value="LKR" class="bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                        <select name="placement" class="bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                            <option value="last">Show Last (End)</option>
                            <option value="first">Show First (Top)</option>
                        </select>
                        <input type="text" name="description" placeholder="Short description" required class="sm:col-span-2 lg:col-span-3 bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                        <input type="file" name="service_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" class="sm:col-span-2 text-xs text-gray-400 self-center">
                        <button type="submit" class="sm:col-span-2 bg-pink-600 hover:bg-pink-500 text-white rounded-xl py-2 font-bold text-xs">+ Add Service</button>
                    </form>

                    <p class="text-[11px] text-gray-400"><i class="fa-solid fa-grip-lines mr-1 text-pink-400"></i> Drag and drop cards to reorder how they appear on the website, then click <strong>Save Display Order</strong>.</p>

                    <div id="sortableServicesGrid" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                        <?php foreach ($services as $srv):
                            $hasCustomBanner = ($srv['image_path'] !== DEFAULT_SERVICE_IMAGE) && (strpos($srv['image_path'], 'http') !== 0);
                            $imgSrc = (strpos($srv['image_path'], 'http') === 0) ? $srv['image_path'] : 'uploads/services/' . $srv['image_path'];
                        ?>
                        <div class="drag-item bg-black/50 border border-white/10 rounded-2xl p-3.5 space-y-2.5 cursor-grab active:cursor-grabbing"
                             draggable="true"
                             data-service-id="<?= $srv['id'] ?>">
                            <div class="flex items-center justify-between text-[11px] text-gray-400">
                                <span class="font-semibold text-pink-300"><i class="fa-solid fa-grip-vertical mr-1.5 text-gray-400"></i>Drag to Reorder</span>
                                <span><?= htmlspecialchars($srv['category']) ?></span>
                            </div>

                            <div class="relative">
                                <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($srv['title']) ?>" class="w-full h-28 object-cover rounded-xl">
                                <?php if ($hasCustomBanner): ?>
                                <form method="POST" class="absolute top-2 right-2">
                                    <input type="hidden" name="admin_action" value="reset_service_image">
                                    <input type="hidden" name="service_id" value="<?= $srv['id'] ?>">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg bg-black/80 hover:bg-rose-600 text-rose-300 hover:text-white border border-rose-400/40 text-[10px] font-bold transition" title="Delete banner & restore default">
                                        <i class="fa-solid fa-trash mr-1"></i>Delete Banner
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>

                            <form method="POST" enctype="multipart/form-data" class="space-y-2">
                                <input type="hidden" name="admin_action" value="edit_service">
                                <input type="hidden" name="service_id" value="<?= $srv['id'] ?>">
                                <input type="text" name="title" value="<?= htmlspecialchars($srv['title']) ?>" class="w-full bg-black/70 border border-white/15 rounded-lg px-2.5 py-1.5 text-xs font-bold">
                                <div class="grid grid-cols-3 gap-1.5">
                                    <input type="text" name="price_prefix" value="<?= htmlspecialchars($srv['price_prefix']) ?>" placeholder="Prefix" class="bg-black/70 border border-white/15 rounded-lg px-2 py-1 text-xs">
                                    <input type="number" step="0.01" name="base_price" value="<?= $srv['base_price'] ?>" class="bg-black/70 border border-white/15 rounded-lg px-2 py-1 text-xs text-pink-400 font-bold">
                                    <input type="text" name="price_suffix" value="<?= htmlspecialchars($srv['price_suffix']) ?>" class="bg-black/70 border border-white/15 rounded-lg px-2 py-1 text-xs">
                                </div>
                                <label class="block text-[10px] text-gray-400">Change Banner (JPG, PNG, WEBP):</label>
                                <input type="file" name="new_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" class="text-[11px] text-gray-400 w-full">
                                <div class="flex justify-between items-center pt-1">
                                    <button type="submit" class="px-3 py-1.5 bg-purple-600 text-white rounded-lg text-xs font-semibold">Update</button>
                            </form>
                                    <button type="button" onclick="confirmDeleteService(<?= $srv['id'] ?>, '<?= htmlspecialchars(addslashes($srv['title'])) ?>')" class="px-3 py-1.5 bg-rose-600/25 hover:bg-rose-600 text-rose-300 hover:text-white rounded-lg text-xs font-semibold transition">
                                        Delete
                                    </button>
                                </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- 4. Admin Security + Users + Activity Logs + Full System Reset -->
                <div id="adminUsersLogs" class="grid lg:grid-cols-3 gap-6">
                    <div class="bg-black/35 p-5 rounded-2xl border border-white/10 space-y-4">
                        <div>
                            <h3 class="text-base font-bold text-emerald-400 mb-3"><i class="fa-solid fa-key mr-1"></i> Admin Credentials</h3>
                            <form id="changeAdminPassForm" class="space-y-2.5">
                                <input type="hidden" name="ajax_action" value="change_admin_credentials">
                                <div class="relative">
                                    <input type="password" name="current_password" id="adminCurrentPass" placeholder="Current Password" required class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 pr-9 text-xs">
                                    <button type="button" onclick="togglePasswordVisibility('adminCurrentPass', this)" class="absolute inset-y-0 right-2.5 text-gray-400 hover:text-white text-xs">
                                        <i class="fa-solid fa-eye"></i>
                                    </button>
                                </div>
                                <input type="text" name="new_username" value="<?= htmlspecialchars($currentUser) ?>" placeholder="New Admin Username" class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 text-xs">
                                <div class="relative">
                                    <input type="password" name="new_password" id="adminNewPass" placeholder="New Password (leave blank to keep)" class="w-full bg-black/60 border border-white/15 rounded-xl px-3 py-2 pr-9 text-xs">
                                    <button type="button" onclick="togglePasswordVisibility('adminNewPass', this)" class="absolute inset-y-0 right-2.5 text-gray-400 hover:text-white text-xs">
                                        <i class="fa-solid fa-eye"></i>
                                    </button>
                                </div>
                                <button type="submit" class="w-full py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold">Update Credentials</button>
                            </form>
                        </div>

                        <div class="pt-3 border-t border-white/10 space-y-2">
                            <h4 class="text-xs font-bold uppercase text-rose-400"><i class="fa-solid fa-rotate mr-1"></i> Reset System Records</h4>
                            <p class="text-[11px] text-gray-400">Clears orders, users, messages & logs. Keeps services & settings.</p>
                            <button type="button" onclick="openSystemResetModal()" class="w-full py-2 rounded-xl bg-rose-600/25 hover:bg-rose-600 text-rose-300 hover:text-white border border-rose-500/40 text-xs font-bold transition">
                                Reset System Records
                            </button>
                        </div>
                    </div>

                    <div class="bg-black/35 p-5 rounded-2xl border border-white/10">
                        <h3 class="text-base font-bold mb-3"><i class="fa-solid fa-users text-sky-400 mr-1"></i> Registered Users (<?= $totalUsersCount ?>)</h3>
                        <div class="overflow-x-auto max-h-60">
                            <table class="w-full text-left text-xs min-w-[320px]">
                                <thead class="text-gray-400 border-b border-white/10">
                                    <tr>
                                        <th class="py-2">Username</th>
                                        <th class="py-2">Email</th>
                                        <th class="py-2">Phone</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-white/5">
                                    <?php foreach ($users as $u): ?>
                                    <tr>
                                        <td class="py-2 font-semibold"><?= htmlspecialchars($u['username']) ?></td>
                                        <td class="py-2 text-gray-300"><?= htmlspecialchars($u['email']) ?></td>
                                        <td class="py-2 text-gray-400"><?= htmlspecialchars($u['phone'] ?: '-') ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="bg-black/35 p-5 rounded-2xl border border-white/10">
                        <h3 class="text-base font-bold mb-3"><i class="fa-solid fa-wave-square text-emerald-400 mr-1"></i> User Activity Monitor</h3>
                        <div class="space-y-2 max-h-60 overflow-y-auto text-xs">
                            <?php foreach ($logs as $log):
                                $isDelLog = stripos($log['action'], 'DELETED Order') !== false;
                            ?>
                            <div class="p-2.5 rounded-xl flex justify-between items-start gap-2 <?= $isDelLog ? 'bg-rose-500/15 border border-rose-500/30' : 'bg-black/50' ?>">
                                <div>
                                    <span class="font-bold <?= $isDelLog ? 'text-rose-400' : 'text-pink-400' ?>"><?= htmlspecialchars($log['username']) ?></span>
                                    <span class="text-gray-300 ml-1"><?= htmlspecialchars($log['action']) ?></span>
                                </div>
                                <span class="text-[10px] text-gray-500 shrink-0"><?= date('H:i', strtotime($log['created_at'])) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <?php else: ?>
        <!-- CUSTOMER STOREFRONT & DIGITAL PRINTING CALCULATOR -->
        <section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-10 sm:pt-14 pb-14 sm:pb-20">
            <div class="grid lg:grid-cols-12 gap-8 lg:gap-12 items-center">
                <div class="lg:col-span-7 space-y-5">
                    <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-pink-500/10 border border-pink-500/30 text-pink-400 text-xs font-semibold">
                        <span class="w-2 h-2 rounded-full bg-pink-500"></span> Design Studio & Digital Printing
                    </div>
                    <h1 class="text-4xl sm:text-5xl lg:text-6xl font-bold leading-tight">
                        Creative Visuals & <br>
                        <span class="neon-gradient-text">Digital Printing.</span>
                    </h1>
                    <p class="text-gray-400 text-sm sm:text-base lg:text-lg max-w-xl leading-relaxed">
                        Creative designs and fast digital printing for your business.
                    </p>
                    <div class="flex flex-wrap gap-3 pt-1">
                        <a href="#calculator" class="neon-btn px-6 py-3 rounded-full text-sm font-semibold text-white flex items-center gap-2">
                            <i class="fa-solid fa-calculator"></i> Print Quote Calculator
                        </a>
                        <a href="#services" class="px-6 py-3 rounded-full text-sm font-semibold bg-white/5 hover:bg-white/10 border border-white/15 transition">
                            View Services & Rates
                        </a>
                        <?php if ($isLoggedIn): ?>
                        <a href="#myOrders" class="px-6 py-3 rounded-full text-sm font-semibold bg-emerald-500/15 hover:bg-emerald-500/25 text-emerald-300 border border-emerald-500/30 transition">
                            <i class="fa-solid fa-box-open mr-1"></i> My Orders (<?= count($myOrders) ?>)
                        </a>
                        <?php endif; ?>
                    </div>

                    <div class="grid grid-cols-3 gap-4 pt-5 border-t border-white/10 max-w-md">
                        <div>
                            <div class="text-xl sm:text-2xl font-bold brand-font text-white"><?= count($services) ?>+</div>
                            <div class="text-[11px] sm:text-xs text-gray-400">Active Services</div>
                        </div>
                        <div>
                            <div class="text-xl sm:text-2xl font-bold brand-font text-pink-400">4 & 6 Pass</div>
                            <div class="text-[11px] sm:text-xs text-gray-400">Print Quality</div>
                        </div>
                        <div>
                            <div class="text-xl sm:text-2xl font-bold brand-font text-purple-400">ft / in</div>
                            <div class="text-[11px] sm:text-xs text-gray-400">Flexible Units</div>
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-5">
                    <div class="glass-card p-3 sm:p-5 rounded-3xl">
                        <img src="<?= htmlspecialchars($heroSrc) ?>" alt="PrimePixel Creative Showcase" class="w-full h-64 sm:h-80 lg:h-[380px] object-cover rounded-2xl">
                    </div>
                </div>
            </div>
        </section>

        <div class="bg-gradient-to-r from-pink-600/20 via-purple-600/20 to-pink-600/20 border-y border-white/10 py-3 overflow-hidden">
            <div class="animate-marquee whitespace-nowrap text-xs sm:text-sm font-semibold tracking-wider uppercase text-gray-200">
                <span class="mx-5">✦ Social Media Posts</span>
                <span class="mx-5 text-pink-400">✦ 4-Pass & 6-Pass Printing</span>
                <span class="mx-5">✦ Websites & App UI/UX</span>
                <span class="mx-5 text-purple-400">✦ Packaging & Labels</span>
                <span class="mx-5">✦ Banners & Signage</span>
                <span class="mx-5 text-pink-400">✦ Photo Retouching</span>
                <span class="mx-5">✦ Social Media Posts</span>
                <span class="mx-5 text-pink-400">✦ 4-Pass & 6-Pass Printing</span>
                <span class="mx-5">✦ Websites & App UI/UX</span>
                <span class="mx-5 text-purple-400">✦ Packaging & Labels</span>
            </div>
        </div>

        <section id="services" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-14 sm:py-20">
            <div class="flex flex-col md:flex-row md:items-end justify-between mb-8 gap-4">
                <div>
                    <h2 class="text-2xl sm:text-4xl font-bold">Our Services & <span class="neon-gradient-text">Rates</span></h2>
                    <p class="text-gray-400 text-xs sm:text-sm mt-1">Sign in to your account to place an order on any service.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" onclick="filterServices('all', this)" class="filter-btn px-3.5 py-1.5 rounded-full text-xs font-semibold bg-pink-600 text-white">All</button>
                    <?php foreach ($categories as $cat): ?>
                        <button type="button" onclick="filterServices('<?= htmlspecialchars($cat) ?>', this)" class="filter-btn px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white/5 hover:bg-white/10 text-gray-300 border border-white/10">
                            <?= htmlspecialchars($cat) ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
                <?php foreach ($services as $srv):
                    $imgSrc = (strpos($srv['image_path'], 'http') === 0) ? $srv['image_path'] : 'uploads/services/' . $srv['image_path'];
                ?>
                <div class="service-card glass-card rounded-2xl overflow-hidden flex flex-col justify-between" data-category="<?= htmlspecialchars($srv['category']) ?>">
                    <div>
                        <div class="relative h-44 sm:h-48 overflow-hidden bg-black/40">
                            <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($srv['title']) ?>" class="w-full h-full object-cover hover:scale-105 transition duration-500">
                        </div>
                        <div class="p-5">
                            <h3 class="text-lg sm:text-xl font-bold text-white mb-1.5"><?= htmlspecialchars($srv['title']) ?></h3>
                            <p class="text-gray-400 text-xs sm:text-sm leading-relaxed"><?= htmlspecialchars($srv['description']) ?></p>
                        </div>
                    </div>
                    <div class="px-5 pb-5 pt-3 border-t border-white/10 flex items-center justify-between gap-2">
                        <div>
                            <span class="block text-[10px] text-gray-400 uppercase"><?= htmlspecialchars($srv['price_prefix'] ?: 'Fixed Rate') ?></span>
                            <span class="text-base sm:text-lg font-bold text-pink-400">
                                <?= number_format($srv['base_price'], 0) ?> <span class="text-xs text-gray-300"><?= htmlspecialchars($srv['price_suffix']) ?></span>
                            </span>
                        </div>
                        <button type="button" onclick="handleOrderClick('service', '<?= htmlspecialchars(addslashes($srv['title'])) ?>', <?= floatval($srv['base_price']) ?>, 'Standard Design Package')"
                                class="px-3.5 py-2 rounded-xl bg-white/10 hover:bg-pink-600 text-white text-xs font-semibold transition shrink-0">
                            Order Now
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section id="calculator" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 sm:py-16">
            <div class="glass-card rounded-3xl p-5 sm:p-8 lg:p-10 border border-pink-500/25">
                <div class="grid lg:grid-cols-12 gap-8 items-center">
                    <div class="lg:col-span-7 space-y-5">
                        <div>
                            <span class="text-xs font-bold uppercase tracking-wider text-pink-400">Instant Quotation</span>
                            <h2 class="text-2xl sm:text-4xl font-bold mt-1">Digital Printing <span class="neon-gradient-text">Calculator</span></h2>
                            <p class="text-gray-400 text-xs sm:text-sm mt-1">Choose Feet or Inches, enter dimensions, and select 4-Pass or 6-Pass quality.</p>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold uppercase text-gray-300 mb-2">1. Measurement Unit</label>
                            <div class="grid grid-cols-2 gap-3 max-w-sm">
                                <button type="button" id="unitFeetBtn" onclick="setUnit('feet')" class="py-2.5 px-4 rounded-xl font-semibold text-xs sm:text-sm bg-pink-600 text-white border border-pink-400 transition">
                                    Feet (ft)
                                </button>
                                <button type="button" id="unitInchBtn" onclick="setUnit('inches')" class="py-2.5 px-4 rounded-xl font-semibold text-xs sm:text-sm bg-white/5 text-gray-300 border border-white/10 hover:bg-white/10 transition">
                                    Inches (in)
                                </button>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div>
                                <label class="block text-xs text-gray-400 mb-1">Width (<span class="unitLabel">ft</span>)</label>
                                <input type="number" id="printWidth" value="4" min="0.1" step="0.1" oninput="calculatePrintQuote()"
                                       class="w-full bg-black/50 border border-white/15 rounded-xl px-4 py-2.5 text-sm text-white focus:border-pink-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-xs text-gray-400 mb-1">Height (<span class="unitLabel">ft</span>)</label>
                                <input type="number" id="printHeight" value="2" min="0.1" step="0.1" oninput="calculatePrintQuote()"
                                       class="w-full bg-black/50 border border-white/15 rounded-xl px-4 py-2.5 text-sm text-white focus:border-pink-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-xs text-gray-400 mb-1">Quantity</label>
                                <input type="number" id="printQty" value="1" min="1" step="1" oninput="calculatePrintQuote()"
                                       class="w-full bg-black/50 border border-white/15 rounded-xl px-4 py-2.5 text-sm text-white focus:border-pink-500 focus:outline-none">
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold uppercase text-gray-300 mb-2">2. Print Quality</label>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label class="cursor-pointer">
                                    <input type="radio" name="printPass" value="4pass" checked onchange="calculatePrintQuote()" class="peer hidden">
                                    <div class="p-4 rounded-2xl bg-black/40 border border-white/10 peer-checked:border-pink-500 peer-checked:bg-pink-500/10 transition">
                                        <div class="flex justify-between items-center">
                                            <span class="font-bold text-sm text-white">4-Pass (Normal Quality)</span>
                                            <span class="text-[11px] px-2 py-0.5 rounded bg-white/10 text-gray-300">Standard</span>
                                        </div>
                                        <p class="text-xs text-gray-400 mt-1">Outdoor banners & general prints.</p>
                                        <p class="text-sm font-bold text-pink-400 mt-2">Rs. <?= number_format($rates['pass_4_rate'], 0) ?> / sq.ft</p>
                                    </div>
                                </label>

                                <label class="cursor-pointer">
                                    <input type="radio" name="printPass" value="6pass" onchange="calculatePrintQuote()" class="peer hidden">
                                    <div class="p-4 rounded-2xl bg-black/40 border border-white/10 peer-checked:border-purple-500 peer-checked:bg-purple-500/10 transition">
                                        <div class="flex justify-between items-center">
                                            <span class="font-bold text-sm text-white">6-Pass (High Quality)</span>
                                            <span class="text-[11px] px-2 py-0.5 rounded bg-purple-500/20 text-purple-300">HD</span>
                                        </div>
                                        <p class="text-xs text-gray-400 mt-1">Sharp detail for indoor posters & stickers.</p>
                                        <p class="text-sm font-bold text-purple-400 mt-2">Rs. <?= number_format($rates['pass_6_rate'], 0) ?> / sq.ft</p>
                                    </div>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="lg:col-span-5">
                        <div class="quote-summary-box p-6 rounded-2xl space-y-4">
                            <div class="flex items-center justify-between border-b border-white/10 pb-3">
                                <span class="text-sm font-semibold text-gray-300">Quotation Summary</span>
                                <span class="text-xs text-pink-400 font-mono">INSTANT</span>
                            </div>
                            <div class="space-y-2 text-xs sm:text-sm">
                                <div class="flex justify-between text-gray-400">
                                    <span>Size:</span>
                                    <span id="quoteDimText" class="text-white font-medium">4 ft × 2 ft</span>
                                </div>
                                <div class="flex justify-between text-gray-400">
                                    <span>Area:</span>
                                    <span id="quoteAreaText" class="text-white font-medium">8.00 sq.ft</span>
                                </div>
                                <div class="flex justify-between text-gray-400">
                                    <span>Quality:</span>
                                    <span id="quoteQualityText" class="text-pink-400 font-medium">4-Pass (Normal Quality)</span>
                                </div>
                                <div class="flex justify-between text-gray-400">
                                    <span>Quantity:</span>
                                    <span id="quoteQtyText" class="text-white font-medium">1</span>
                                </div>
                            </div>
                            <div class="pt-3 border-t border-white/10">
                                <span class="text-xs text-gray-400 block">Estimated Total</span>
                                <div class="text-2xl sm:text-3xl font-bold brand-font text-white mt-1">
                                    LKR <span id="quoteTotalPrice" class="neon-gradient-text">1,200.00</span>
                                </div>
                            </div>
                            <button type="button" onclick="orderDigitalPrint()" class="w-full neon-btn py-3 rounded-xl font-bold text-white text-sm flex items-center justify-center gap-2">
                                <i class="fa-solid fa-paper-plane"></i> Place Digital Print Order
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <?php if ($isLoggedIn): ?>
        <!-- CUSTOMER MY ORDERS & PASSWORD CHANGE SECTION -->
        <section id="myOrders" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-6">
            <div class="glass-card rounded-3xl p-5 sm:p-8 border border-emerald-500/25 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-white/10 pb-3">
                    <div>
                        <span class="text-xs font-bold uppercase text-emerald-400">Customer Account</span>
                        <h2 class="text-2xl sm:text-3xl font-bold text-white">My Orders</h2>
                    </div>
                    <span class="text-xs bg-white/5 px-3 py-1.5 rounded-full border border-white/10 text-gray-300">
                        Total: <?= count($myOrders) ?>
                    </span>
                </div>

                <?php if (count($myOrders) === 0): ?>
                    <p class="text-sm text-gray-400 py-4">You haven't placed any orders yet.</p>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs sm:text-sm min-w-[600px]">
                            <thead class="text-xs uppercase text-gray-400 border-b border-white/10">
                                <tr>
                                    <th class="py-2.5 px-2">Order ID</th>
                                    <th class="py-2.5 px-2">Service</th>
                                    <th class="py-2.5 px-2">Details</th>
                                    <th class="py-2.5 px-2">Price (LKR)</th>
                                    <th class="py-2.5 px-2">Status</th>
                                    <th class="py-2.5 px-2 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-white/5">
                                <?php foreach ($myOrders as $mo):
                                    $badgeClass = 'bg-amber-500/20 text-amber-300 border-amber-500/30';
                                    if ($mo['status'] === 'Completed') $badgeClass = 'bg-emerald-500/20 text-emerald-300 border-emerald-500/30';
                                    elseif ($mo['status'] === 'In Progress') $badgeClass = 'bg-sky-500/20 text-sky-300 border-sky-500/30';
                                    elseif ($mo['status'] === 'Cancelled') $badgeClass = 'bg-rose-500/20 text-rose-300 border-rose-500/30';
                                ?>
                                <tr id="myOrderRow-<?= $mo['id'] ?>">
                                    <td class="py-2.5 px-2 font-mono font-semibold">#<?= $mo['id'] ?></td>
                                    <td class="py-2.5 px-2 text-pink-300 font-semibold"><?= htmlspecialchars($mo['service_title']) ?></td>
                                    <td class="py-2.5 px-2 text-xs text-gray-300 max-w-xs"><?= htmlspecialchars($mo['details']) ?></td>
                                    <td class="py-2.5 px-2 font-bold"><?= number_format($mo['estimated_price'], 2) ?></td>
                                    <td class="py-2.5 px-2">
                                        <span class="px-2.5 py-1 rounded-full text-xs font-semibold border <?= $badgeClass ?>">
                                            <?= htmlspecialchars($mo['status']) ?>
                                        </span>
                                    </td>
                                    <td class="py-2.5 px-2 text-right">
                                        <button type="button" onclick="deleteMyOrder(<?= $mo['id'] ?>)" class="px-2.5 py-1 rounded-lg bg-rose-600/20 hover:bg-rose-600 text-rose-300 hover:text-white text-xs font-semibold transition">
                                            <i class="fa-solid fa-trash mr-1"></i>Delete
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Change Account Password Box -->
            <div class="glass-card rounded-3xl p-5 sm:p-7 border border-purple-500/25 max-w-xl">
                <h3 class="text-lg sm:text-xl font-bold text-white mb-1"><i class="fa-solid fa-lock text-purple-400 mr-2"></i>Change Account Password</h3>
                <p class="text-xs text-gray-400 mb-4">After updating, only your new password will unlock this account.</p>
                <form id="userChangePassForm" class="space-y-3">
                    <input type="hidden" name="ajax_action" value="change_user_password">
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Current Password *</label>
                        <div class="relative">
                            <input type="password" name="current_password" id="userCurPass" required class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 pr-10 text-sm text-white">
                            <button type="button" onclick="togglePasswordVisibility('userCurPass', this)" class="absolute inset-y-0 right-3 text-gray-400 hover:text-white text-xs">
                                <i class="fa-solid fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">New Password *</label>
                        <div class="relative">
                            <input type="password" name="new_password" id="userNewPass" required class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 pr-10 text-sm text-white">
                            <button type="button" onclick="togglePasswordVisibility('userNewPass', this)" class="absolute inset-y-0 right-3 text-gray-400 hover:text-white text-xs">
                                <i class="fa-solid fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="neon-btn px-5 py-2.5 rounded-xl text-xs sm:text-sm font-bold text-white">Update Password</button>
                </form>
            </div>
        </section>
        <?php endif; ?>

        <!-- CONTACT US SECTION + SPECIAL MESSAGE NOTIFICATION TO ADMIN -->
        <section id="contact" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 sm:py-16">
            <div class="glass-card rounded-3xl p-5 sm:p-8 lg:p-10 border border-purple-500/25">
                <div class="grid lg:grid-cols-12 gap-8 items-start">
                    <div class="lg:col-span-5 space-y-5">
                        <div>
                            <span class="text-xs font-bold uppercase tracking-wider text-pink-400">Get In Touch</span>
                            <h2 class="text-2xl sm:text-4xl font-bold mt-1">Contact <span class="neon-gradient-text">Us</span></h2>
                            <p class="text-gray-400 text-xs sm:text-sm mt-1">Reach out directly or send your question as a special notification to the admin panel.</p>
                        </div>

                        <div class="space-y-3 text-xs sm:text-sm">
                            <div class="p-3.5 rounded-2xl bg-black/40 border border-white/10 flex items-center gap-3">
                                <div class="w-9 h-9 rounded-xl bg-pink-500/15 text-pink-400 flex items-center justify-center shrink-0">
                                    <i class="fa-solid fa-phone"></i>
                                </div>
                                <div>
                                    <span class="block text-[11px] text-gray-400">Phone Number</span>
                                    <a href="tel:0762566641" class="font-bold text-white hover:text-pink-400">0762566641</a>
                                </div>
                            </div>

                            <div class="p-3.5 rounded-2xl bg-black/40 border border-white/10 flex items-center gap-3">
                                <div class="w-9 h-9 rounded-xl bg-emerald-500/15 text-emerald-400 flex items-center justify-center shrink-0">
                                    <i class="fa-brands fa-whatsapp text-base"></i>
                                </div>
                                <div>
                                    <span class="block text-[11px] text-gray-400">WhatsApp</span>
                                    <a href="https://api.whatsapp.com/send?phone=94762566641" target="_blank" class="font-bold text-white hover:text-emerald-400">0762566641</a>
                                </div>
                            </div>

                            <div class="p-3.5 rounded-2xl bg-black/40 border border-white/10 flex items-center gap-3">
                                <div class="w-9 h-9 rounded-xl bg-purple-500/15 text-purple-400 flex items-center justify-center shrink-0">
                                    <i class="fa-solid fa-envelope"></i>
                                </div>
                                <div>
                                    <span class="block text-[11px] text-gray-400">Email</span>
                                    <a href="mailto:garukamaduhansa200@gmail.com" class="font-bold text-white hover:text-purple-400 break-all">garukamaduhansa200@gmail.com</a>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="lg:col-span-7">
                        <div class="p-5 sm:p-6 rounded-2xl bg-black/40 border border-white/10 space-y-4">
                            <div>
                                <h3 class="text-lg sm:text-xl font-bold text-white">Send a Question / Message</h3>
                                <p class="text-xs text-gray-400 mt-0.5">Appears in the Admin Panel as a Special Message Notification.</p>
                            </div>
                            <form id="specialMessageForm" class="space-y-3.5">
                                <input type="hidden" name="ajax_action" value="send_special_message">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                    <div>
                                        <label class="block text-xs text-gray-400 mb-1">Your Name *</label>
                                        <input type="text" name="sender_name" required value="<?= htmlspecialchars($isLoggedIn ? $currentUser : '') ?>" class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                                    </div>
                                    <div>
                                        <label class="block text-xs text-gray-400 mb-1">Phone or Email *</label>
                                        <input type="text" name="sender_contact" required placeholder="07X XXXXXXX or email" class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs text-gray-400 mb-1">Your Question / Message *</label>
                                    <textarea name="message" rows="4" required placeholder="Type your question or inquiry here..." class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white"></textarea>
                                </div>
                                <button type="submit" class="neon-btn px-6 py-3 rounded-xl text-sm font-bold text-white flex items-center gap-2">
                                    <i class="fa-solid fa-paper-plane"></i> Send Special Message
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Tools Section -->
        <section id="tools" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10">
            <p class="text-center text-xs font-bold uppercase tracking-widest text-gray-400 mb-6">Tools We Work With</p>
            <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
                <div class="glass-card p-3.5 rounded-2xl flex flex-col items-center justify-center gap-2 text-center">
                    <div class="w-10 h-10 rounded-xl border flex items-center justify-center font-bold text-sm text-sky-400 border-sky-500/30 bg-sky-500/10">Ps</div>
                    <span class="text-xs font-semibold text-gray-300">Photoshop</span>
                </div>

                <div class="glass-card p-3.5 rounded-2xl flex flex-col items-center justify-center gap-2 text-center">
                    <div class="w-10 h-10 rounded-xl border flex items-center justify-center font-bold text-sm text-orange-400 border-orange-500/30 bg-orange-500/10">Ai</div>
                    <span class="text-xs font-semibold text-gray-300">Illustrator</span>
                </div>

                <div class="glass-card p-3.5 rounded-2xl flex flex-col items-center justify-center gap-2 text-center">
                    <div class="w-10 h-10 rounded-xl border flex items-center justify-center font-bold text-base text-purple-400 border-purple-500/30 bg-purple-500/10"><i class="fa-brands fa-figma"></i></div>
                    <span class="text-xs font-semibold text-gray-300">Figma</span>
                </div>

                <div class="glass-card p-3.5 rounded-2xl flex flex-col items-center justify-center gap-2 text-center">
                    <div class="w-10 h-10 rounded-full flex items-center justify-center font-bold text-xs text-white shadow-md" style="background: linear-gradient(135deg, #00C4CC 0%, #7D2AE8 100%);">
                        Canva
                    </div>
                    <span class="text-xs font-semibold text-gray-300">Canva</span>
                </div>

                <div class="glass-card p-3.5 rounded-2xl flex flex-col items-center justify-center gap-2 text-center">
                    <div class="w-10 h-10 rounded-xl border flex items-center justify-center font-bold text-base text-pink-400 border-pink-500/30 bg-pink-500/10"><i class="fa-solid fa-wand-magic-sparkles"></i></div>
                    <span class="text-xs font-semibold text-gray-300">Adobe Firefly</span>
                </div>

                <div class="glass-card p-3.5 rounded-2xl flex flex-col items-center justify-center gap-2 text-center">
                    <div class="w-10 h-10 rounded-xl border flex items-center justify-center font-bold text-base text-red-400 border-red-500/30 bg-red-500/10"><i class="fa-brands fa-pinterest"></i></div>
                    <span class="text-xs font-semibold text-gray-300">Pinterest</span>
                </div>

                <div class="glass-card p-3.5 rounded-2xl flex flex-col items-center justify-center gap-2 text-center">
                    <div class="w-10 h-10 rounded-xl border border-indigo-400/40 bg-indigo-500/15 flex items-center justify-center text-indigo-300">
                        <svg viewBox="0 0 24 24" class="w-5 h-5 fill-current" aria-hidden="true">
                            <path d="M13.8 3h2.4L22 18.5h-2.9l-1.2-3.4h-5.4l-1.1 3.4H8.5L13.8 3zm-.4 9.7h3.8L15.3 7l-1.9 5.7zM2 18.5L7.6 5.5h2.5L4.8 18.5H2z"/>
                        </svg>
                    </div>
                    <span class="text-xs font-semibold text-gray-300">Affinity</span>
                </div>
            </div>
        </section>
        <?php endif; ?>
    </main>

    <!-- Footer -->
    <footer class="border-t border-white/10 py-6 px-4 text-center text-xs text-gray-400">
        <p>© <?= date('Y') ?> <span class="text-white font-semibold">PrimePixel</span>. All Rights Reserved. | Developed by <span class="text-pink-400 font-semibold">Garuka Maduhansa</span></p>
    </footer>

    <!-- SYSTEM RESET CONFIRMATION MODAL (OK button appears after 3 seconds) -->
    <div id="systemResetModal" class="fixed inset-0 z-50 hidden bg-black/75 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-sm w-full rounded-3xl p-6 border border-rose-500/40 text-center space-y-4">
            <div class="w-12 h-12 rounded-2xl bg-rose-500/15 border border-rose-500/30 text-rose-400 flex items-center justify-center mx-auto text-lg">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </div>
            <h3 class="text-lg font-bold text-white">Reset System Records?</h3>
            <p class="text-xs text-gray-400">This will clear orders, customer users, special messages & logs. Your services will NOT be deleted.</p>
            <p id="resetCountdownText" class="text-xs font-bold text-amber-400">Please wait 3s for OK button...</p>
            <form method="POST" class="grid grid-cols-2 gap-3 pt-1">
                <input type="hidden" name="admin_action" value="reset_system_records">
                <button type="button" onclick="closeSystemResetModal()" class="py-2.5 rounded-xl bg-white/10 hover:bg-white/15 text-xs font-semibold text-gray-200">
                    Cancel
                </button>
                <button type="submit" id="confirmResetOkBtn" class="hidden py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-xs font-bold text-white">
                    OK
                </button>
                <div id="resetOkPlaceholder" class="py-2.5 rounded-xl bg-white/5 text-xs font-semibold text-gray-500 flex items-center justify-center border border-white/10">
                    Wait (3s)
                </div>
            </form>
        </div>
    </div>

    <!-- DELETE SERVICE CONFIRMATION MODAL -->
    <div id="deleteServiceModal" class="fixed inset-0 z-50 hidden bg-black/75 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-sm w-full rounded-3xl p-6 border border-rose-500/40 text-center space-y-4">
            <div class="w-12 h-12 rounded-2xl bg-rose-500/15 border border-rose-500/30 text-rose-400 flex items-center justify-center mx-auto text-lg">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </div>
            <h3 class="text-lg font-bold text-white">Delete Service?</h3>
            <p class="text-xs text-gray-400">Are you sure you want to delete <span id="deleteServiceNameLabel" class="font-bold text-white">this service</span>? This cannot be undone.</p>
            <form method="POST" class="grid grid-cols-2 gap-3 pt-1">
                <input type="hidden" name="admin_action" value="delete_service">
                <input type="hidden" name="service_id" id="deleteServiceIdInput" value="">
                <button type="button" onclick="closeModal('deleteServiceModal')" class="py-2.5 rounded-xl bg-white/10 hover:bg-white/15 text-xs font-semibold text-gray-200">
                    Cancel
                </button>
                <button type="submit" class="py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-xs font-bold text-white">
                    Yes, Delete
                </button>
            </form>
        </div>
    </div>

    <!-- LOGOUT CONFIRMATION MODAL -->
    <div id="logoutModal" class="fixed inset-0 z-50 hidden bg-black/75 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-sm w-full rounded-3xl p-6 border border-pink-500/35 text-center space-y-4">
            <div class="w-12 h-12 rounded-2xl bg-pink-500/15 border border-pink-500/30 text-pink-400 flex items-center justify-center mx-auto text-lg">
                <i class="fa-solid fa-right-from-bracket"></i>
            </div>
            <h3 class="text-lg font-bold text-white">Confirm Logout</h3>
            <p class="text-xs text-gray-400">Are you sure you want to sign out of your current session?</p>
            <div class="grid grid-cols-2 gap-3 pt-1">
                <button type="button" onclick="closeModal('logoutModal')" class="py-2.5 rounded-xl bg-white/10 hover:bg-white/15 text-xs font-semibold text-gray-200">
                    Cancel
                </button>
                <a href="index.php?action=logout" class="py-2.5 rounded-xl neon-btn text-xs font-bold text-white flex items-center justify-center">
                    Yes, Logout
                </a>
            </div>
        </div>
    </div>

    <!-- ORDER MODAL -->
    <div id="orderModal" class="fixed inset-0 z-50 hidden bg-black/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-md w-full rounded-3xl p-5 sm:p-7 border border-pink-500/30 relative max-h-[90vh] overflow-y-auto">
            <button type="button" onclick="closeModal('orderModal')" class="absolute top-4 right-4 text-gray-400 hover:text-white"><i class="fa-solid fa-xmark text-lg"></i></button>
            <h3 class="text-xl sm:text-2xl font-bold text-white mb-1">Place Order</h3>
            <p class="text-xs text-gray-400 mb-4">Saved directly to your account & Admin Panel.</p>

            <form id="orderForm" class="space-y-3.5">
                <input type="hidden" name="ajax_action" value="place_order">
                <input type="hidden" name="order_type" id="modalOrderType">
                <input type="hidden" name="service_title" id="modalServiceTitle">
                <input type="hidden" name="estimated_price" id="modalEstimatedPrice">

                <div class="p-3 rounded-xl bg-pink-500/10 border border-pink-500/20 flex justify-between items-center gap-2">
                    <span id="modalDisplayTitle" class="text-xs sm:text-sm font-bold text-white">Service</span>
                    <span id="modalDisplayPrice" class="text-xs sm:text-sm font-bold text-pink-400 shrink-0">LKR 0</span>
                </div>

                <div>
                    <label class="block text-xs text-gray-400 mb-1">Your Name *</label>
                    <input type="text" name="customer_name" required value="<?= htmlspecialchars($isLoggedIn ? $currentUser : '') ?>"
                           class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                </div>

                <div>
                    <label class="block text-xs text-gray-400 mb-1">Contact Number *</label>
                    <input type="text" name="customer_phone" required placeholder="07X XXXXXXX"
                           class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                </div>

                <div>
                    <label class="block text-xs text-gray-400 mb-1">Order / Size / Design Notes</label>
                    <textarea name="details" id="modalDetails" rows="3" class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white"></textarea>
                </div>

                <button type="submit" class="w-full neon-btn py-3 rounded-xl font-bold text-white text-sm">
                    Submit Order
                </button>
            </form>
        </div>
    </div>

    <!-- CUSTOMER AUTH MODAL -->
    <div id="authModal" class="fixed inset-0 z-50 hidden bg-black/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-md w-full rounded-3xl p-6 sm:p-7 border border-purple-500/30 relative">
            <button type="button" onclick="closeModal('authModal')" class="absolute top-4 right-4 text-gray-400 hover:text-white"><i class="fa-solid fa-xmark text-lg"></i></button>

            <div class="grid grid-cols-2 gap-2 p-1 rounded-2xl bg-black/40 border border-white/10 mb-5">
                <button type="button" id="tabLoginBtn" onclick="setAuthTab('login')" class="py-2 rounded-xl text-xs font-bold transition bg-pink-600 text-white">
                    Sign In
                </button>
                <button type="button" id="tabRegisterBtn" onclick="setAuthTab('register')" class="py-2 rounded-xl text-xs font-bold transition text-gray-400 hover:text-white">
                    Sign Up
                </button>
            </div>

            <h3 id="authTitle" class="text-xl font-bold text-white mb-1">Sign In to Your Account</h3>
            <p class="text-xs text-gray-400 mb-4">Sign in or create an account right here.</p>

            <form id="authForm" class="space-y-3.5">
                <input type="hidden" name="ajax_action" id="authAction" value="login">
                <div>
                    <label class="block text-xs text-gray-400 mb-1">Username or Email *</label>
                    <input type="text" name="username" required class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                </div>
                <div id="emailField" class="hidden">
                    <label class="block text-xs text-gray-400 mb-1">Email *</label>
                    <input type="email" name="email" id="authEmail" class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                </div>
                <div id="phoneField" class="hidden">
                    <label class="block text-xs text-gray-400 mb-1">Phone Number</label>
                    <input type="text" name="phone" class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                </div>
                <div>
                    <label class="block text-xs text-gray-400 mb-1">Password *</label>
                    <div class="relative">
                        <input type="password" name="password" id="authPasswordInput" required class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 pr-10 text-sm text-white">
                        <button type="button" onclick="togglePasswordVisibility('authPasswordInput', this)" class="absolute inset-y-0 right-3 text-gray-400 hover:text-white text-xs">
                            <i class="fa-solid fa-eye"></i>
                        </button>
                    </div>
                </div>
                <button type="submit" id="authSubmitBtn" class="w-full neon-btn py-3 rounded-xl font-bold text-white text-sm">Sign In</button>
            </form>
        </div>
    </div>

    <!-- IN-SITE ADMIN LOGIN + SECURITY CODE RESET MODAL -->
    <div id="adminLoginModal" class="fixed inset-0 z-50 hidden bg-black/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-sm w-full rounded-3xl p-6 border border-pink-500/40 relative space-y-4">
            <button type="button" onclick="closeModal('adminLoginModal')" class="absolute top-4 right-4 text-gray-400 hover:text-white"><i class="fa-solid fa-xmark text-lg"></i></button>

            <div id="adminLoginView">
                <h3 class="text-xl font-bold text-white mb-1">Admin Sign In</h3>
                <p class="text-xs text-gray-400 mb-4">Enter your admin username & password.</p>

                <form id="adminLoginForm" class="space-y-3.5">
                    <input type="hidden" name="ajax_action" value="admin_login">
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Username</label>
                        <input type="text" name="username" value="admin" required class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Password</label>
                        <div class="relative">
                            <input type="password" name="password" id="adminLoginPassInput" required class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2.5 pr-10 text-sm text-white">
                            <button type="button" onclick="togglePasswordVisibility('adminLoginPassInput', this)" class="absolute inset-y-0 right-3 text-gray-400 hover:text-white text-xs">
                                <i class="fa-solid fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="w-full neon-btn py-3 rounded-xl font-bold text-white text-sm">Unlock Admin Panel</button>
                </form>

                <button type="button" onclick="switchAdminResetView(true)" class="mt-3 w-full text-center text-xs text-amber-400 hover:underline">
                    Forgot password? Reset with Security Code
                </button>
            </div>

            <div id="adminResetView" class="hidden space-y-3">
                <h3 class="text-xl font-bold text-white">Reset Admin Password</h3>
                <p class="text-xs text-gray-400">Enter the Admin Security Code to reset password back to <span class="text-pink-400 font-semibold">admin123</span>.</p>
                <form id="adminResetForm" class="space-y-3">
                    <input type="hidden" name="ajax_action" value="reset_admin_password">
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Admin Username</label>
                        <input type="text" name="target_username" value="admin" class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Admin Security Code *</label>
                        <div class="relative">
                            <input type="password" name="security_code" id="adminSecCodeInput" required placeholder="Enter security code" class="w-full bg-black/50 border border-white/15 rounded-xl px-3.5 py-2 pr-10 text-sm text-white">
                            <button type="button" onclick="togglePasswordVisibility('adminSecCodeInput', this)" class="absolute inset-y-0 right-3 text-gray-400 hover:text-white text-xs">
                                <i class="fa-solid fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <button type="submit" class="w-full py-2.5 rounded-xl bg-amber-600 hover:bg-amber-500 font-bold text-white text-xs">Reset to admin123</button>
                </form>
                <button type="button" onclick="switchAdminResetView(false)" class="w-full text-center text-xs text-gray-400 hover:text-white">
                    ← Back to Admin Sign In
                </button>
            </div>
        </div>
    </div>

    <!-- ORDER COMPLETED POPUP FOR CUSTOMER -->
    <?php if ($isLoggedIn && !$isAdmin && count($unseenCompletedOrders) > 0):
        $latestCompleted = $unseenCompletedOrders[0];
    ?>
    <div id="orderCompletedModal" class="fixed inset-0 z-50 bg-black/75 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-md w-full rounded-3xl p-6 border border-emerald-500/40 text-center space-y-4">
            <div class="w-14 h-14 rounded-2xl bg-emerald-500/15 border border-emerald-500/30 text-emerald-400 flex items-center justify-center mx-auto text-2xl">
                <i class="fa-solid fa-circle-check"></i>
            </div>
            <h3 class="text-xl font-bold text-white">Order Completed!</h3>
            <p class="text-xs sm:text-sm text-gray-300">
                Your order <span class="font-mono text-emerald-300 font-bold">#<?= $latestCompleted['id'] ?></span>
                (<span class="text-pink-300 font-semibold"><?= htmlspecialchars($latestCompleted['service_title']) ?></span>) has been marked as <strong>Completed</strong>!
            </p>
            <button type="button" onclick="ackCompletedPopup()" class="w-full py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold">
                Got It
            </button>
        </div>
    </div>
    <?php endif; ?>

    <!-- CENTER OFFER POPUP -->
    <?php if ($popup && !$isAdmin): ?>
    <div id="promoBackdrop" class="fixed inset-0 z-50 hidden bg-black/65 backdrop-blur-sm flex items-center justify-center p-4 transition-opacity duration-300 opacity-0">
        <div id="promoPopup" class="max-w-md w-full glass-card rounded-3xl overflow-hidden border border-pink-500/40 shadow-2xl relative transform scale-95 transition-all duration-300">
            <button type="button" onclick="dismissPromo()" class="absolute top-3 right-3 z-10 w-8 h-8 rounded-full bg-black/75 text-white flex items-center justify-center hover:bg-pink-600 text-xs">
                <i class="fa-solid fa-xmark"></i>
            </button>
            <?php if (!empty($popup['image_path'])): ?>
                <img src="uploads/popups/<?= htmlspecialchars($popup['image_path']) ?>" alt="<?= htmlspecialchars($popup['title']) ?>" class="w-full h-44 object-cover">
            <?php endif; ?>
            <div class="p-5 sm:p-6 space-y-2">
                <span class="inline-block px-3 py-0.5 rounded-full text-[11px] font-bold bg-pink-600 text-white"><?= htmlspecialchars($popup['discount_badge']) ?></span>
                <h3 class="text-xl font-bold text-white"><?= htmlspecialchars($popup['title']) ?></h3>
                <p class="text-xs sm:text-sm text-gray-300 leading-relaxed"><?= htmlspecialchars($popup['description']) ?></p>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script>
        const IS_LOGGED_IN = <?= $isLoggedIn ? 'true' : 'false' ?>;
        const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
        const RATE_4_PASS = <?= floatval($rates['pass_4_rate']) ?>;
        const RATE_6_PASS = <?= floatval($rates['pass_6_rate']) ?>;
        const MIN_CHARGE  = <?= floatval($rates['min_charge']) ?>;
        const SERVER_FLASH = <?= json_encode($flashMessage) ?>;
        const SERVER_FLASH_TYPE = <?= json_encode($flashType) ?>;

        let currentUnit = 'feet';
        let currentQuoteTotal = 1200;
        let currentQuoteSummary = '';
        let promoTimer = null;
        let resetTimerInterval = null;

        function openSystemResetModal() {
            const modal = document.getElementById('systemResetModal');
            const okBtn = document.getElementById('confirmResetOkBtn');
            const placeholder = document.getElementById('resetOkPlaceholder');
            const countdownEl = document.getElementById('resetCountdownText');
            if (!modal || !okBtn || !placeholder || !countdownEl) return;

            if (resetTimerInterval) clearInterval(resetTimerInterval);
            let secondsLeft = 3;
            okBtn.classList.add('hidden');
            placeholder.classList.remove('hidden');
            placeholder.textContent = `Wait (${secondsLeft}s)`;
            countdownEl.textContent = `Please wait ${secondsLeft}s for OK button...`;
            modal.classList.remove('hidden');

            resetTimerInterval = setInterval(() => {
                secondsLeft--;
                if (secondsLeft > 0) {
                    placeholder.textContent = `Wait (${secondsLeft}s)`;
                    countdownEl.textContent = `Please wait ${secondsLeft}s for OK button...`;
                } else {
                    clearInterval(resetTimerInterval);
                    resetTimerInterval = null;
                    countdownEl.textContent = 'Click OK to confirm full records reset.';
                    placeholder.classList.add('hidden');
                    okBtn.classList.remove('hidden');
                }
            }, 1000);
        }

        function closeSystemResetModal() {
            if (resetTimerInterval) {
                clearInterval(resetTimerInterval);
                resetTimerInterval = null;
            }
            closeModal('systemResetModal');
        }

        function switchAdminResetView(showReset) {
            document.getElementById('adminLoginView')?.classList.toggle('hidden', showReset);
            document.getElementById('adminResetView')?.classList.toggle('hidden', !showReset);
        }

        function confirmDeleteService(id, title) {
            document.getElementById('deleteServiceIdInput').value = id;
            document.getElementById('deleteServiceNameLabel').textContent = `"${title}"`;
            document.getElementById('deleteServiceModal').classList.remove('hidden');
        }

        // Drag and Drop ordering for Admin Services
        (function initDragAndDropServices() {
            const grid = document.getElementById('sortableServicesGrid');
            if (!grid) return;

            let draggedCard = null;

            grid.addEventListener('dragstart', (e) => {
                const card = e.target.closest('.drag-item');
                if (!card) return;
                draggedCard = card;
                card.classList.add('opacity-50', 'border-pink-500');
            });

            grid.addEventListener('dragend', () => {
                if (draggedCard) {
                    draggedCard.classList.remove('opacity-50', 'border-pink-500');
                    draggedCard = null;
                }
            });

            grid.addEventListener('dragover', (e) => {
                e.preventDefault();
                const targetCard = e.target.closest('.drag-item');
                if (!draggedCard || !targetCard || draggedCard === targetCard) return;

                const rect = targetCard.getBoundingClientRect();
                const after = (e.clientY > rect.top + rect.height / 2) || (e.clientX > rect.left + rect.width / 2);
                if (after) {
                    grid.insertBefore(draggedCard, targetCard.nextSibling);
                } else {
                    grid.insertBefore(draggedCard, targetCard);
                }
            });
        })();

        async function saveDragOrder() {
            const grid = document.getElementById('sortableServicesGrid');
            if (!grid) return;
            const ids = Array.from(grid.querySelectorAll('.drag-item')).map(el => el.dataset.serviceId);
            const fd = new FormData();
            fd.append('ajax_action', 'save_service_order');
            fd.append('ordered_ids', JSON.stringify(ids));

            const res = await fetch('index.php', { method: 'POST', body: fd });
            const data = await res.json();
            showToast(data.message, data.status === 'success' ? 'success' : 'error');
        }

        function togglePasswordVisibility(inputId, btn) {
            const input = document.getElementById(inputId);
            if (!input) return;
            const icon = btn.querySelector('i');
            if (input.type === 'password') {
                input.type = 'text';
                if (icon) icon.className = 'fa-solid fa-eye-slash';
            } else {
                input.type = 'password';
                if (icon) icon.className = 'fa-solid fa-eye';
            }
        }

        function toggleNotifPanel() {
            const panel = document.getElementById('notifPanel');
            if (panel) panel.classList.toggle('hidden');
        }

        async function ackCompletedPopup() {
            const modal = document.getElementById('orderCompletedModal');
            if (modal) modal.remove();
            try {
                const fd = new FormData();
                fd.append('ajax_action', 'ack_completed_orders');
                await fetch('index.php', { method: 'POST', body: fd });
            } catch (e) {}
        }

        async function deleteMyOrder(orderId) {
            const fd = new FormData();
            fd.append('ajax_action', 'delete_my_order');
            fd.append('order_id', orderId);
            const res = await fetch('index.php', { method: 'POST', body: fd });
            const data = await res.json();
            showToast(data.message, data.status === 'success' ? 'success' : 'error');
            if (data.status === 'success') {
                const row = document.getElementById('myOrderRow-' + orderId);
                if (row) row.remove();
            }
        }

        function applyAdminOrderFilters() {
            const custVal = (document.getElementById('filterCustomer')?.value || 'all').toLowerCase();
            const catVal  = (document.getElementById('filterCategory')?.value || 'all').toLowerCase();
            const stVal   = (document.getElementById('filterStatus')?.value || 'all').toLowerCase();
            const qVal    = (document.getElementById('filterSearch')?.value || '').trim().toLowerCase();

            const rows = document.querySelectorAll('.admin-order-row');
            let visibleCount = 0;

            rows.forEach(row => {
                const rCust = (row.dataset.customer || '').toLowerCase();
                const rCat  = (row.dataset.category || '').toLowerCase();
                const rSt   = (row.dataset.status || '').toLowerCase();
                const rSrch = (row.dataset.search || '').toLowerCase();

                const matchCust = (custVal === 'all') || rCust.includes(custVal);
                const matchCat  = (catVal === 'all') || rCat.includes(catVal);
                const matchSt   = (stVal === 'all') || (rSt === stVal);
                const matchQ    = !qVal || rSrch.includes(qVal);

                const show = matchCust && matchCat && matchSt && matchQ;
                row.style.display = show ? '' : 'none';
                if (show) visibleCount++;
            });

            const counter = document.getElementById('filteredOrderCount');
            if (counter) counter.textContent = `Showing ${visibleCount} order(s)`;
        }

        function resetAdminOrderFilters() {
            if (document.getElementById('filterCustomer')) document.getElementById('filterCustomer').value = 'all';
            if (document.getElementById('filterCategory')) document.getElementById('filterCategory').value = 'all';
            if (document.getElementById('filterStatus')) document.getElementById('filterStatus').value = 'all';
            if (document.getElementById('filterSearch')) document.getElementById('filterSearch').value = '';
            applyAdminOrderFilters();
        }

        function syncThemeIcon() {
            const isLight = document.documentElement.classList.contains('light');
            const icon = document.getElementById('themeIcon');
            if (icon) {
                icon.className = isLight ? 'fa-solid fa-moon text-sm text-indigo-600' : 'fa-solid fa-sun text-sm text-amber-300';
            }
        }

        function toggleTheme() {
            const html = document.documentElement;
            const goingLight = !html.classList.contains('light');
            if (goingLight) {
                html.classList.remove('dark');
                html.classList.add('light');
                localStorage.setItem('primepixel_theme', 'light');
            } else {
                html.classList.remove('light');
                html.classList.add('dark');
                localStorage.setItem('primepixel_theme', 'dark');
            }
            syncThemeIcon();
        }

        function showToast(message, type = 'info', duration = 3500) {
            const container = document.getElementById('toastContainer');
            const toast = document.createElement('div');
            const styles = {
                success: { border: 'border-emerald-500/40', icon: 'fa-circle-check text-emerald-400', bar: 'bg-emerald-500' },
                error:   { border: 'border-rose-500/50',    icon: 'fa-circle-exclamation text-rose-400', bar: 'bg-rose-500' },
                info:    { border: 'border-pink-500/40',    icon: 'fa-sparkles text-pink-400', bar: 'bg-gradient-to-r from-pink-500 to-purple-500' }
            };
            const st = styles[type] || styles.info;

            toast.className = `pointer-events-auto relative overflow-hidden glass-card ${st.border} rounded-2xl p-3.5 shadow-2xl border transition-all duration-300 opacity-0 translate-y-2`;
            toast.innerHTML = `
                <div class="flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5 text-xs sm:text-sm text-white font-medium">
                        <i class="fa-solid ${st.icon} text-base shrink-0"></i>
                        <span>${message}</span>
                    </div>
                    <button type="button" class="text-gray-400 hover:text-white text-xs shrink-0"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="h-0.5 ${st.bar} toast-bar mt-2.5 rounded-full"></div>
            `;

            const removeToast = () => {
                toast.classList.add('opacity-0', 'translate-y-2');
                setTimeout(() => toast.remove(), 300);
            };
            toast.querySelector('button').addEventListener('click', removeToast);
            container.appendChild(toast);
            requestAnimationFrame(() => toast.classList.remove('opacity-0', 'translate-y-2'));
            setTimeout(removeToast, duration);
        }

        function triggerPromoPopup() {
            if (document.getElementById('orderCompletedModal')) return;
            const backdrop = document.getElementById('promoBackdrop');
            const card = document.getElementById('promoPopup');
            if (!backdrop || !card) return;

            if (promoTimer) clearTimeout(promoTimer);
            backdrop.classList.remove('hidden');
            requestAnimationFrame(() => {
                backdrop.classList.remove('opacity-0');
                card.classList.remove('scale-95');
                card.classList.add('scale-100');
            });

            promoTimer = setTimeout(dismissPromo, 5500);
        }

        function initPromoOnLoad() {
            const backdrop = document.getElementById('promoBackdrop');
            if (!backdrop) return;

            const justLoggedIn = sessionStorage.getItem('primepixel_show_promo_on_login') === '1';
            const alreadySeenVisit = sessionStorage.getItem('primepixel_promo_shown') === '1';

            if (justLoggedIn) {
                sessionStorage.removeItem('primepixel_show_promo_on_login');
                sessionStorage.setItem('primepixel_promo_shown', '1');
                setTimeout(triggerPromoPopup, 650);
                return;
            }

            if (!alreadySeenVisit) {
                sessionStorage.setItem('primepixel_promo_shown', '1');
                triggerPromoPopup();
            } else {
                backdrop.remove();
            }
        }

        function dismissPromo() {
            if (promoTimer) clearTimeout(promoTimer);
            const backdrop = document.getElementById('promoBackdrop');
            const card = document.getElementById('promoPopup');
            if (!backdrop) return;
            backdrop.classList.add('opacity-0');
            if (card) {
                card.classList.remove('scale-100');
                card.classList.add('scale-95');
            }
            setTimeout(() => {
                if (backdrop) backdrop.classList.add('hidden');
            }, 300);
        }

        function toggleMobileMenu() {
            document.getElementById('mobileMenu').classList.toggle('hidden');
        }

        function setUnit(unit) {
            currentUnit = unit;
            document.querySelectorAll('.unitLabel').forEach(el => el.textContent = unit === 'feet' ? 'ft' : 'in');
            const fBtn = document.getElementById('unitFeetBtn');
            const iBtn = document.getElementById('unitInchBtn');
            if (unit === 'feet') {
                fBtn.className = "py-2.5 px-4 rounded-xl font-semibold text-xs sm:text-sm bg-pink-600 text-white border border-pink-400 transition";
                iBtn.className = "py-2.5 px-4 rounded-xl font-semibold text-xs sm:text-sm bg-white/5 text-gray-300 border border-white/10 hover:bg-white/10 transition";
            } else {
                iBtn.className = "py-2.5 px-4 rounded-xl font-semibold text-xs sm:text-sm bg-pink-600 text-white border border-pink-400 transition";
                fBtn.className = "py-2.5 px-4 rounded-xl font-semibold text-xs sm:text-sm bg-white/5 text-gray-300 border border-white/10 hover:bg-white/10 transition";
            }
            calculatePrintQuote();
        }

        function calculatePrintQuote() {
            const wEl = document.getElementById('printWidth');
            if (!wEl) return;
            const w = parseFloat(wEl.value) || 0;
            const h = parseFloat(document.getElementById('printHeight').value) || 0;
            const qty = parseInt(document.getElementById('printQty').value) || 1;
            const passType = document.querySelector('input[name="printPass"]:checked').value;

            const sqFt = (currentUnit === 'feet') ? (w * h) : ((w * h) / 144);
            const rate = (passType === '4pass') ? RATE_4_PASS : RATE_6_PASS;
            const qualityLabel = (passType === '4pass') ? '4-Pass (Normal Quality)' : '6-Pass (High Quality)';

            const rawTotal = sqFt * rate * qty;
            currentQuoteTotal = (rawTotal > 0 && rawTotal < MIN_CHARGE) ? MIN_CHARGE : rawTotal;

            const unitShort = currentUnit === 'feet' ? 'ft' : 'in';
            document.getElementById('quoteDimText').textContent = `${w} ${unitShort} × ${h} ${unitShort}`;
            document.getElementById('quoteAreaText').textContent = `${sqFt.toFixed(2)} sq.ft`;
            document.getElementById('quoteQualityText').textContent = qualityLabel;
            document.getElementById('quoteQtyText').textContent = qty;
            document.getElementById('quoteTotalPrice').textContent = currentQuoteTotal.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});

            currentQuoteSummary = `Size: ${w}${unitShort} x ${h}${unitShort} (${sqFt.toFixed(2)} sq.ft) | Quality: ${qualityLabel} | Qty: ${qty}`;
        }

        function handleOrderClick(type, title, price, defaultDetails) {
            if (!IS_LOGGED_IN) {
                showToast('Please sign in or create an account to place an order.', 'info');
                openAuthModal('login');
                return;
            }
            openOrderModal(type, title, price, defaultDetails);
        }

        function orderDigitalPrint() {
            calculatePrintQuote();
            handleOrderClick('digital_printing', 'Digital Printing Order', currentQuoteTotal.toFixed(2), currentQuoteSummary);
        }

        function openOrderModal(type, title, price, defaultDetails) {
            document.getElementById('modalOrderType').value = type;
            document.getElementById('modalServiceTitle').value = title;
            document.getElementById('modalEstimatedPrice').value = price;
            document.getElementById('modalDisplayTitle').textContent = title;
            document.getElementById('modalDisplayPrice').textContent = 'LKR ' + parseFloat(price).toLocaleString();
            document.getElementById('modalDetails').value = defaultDetails;
            document.getElementById('orderModal').classList.remove('hidden');
        }

        function setAuthTab(mode) {
            const isLogin = mode === 'login';
            document.getElementById('authAction').value = mode;
            document.getElementById('authTitle').textContent = isLogin ? 'Sign In to Your Account' : 'Create Customer Account';
            document.getElementById('authSubmitBtn').textContent = isLogin ? 'Sign In' : 'Create Account';

            document.getElementById('emailField').classList.toggle('hidden', isLogin);
            document.getElementById('phoneField').classList.toggle('hidden', isLogin);
            document.getElementById('authEmail').required = !isLogin;

            const loginTab = document.getElementById('tabLoginBtn');
            const regTab = document.getElementById('tabRegisterBtn');
            if (isLogin) {
                loginTab.className = 'py-2 rounded-xl text-xs font-bold transition bg-pink-600 text-white';
                regTab.className = 'py-2 rounded-xl text-xs font-bold transition text-gray-400 hover:text-white';
            } else {
                regTab.className = 'py-2 rounded-xl text-xs font-bold transition bg-pink-600 text-white';
                loginTab.className = 'py-2 rounded-xl text-xs font-bold transition text-gray-400 hover:text-white';
            }
        }

        function openAuthModal(mode = 'login') {
            setAuthTab(mode);
            document.getElementById('authModal').classList.remove('hidden');
        }

        function openLogoutModal() {
            document.getElementById('logoutModal').classList.remove('hidden');
        }

        function openAdminLoginModal() {
            switchAdminResetView(false);
            document.getElementById('adminLoginModal').classList.remove('hidden');
        }

        function closeModal(id) {
            document.getElementById(id).classList.add('hidden');
        }

        function filterServices(cat, btn) {
            document.querySelectorAll('.filter-btn').forEach(b => {
                b.classList.remove('bg-pink-600', 'text-white');
                b.classList.add('bg-white/5', 'text-gray-300');
            });
            btn.classList.remove('bg-white/5', 'text-gray-300');
            btn.classList.add('bg-pink-600', 'text-white');
            document.querySelectorAll('.service-card').forEach(card => {
                card.style.display = (cat === 'all' || card.dataset.category === cat) ? 'flex' : 'none';
            });
        }

        document.getElementById('authForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const res = await fetch('index.php', { method: 'POST', body: new FormData(e.target) });
            const data = await res.json();
            showToast(data.message, data.status === 'success' ? 'success' : 'error');
            if (data.status === 'success') {
                if (data.show_promo) {
                    sessionStorage.setItem('primepixel_show_promo_on_login', '1');
                }
                setTimeout(() => location.reload(), 800);
            }
        });

        const userPassForm = document.getElementById('userChangePassForm');
        if (userPassForm) {
            userPassForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const res = await fetch('index.php', { method: 'POST', body: new FormData(e.target) });
                const data = await res.json();
                showToast(data.message, data.status === 'success' ? 'success' : 'error');
                if (data.status === 'success') userPassForm.reset();
            });
        }

        document.getElementById('adminLoginForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const res = await fetch('index.php', { method: 'POST', body: new FormData(e.target) });
            const data = await res.json();
            showToast(data.message, data.status === 'success' ? 'success' : 'error');
            if (data.status === 'success') setTimeout(() => location.reload(), 800);
        });

        document.getElementById('adminResetForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const res = await fetch('index.php', { method: 'POST', body: new FormData(e.target) });
            const data = await res.json();
            showToast(data.message, data.status === 'success' ? 'success' : 'error');
            if (data.status === 'success') {
                e.target.reset();
                switchAdminResetView(false);
            }
        });

        const passForm = document.getElementById('changeAdminPassForm');
        if (passForm) {
            passForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const res = await fetch('index.php', { method: 'POST', body: new FormData(e.target) });
                const data = await res.json();
                showToast(data.message, data.status === 'success' ? 'success' : 'error');
                if (data.status === 'success') passForm.reset();
            });
        }

        const specialMsgForm = document.getElementById('specialMessageForm');
        if (specialMsgForm) {
            specialMsgForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const res = await fetch('index.php', { method: 'POST', body: new FormData(e.target) });
                const data = await res.json();
                showToast(data.message, data.status === 'success' ? 'success' : 'error');
                if (data.status === 'success') {
                    specialMsgForm.querySelector('textarea[name="message"]').value = '';
                }
            });
        }

        document.getElementById('orderForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const res = await fetch('index.php', { method: 'POST', body: new FormData(e.target) });
            const data = await res.json();
            if (data.status === 'auth_required') {
                closeModal('orderModal');
                showToast(data.message, 'info');
                openAuthModal('login');
                return;
            }
            if (data.status === 'success') {
                closeModal('orderModal');
                showToast(data.message, 'success', 4000);
                if (data.whatsapp_url) {
                    setTimeout(() => window.open(data.whatsapp_url, '_blank'), 800);
                }
                setTimeout(() => location.reload(), 1200);
            } else {
                showToast(data.message, 'error');
            }
        });

        syncThemeIcon();

        if (SERVER_FLASH) {
            showToast(SERVER_FLASH, SERVER_FLASH_TYPE);
        }

        if (!IS_ADMIN) {
            initPromoOnLoad();
            calculatePrintQuote();
        }
    </script>
</body>
</html>