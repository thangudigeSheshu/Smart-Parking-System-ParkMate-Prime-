<?php
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: SAMEORIGIN");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
mysqli_report(MYSQLI_REPORT_OFF);

if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
    http_response_code(204);
    exit;
}

function respond($payload, $status = 200) {
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

function badRequest($message) {
    respond(["error" => $message], 422);
}

function body() {
    static $data = null;
    if ($data !== null) {
        return $data;
    }
    $raw = file_get_contents("php://input");
    $decoded = json_decode($raw, true);
    $data = is_array($decoded) ? $decoded : $_POST;
    return $data;
}

function dataGet($key, $default = "") {
    $data = body();
    return $data[$key] ?? $default;
}

function requireFields($fields) {
    foreach ($fields as $field) {
        $value = dataGet($field, "");
        if ($value === "" || $value === null) {
            badRequest(ucwords(str_replace("_", " ", $field)) . " is required");
        }
    }
}

function db() {
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }
    $conn = new mysqli("localhost", "root", "", "parmate_prime");
    if ($conn->connect_error) {
        respond(["error" => "Database connection failed"], 500);
    }
    $conn->set_charset("utf8mb4");
    ensureSchema($conn);
    return $conn;
}

function tableHasColumn($conn, $table, $column) {
    $table = $conn->real_escape_string((string)$table);
    $column = $conn->real_escape_string((string)$column);
    $res = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && $res->num_rows > 0;
}

function ensureSchema($conn) {
    // Add expected exit + grace + source tracking for AI bookings
    if (!tableHasColumn($conn, "tickets", "expected_exit_at")) {
        $conn->query("ALTER TABLE tickets ADD COLUMN expected_exit_at DATETIME NULL");
    }
    if (!tableHasColumn($conn, "tickets", "grace_expires_at")) {
        $conn->query("ALTER TABLE tickets ADD COLUMN grace_expires_at DATETIME NULL");
    }
    if (!tableHasColumn($conn, "tickets", "booking_source")) {
        $conn->query("ALTER TABLE tickets ADD COLUMN booking_source VARCHAR(20) NOT NULL DEFAULT 'manual'");
    }
    if (!tableHasColumn($conn, "payment_transactions", "expected_exit_at")) {
        $conn->query("ALTER TABLE payment_transactions ADD COLUMN expected_exit_at DATETIME NULL");
    }
    if (!tableHasColumn($conn, "payment_transactions", "booking_source")) {
        $conn->query("ALTER TABLE payment_transactions ADD COLUMN booking_source VARCHAR(20) NOT NULL DEFAULT 'manual'");
    }
}

function esc($value) {
    return db()->real_escape_string((string)$value);
}

function parseBool($value) {
    if (is_bool($value)) {
        return $value;
    }
    return in_array(strtolower((string)$value), ["1", "true", "yes", "on"], true);
}

function getPrimeState($user) {
    $expires = $user["prime_expires_at"] ?? null;
    return (int)($user["prime_active"] ?? 0) === 1 && $expires && strtotime($expires) > time();
}

function loadUserRow($userId) {
    $userId = esc($userId);
    $res = db()->query("SELECT id, name, email, balance, prime_active, prime_expires_at FROM profiles WHERE id='$userId' LIMIT 1");
    if (!$res) {
        respond(["error" => "Unable to load user"], 500);
    }
    if ($res->num_rows === 0) {
        respond(["error" => "User not found"], 404);
    }
    return $res->fetch_assoc();
}

function buildSlotPayload($slot, $userId = null) {
    $status = $slot["status"];
    if ($userId && !empty($slot["ticket_user_id"]) && (int)$slot["ticket_user_id"] === (int)$userId && $status === "occupied") {
        $status = "yours";
    }
    return [
        "slot_id" => (int)$slot["slot_id"],
        "level_no" => (int)$slot["level_no"],
        "row_label" => $slot["row_label"],
        "slot_number" => (int)$slot["slot_number"],
        "zone" => $slot["zone"],
        "price" => (float)$slot["price"],
        "slot_type" => $slot["slot_type"],
        "status" => $status,
        "reserved_for_prime" => (int)$slot["reserved_for_prime"] === 1,
        "ticket_id" => isset($slot["ticket_id"]) ? (int)$slot["ticket_id"] : null,
        "ticket_user_id" => isset($slot["ticket_user_id"]) ? (int)$slot["ticket_user_id"] : null,
        "expected_exit_at" => $slot["expected_exit_at"] ?? null,
        "booking_source" => $slot["booking_source"] ?? null,
    ];
}

function loadSlots($level = null, $userId = null) {
    $where = [];
    if ($level !== null && $level !== "") {
        $level = (int)$level;
        $where[] = "ps.level_no = $level";
    }
    releaseExpiredAiTickets();
    $sql = "SELECT ps.*, t.id AS ticket_id, t.user_id AS ticket_user_id, t.expected_exit_at, t.booking_source
            FROM parking_slots ps
            LEFT JOIN tickets t ON t.slot = ps.slot_id AND t.status = 'active'";
    if ($where) {
        $sql .= " WHERE " . implode(" AND ", $where);
    }
    $sql .= " ORDER BY ps.slot_id";
    $res = db()->query($sql);
    if (!$res) {
        respond(["error" => "Unable to load parking slots"], 500);
    }
    $slots = [];
    while ($row = $res->fetch_assoc()) {
        $slots[] = buildSlotPayload($row, $userId);
    }
    return $slots;
}

function scoreSlot($slot, $prefs, $primeActive) {
    $vehicleType = strtolower((string)($prefs["vehicle_type"] ?? "car"));
    $vehicleSize = strtolower((string)($prefs["vehicle_size"] ?? "compact"));
    $duration = max(1, (int)($prefs["duration"] ?? 2));
    $needsLift = parseBool($prefs["needs_lift"] ?? false);
    $needsCorner = parseBool($prefs["needs_corner"] ?? false);
    $needsCovered = parseBool($prefs["needs_covered"] ?? false);
    $needsDisabled = parseBool($prefs["needs_disabled"] ?? false);

    $rowIndex = ord($slot["row_label"]) - 65;
    $colIndex = (int)$slot["slot_number"] - 1;
    $maxCols = 25;
    $distance = abs($rowIndex) + abs($colIndex);

    $score = 100;
    $score -= $distance * 1.7;
    $score += max(0, 35 - ((float)$slot["price"] * 1.2));

    if ($vehicleType === "ev") {
        $score += $slot["slot_type"] === "EV" ? 55 : -120;
    } elseif ($slot["slot_type"] === "EV") {
        $score -= 12;
    }

    if ($primeActive && $slot["slot_type"] === "Premium") {
        $score += 30;
    }
    if (!$primeActive && !empty($slot["reserved_for_prime"])) {
        $score -= 150;
    }

    if ($needsDisabled) {
        $score += max(0, 35 - ($rowIndex * 8));
    }
    if ($needsLift) {
        $score += $slot["slot_number"] >= 20 ? 18 : 0;
    }
    if ($needsCorner) {
        $score += ($slot["slot_number"] == 1 || $slot["slot_number"] == $maxCols) ? 22 : -5;
    }
    if ($needsCovered) {
        $score += in_array($slot["level_no"], [1, 2], true) ? 16 : -8;
    }
    if ($vehicleSize === "large" || $vehicleType === "suv") {
        $score += ($slot["slot_number"] == 1 || $slot["slot_number"] == $maxCols) ? 14 : 0;
    }
    if ($duration >= 8) {
        $score += in_array($slot["level_no"], [1, 2], true) ? 8 : 0;
    }

    return round($score, 1);
}

function generateToken($vehicle, $slotId) {
    $seed = strtoupper(preg_replace("/[^A-Z0-9]/", "", $vehicle)) . $slotId . time();
    return "PM" . substr(strtoupper(hash("crc32b", $seed . uniqid("", true))), 0, 8);
}

function vehicleMultiplier($vehicleType) {
    $vehicleType = strtolower((string)$vehicleType);
    if ($vehicleType === "bike") return 0.5;
    if ($vehicleType === "suv") return 1.2;
    return 1.0;
}

function calculateBookingAmount($slot, $duration, $vehicleType, $primeActive) {
    $baseRate = (float)$slot["price"];
    if ($primeActive) {
        $baseRate = $slot["slot_type"] === "EV" ? max(24, round($baseRate * 0.9)) : max(12, round($baseRate * 0.85));
    }
    return round($baseRate * max(1, (int)$duration) * vehicleMultiplier($vehicleType), 2);
}

function normalizeBookingSource($source) {
    return strtolower((string)$source) === "ai" ? "ai" : "manual";
}

function normalizeExpectedExitAt($value, $duration) {
    if (!$value) {
        return date("Y-m-d H:i:s", strtotime("+" . max(1, (int)$duration) . " hour"));
    }
    $ts = strtotime((string)$value);
    if (!$ts) {
        badRequest("Expected leaving time is invalid");
    }
    return date("Y-m-d H:i:s", $ts);
}

function releaseExpiredAiTickets() {
    $conn = db();
    $sql = "SELECT id, slot FROM tickets
            WHERE status='active'
              AND booking_source='ai'
              AND grace_expires_at IS NOT NULL
              AND grace_expires_at <= NOW()";
    $res = $conn->query($sql);
    if (!$res) {
        return;
    }
    while ($row = $res->fetch_assoc()) {
        $ticketId = (int)$row["id"];
        $slotId = (int)$row["slot"];
        $conn->query("UPDATE tickets SET status='completed', completed_at=NOW() WHERE id=$ticketId");
        $conn->query("UPDATE parking_slots SET status=CASE WHEN reserved_for_prime=1 THEN 'reserved' ELSE 'free' END WHERE slot_id=$slotId");
    }
}

function finalizeBooking($conn, $userId, $slotId, $vehicleNumber, $duration, $vehicleType, $paymentTransactionId = null, $expectedExitAt = null, $bookingSource = "manual") {
    $userId = (int)$userId;
    $slotId = (int)$slotId;
    $duration = max(1, (int)$duration);
    $vehicleNumber = strtoupper(trim((string)$vehicleNumber));
    $vehicleType = trim((string)$vehicleType);
    $bookingSource = normalizeBookingSource($bookingSource);
    $expectedExitAt = normalizeExpectedExitAt($expectedExitAt, $duration);
    $graceExpiresAt = date("Y-m-d H:i:s", strtotime($expectedExitAt . " +1 hour"));

    $conn->begin_transaction();

    $userRes = $conn->query("SELECT id, balance, prime_active, prime_expires_at FROM profiles WHERE id=$userId LIMIT 1 FOR UPDATE");
    if (!$userRes || $userRes->num_rows === 0) {
        $conn->rollback();
        respond(["error" => "User not found"], 404);
    }
    $user = $userRes->fetch_assoc();
    $primeActive = getPrimeState($user);

    $activeRes = $conn->query("SELECT id FROM tickets WHERE user_id=$userId AND status='active' LIMIT 1 FOR UPDATE");
    if ($activeRes && $activeRes->num_rows > 0) {
        $conn->rollback();
        respond(["error" => "You already have an active booking"], 409);
    }

    $slotRes = $conn->query("SELECT * FROM parking_slots WHERE slot_id=$slotId LIMIT 1 FOR UPDATE");
    if (!$slotRes || $slotRes->num_rows === 0) {
        $conn->rollback();
        respond(["error" => "Selected slot not found"], 404);
    }
    $slot = $slotRes->fetch_assoc();

    if ($slot["status"] === "occupied") {
        $conn->rollback();
        respond(["error" => "Slot is already occupied"], 409);
    }
    if ($slot["status"] === "reserved" && !$primeActive) {
        $conn->rollback();
        respond(["error" => "This reserved slot is available only for Prime users"], 409);
    }
    if ($vehicleType === "ev" && $slot["slot_type"] !== "EV") {
        $conn->rollback();
        respond(["error" => "EV vehicles must use an EV slot"], 409);
    }

    $token = generateToken($vehicleNumber, $slotId);
    $amount = calculateBookingAmount($slot, $duration, $vehicleType, $primeActive);
    $ticketSql = sprintf(
        "INSERT INTO tickets (user_id, slot, veh, token, amount, status, expected_exit_at, grace_expires_at, booking_source) VALUES (%d, '%s', '%s', '%s', %s, 'active', '%s', '%s', '%s')",
        $userId,
        esc($slotId),
        esc($vehicleNumber),
        esc($token),
        $amount,
        esc($expectedExitAt),
        esc($graceExpiresAt),
        esc($bookingSource)
    );

    if (!$conn->query($ticketSql)) {
        $conn->rollback();
        respond(["error" => "Unable to create booking"], 500);
    }

    $ticketId = (int)$conn->insert_id;

    if (!$conn->query("UPDATE parking_slots SET status='occupied' WHERE slot_id=$slotId")) {
        $conn->rollback();
        respond(["error" => "Unable to reserve slot"], 500);
    }

    if ($paymentTransactionId) {
        $paymentTransactionId = (int)$paymentTransactionId;
        $conn->query("UPDATE payment_transactions SET ticket_id=$ticketId, status='paid', verified_at=NOW() WHERE id=$paymentTransactionId");
    }

    $ticketRes = $conn->query("SELECT * FROM tickets WHERE id=$ticketId LIMIT 1");
    $ticket = $ticketRes ? $ticketRes->fetch_assoc() : null;
    $conn->commit();
    $slot["status"] = "occupied";

    return [
        "ticket" => $ticket,
        "slot" => buildSlotPayload($slot),
        "duration" => $duration,
        "amount" => $amount,
    ];
}

function baseUrl() {
    $forwardedProto = trim((string)($_SERVER["HTTP_X_FORWARDED_PROTO"] ?? ""));
    $httpsOn = !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off";
    $scheme = ($httpsOn || strcasecmp($forwardedProto, "https") === 0) ? "https" : "http";
    $host = $_SERVER["HTTP_X_FORWARDED_HOST"] ?? ($_SERVER["HTTP_HOST"] ?? "localhost");
    $basePath = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"] ?? "/capstone/api.php")), "/");
    return $scheme . "://" . $host . $basePath;
}

function shareBaseUrl() {
    $configured = trim((string)envValue("SITE_URL", ""));
    if ($configured !== "") {
        $parsed = parse_url($configured);
        $path = trim((string)($parsed["path"] ?? ""));
        if ($path === "" || $path === "/") {
            return rtrim($configured, "/") . rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"] ?? "/capstone/api.php")), "/");
        }
        return rtrim($configured, "/");
    }
    return rtrim(baseUrl(), "/");
}

function buildQrUrl($ticket) {
    $qrText = "TOKEN:" . ($ticket["token"] ?? "--") . "|VEH:" . ($ticket["veh"] ?? "--") . "|SLOT:" . ($ticket["slot"] ?? "--");
    return "https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=" . rawurlencode($qrText);
}

function buildViewTicketUrl($ticket) {
    return shareBaseUrl() . "/TICKET.html?token=" . rawurlencode($ticket["token"] ?? "");
}

function createTicketPdf($user, $ticket, $payment) {
    $dir = __DIR__ . DIRECTORY_SEPARATOR . "api" . DIRECTORY_SEPARATOR . "generated";
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $token = preg_replace("/[^A-Z0-9]/", "", strtoupper($ticket["token"] ?? "TICKET"));
    $path = $dir . DIRECTORY_SEPARATOR . "ticket_" . $token . ".pdf";
    $lines = [
        "ParkMate Prime Ticket",
        "User: " . ($user["name"] ?? "User"),
        "Email: " . ($user["email"] ?? ""),
        "Token: " . ($ticket["token"] ?? "--"),
        "Vehicle: " . ($ticket["veh"] ?? "--"),
        "Slot: " . ($ticket["slot"] ?? "--"),
        "Amount Paid: INR " . number_format((float)($payment["amount"] ?? 0), 2),
        "Status: VERIFIED & ACTIVE",
    ];
    $content = "BT\n/F1 18 Tf 40 780 Td (ParkMate Prime Ticket) Tj ET\n";
    $y = 750;
    foreach ($lines as $line) {
        $safe = str_replace(["\\", "(", ")"], ["\\\\", "\\(", "\\)"], $line);
        $content .= "BT /F1 12 Tf 40 $y Td ($safe) Tj ET\n";
        $y -= 24;
    }
    $len = strlen($content);
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    $offsets[] = strlen($pdf);
    $pdf .= "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n";
    $offsets[] = strlen($pdf);
    $pdf .= "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n";
    $offsets[] = strlen($pdf);
    $pdf .= "3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >> endobj\n";
    $offsets[] = strlen($pdf);
    $pdf .= "4 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n";
    $offsets[] = strlen($pdf);
    $pdf .= "5 0 obj << /Length $len >> stream\n$content\nendstream endobj\n";
    $xref = strlen($pdf);
    $pdf .= "xref\n0 6\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    $pdf .= "trailer << /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    file_put_contents($path, $pdf);
    return $path;
}

function loadEnvValues() {
    static $vars = null;
    if (is_array($vars)) {
        return $vars;
    }
    $vars = [];
    $envPath = __DIR__ . DIRECTORY_SEPARATOR . ".env";
    if (!is_file($envPath)) {
        return $vars;
    }
    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return $vars;
    }
    foreach ($lines as $line) {
        $line = trim((string)$line);
        if ($line === "" || $line[0] === "#") {
            continue;
        }
        $parts = explode("=", $line, 2);
        if (count($parts) !== 2) {
            continue;
        }
        $key = trim($parts[0]);
        $value = trim($parts[1]);
        if ($value !== "" && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
            $value = substr($value, 1, -1);
        }
        $vars[$key] = $value;
    }
    return $vars;
}

function envValue($key, $default = "") {
    $runtimeValue = getenv((string)$key);
    if ($runtimeValue !== false && $runtimeValue !== "") {
        return $runtimeValue;
    }
    $vars = loadEnvValues();
    return $vars[$key] ?? $default;
}

function normalizeChatContent($content) {
    if (is_string($content)) {
        return trim($content);
    }
    if (!is_array($content)) {
        return trim((string)$content);
    }
    $parts = [];
    foreach ($content as $part) {
        if (is_string($part)) {
            $parts[] = trim($part);
        } elseif (is_array($part) && isset($part["text"])) {
            $parts[] = trim((string)$part["text"]);
        }
    }
    return trim(implode("\n", array_filter($parts, fn($part) => $part !== "")));
}

function postJsonRequest($url, $headers, $payload) {
    $json = json_encode($payload);
    if ($json === false) {
        return ["status" => 0, "body" => "", "error" => "Unable to encode request"];
    }

    if (function_exists("curl_init")) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_TIMEOUT => 45,
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ["status" => $status, "body" => (string)$body, "error" => $error ?: ""];
    }

    $context = stream_context_create([
        "http" => [
            "method" => "POST",
            "header" => implode("\r\n", $headers),
            "content" => $json,
            "timeout" => 45,
            "ignore_errors" => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $headerLine) {
        if (preg_match('#HTTP/\S+\s+(\d{3})#', $headerLine, $matches)) {
            $status = (int)$matches[1];
            break;
        }
    }
    return ["status" => $status, "body" => (string)$body, "error" => $body === false ? "Request failed" : ""];
}

function extractOpenRouterReply($response) {
    $message = $response["choices"][0]["message"]["content"] ?? "";
    return normalizeChatContent($message);
}

$action = $_GET["action"] ?? dataGet("action", "");

if ($action === "parkmate_ai_chat") {
    $apiKey = trim((string)envValue("OPENROUTER_API_KEY", ""));
    if ($apiKey === "" || $apiKey === "enter_key_here") {
        respond(["error" => "Set OPENROUTER_API_KEY in .env before using ParkMate AI"], 500);
    }

    $messages = body()["messages"] ?? null;
    if (!is_array($messages)) {
        badRequest("Messages are required");
    }

    $system = trim((string)dataGet("system", ""));
    $cleanMessages = [];
    if ($system !== "") {
        $cleanMessages[] = ["role" => "system", "content" => $system];
    }
    foreach ($messages as $message) {
        if (!is_array($message)) {
            continue;
        }
        $role = strtolower((string)($message["role"] ?? "user"));
        if (!in_array($role, ["system", "user", "assistant"], true)) {
            $role = "user";
        }
        $content = normalizeChatContent($message["content"] ?? "");
        if ($content === "") {
            continue;
        }
        $cleanMessages[] = ["role" => $role, "content" => $content];
    }
    if (!$cleanMessages) {
        badRequest("At least one chat message is required");
    }

    $payload = [
        "model" => trim((string)dataGet("model", envValue("OPENROUTER_MODEL", "openai/gpt-4o-mini"))),
        "messages" => $cleanMessages,
        "temperature" => max(0, min(2, (float)dataGet("temperature", 0.2))),
        "max_tokens" => max(64, min(4000, (int)dataGet("max_tokens", 1000))),
    ];

    $endpoint = trim((string)envValue("OPENROUTER_API_URL", "https://openrouter.ai/api/v1/chat/completions"));
    $siteUrl = trim((string)envValue("SITE_URL", baseUrl()));
    $siteName = trim((string)envValue("SITE_NAME", "ParkMate AI"));

    $result = postJsonRequest($endpoint, [
        "Authorization: Bearer " . $apiKey,
        "Content-Type: application/json",
        "HTTP-Referer: " . $siteUrl,
        "X-Title: " . $siteName,
    ], $payload);

    if ($result["error"] !== "") {
        respond(["error" => "Unable to reach OpenRouter", "details" => $result["error"]], 502);
    }

    $decoded = json_decode($result["body"], true);
    if (!is_array($decoded)) {
        respond(["error" => "OpenRouter returned invalid JSON"], 502);
    }

    if (($result["status"] ?? 0) >= 400) {
        $errorMessage = $decoded["error"]["message"] ?? $decoded["message"] ?? "OpenRouter request failed";
        respond(["error" => $errorMessage], $result["status"]);
    }

    $reply = extractOpenRouterReply($decoded);
    if ($reply === "") {
        respond(["error" => "OpenRouter returned an empty reply"], 502);
    }

    respond([
        "content" => $reply,
        "id" => $decoded["id"] ?? null,
        "model" => $decoded["model"] ?? $payload["model"],
    ]);
}

if ($action === "signup") {
    requireFields(["name", "email", "password"]);
    $name = esc(trim((string)dataGet("name")));
    $email = esc(trim((string)dataGet("email")));
    $password = password_hash((string)dataGet("password"), PASSWORD_DEFAULT);

    $query = "INSERT INTO profiles (name, email, password) VALUES ('$name', '$email', '$password')";
    if (db()->query($query) === true) {
        respond(["status" => "success"]);
    }
    respond(["error" => "Email already exists"], 409);
}

if ($action === "login") {
    requireFields(["email", "password"]);
    $email = esc(trim((string)dataGet("email")));
    $password = (string)dataGet("password");

    $result = db()->query("SELECT * FROM profiles WHERE email='$email' LIMIT 1");
    if ($result && $result->num_rows > 0) {
        $user = $result->fetch_assoc();
        if (password_verify($password, $user["password"])) {
            respond(["status" => "success", "user_id" => (int)$user["id"]]);
        }
    }
    respond(["error" => "Invalid email or password"], 401);
}

if ($action === "get_user") {
    $userId = $_GET["id"] ?? "";
    if ($userId === "") {
        badRequest("User id is required");
    }
    $user = loadUserRow($userId);

    $ticketRes = db()->query("SELECT * FROM tickets WHERE user_id='" . esc($userId) . "' ORDER BY created_at DESC");
    if (!$ticketRes) {
        respond(["error" => "Unable to load tickets"], 500);
    }

    $activeTicket = null;
    $history = [];
    while ($row = $ticketRes->fetch_assoc()) {
        if ($row["status"] === "active" && $activeTicket === null) {
            $activeTicket = $row;
        } else {
            $history[] = $row;
        }
    }

    $payments = [];
    $payRes = db()->query("SELECT id, slot_id, ticket_id, amount, refunded_amount, status, provider_order_id, provider_payment_id, created_at, refunded_at FROM payment_transactions WHERE user_id='" . esc($userId) . "' ORDER BY created_at DESC LIMIT 10");
    if ($payRes) {
        while ($row = $payRes->fetch_assoc()) {
            $payments[] = $row;
        }
    }

    respond(["user" => $user, "activeTicket" => $activeTicket, "history" => $history, "payments" => $payments]);
}

if ($action === "update_wallet") {
    requireFields(["user_id", "amount"]);
    $userId = esc(dataGet("user_id"));
    $amount = (float)dataGet("amount");
    if (db()->query("UPDATE profiles SET balance = balance + $amount WHERE id='$userId'")) {
        respond(["status" => "success"]);
    }
    respond(["error" => "Wallet update failed"], 500);
}

if ($action === "activate_prime") {
    requireFields(["user_id"]);
    $userId = esc(dataGet("user_id"));
    $expires = date("Y-m-d H:i:s", strtotime("+1 month"));
    $query = "UPDATE profiles SET balance = balance - 1999, prime_active = 1, prime_expires_at = '$expires' WHERE id='$userId'";
    if (db()->query($query)) {
        $res = db()->query("SELECT balance FROM profiles WHERE id='$userId' LIMIT 1");
        $bal = $res ? (float)$res->fetch_assoc()["balance"] : 0;
        respond(["status" => "success", "newBalance" => $bal, "expiresAt" => $expires]);
    }
    respond(["error" => "Prime activation failed"], 500);
}

if ($action === "get_occupancy") {
    releaseExpiredAiTickets();
    $res = db()->query("SELECT slot_id FROM parking_slots WHERE status='occupied' ORDER BY slot_id");
    if (!$res) {
        respond(["error" => "Unable to load occupancy"], 500);
    }
    $slots = [];
    while ($row = $res->fetch_assoc()) {
        $slots[] = (int)$row["slot_id"];
    }
    respond(["activeSlots" => $slots]);
}

if ($action === "get_slots") {
    $level = $_GET["level"] ?? null;
    $userId = $_GET["user_id"] ?? null;
    $slots = loadSlots($level, $userId);
    $summary = [
        "total" => count($slots),
        "free" => count(array_filter($slots, fn($slot) => in_array($slot["status"], ["free", "yours"], true))),
        "occupied" => count(array_filter($slots, fn($slot) => $slot["status"] === "occupied")),
        "reserved" => count(array_filter($slots, fn($slot) => $slot["status"] === "reserved")),
        "ev" => count(array_filter($slots, fn($slot) => $slot["slot_type"] === "EV" && $slot["status"] === "free")),
    ];
    respond(["slots" => $slots, "summary" => $summary]);
}

if ($action === "get_slot") {
    $slotId = (int)($_GET["slot_id"] ?? 0);
    if ($slotId <= 0) {
        badRequest("Slot id is required");
    }
    $res = db()->query("SELECT ps.*, t.id AS ticket_id, t.user_id AS ticket_user_id
                        FROM parking_slots ps
                        LEFT JOIN tickets t ON t.slot = ps.slot_id AND t.status='active'
                        WHERE ps.slot_id = $slotId
                        LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        respond(["error" => "Slot not found"], 404);
    }
    respond(["slot" => buildSlotPayload($res->fetch_assoc(), $_GET["user_id"] ?? null)]);
}

if ($action === "get_share_config") {
    respond(["site_url" => shareBaseUrl()]);
}

if ($action === "get_ticket_by_token") {
    $token = esc($_GET["token"] ?? "");
    if ($token === "") {
        badRequest("Token is required");
    }
    $res = db()->query("SELECT t.*, p.name, p.email FROM tickets t LEFT JOIN profiles p ON p.id = t.user_id WHERE t.token='$token' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        respond(["error" => "Ticket not found"], 404);
    }
    $ticket = $res->fetch_assoc();
    respond(["ticket" => $ticket]);
}

if ($action === "recommend_slot") {
    requireFields(["user_id"]);
    $user = loadUserRow(dataGet("user_id"));
    $requestedLevel = (int)(dataGet("level") ?: ($_GET["level"] ?? 0));
    $slots = loadSlots($requestedLevel > 0 ? $requestedLevel : null, $user["id"]);
    $primeActive = getPrimeState($user);
    $recentSlots = [];
    $recentRes = db()->query("SELECT slot FROM tickets WHERE user_id=" . (int)$user["id"] . " ORDER BY created_at DESC LIMIT 6");
    if ($recentRes) {
        while ($recent = $recentRes->fetch_assoc()) {
            $recentSlots[] = (int)$recent["slot"];
        }
    }
    $eligible = [];

    foreach ($slots as $slot) {
        if (!in_array($slot["status"], ["free"], true)) {
            continue;
        }
        if (!$primeActive && $slot["reserved_for_prime"]) {
            continue;
        }
        $slot["score"] = scoreSlot($slot, body(), $primeActive);
        $recentIndex = array_search((int)$slot["slot_id"], $recentSlots, true);
        if ($recentIndex !== false) {
            $slot["score"] -= max(6, 18 - ($recentIndex * 2));
        }
        $eligible[] = $slot;
    }

    usort($eligible, fn($a, $b) => $b["score"] <=> $a["score"]);
    if (!$eligible) {
        respond(["error" => "No available slots match the request"], 404);
    }
    $topScore = (float)$eligible[0]["score"];
    $shortlist = array_values(array_filter($eligible, fn($slot) => (float)$slot["score"] >= $topScore - 3));
    $pickPool = array_slice($shortlist ?: $eligible, 0, min(3, count($shortlist ?: $eligible)));
    $seed = abs(crc32((string)$user["id"] . "|" . date("Y-m-d-H") . "|" . dataGet("vehicle_type", "car") . "|" . dataGet("duration", 2)));
    $picked = $pickPool[$seed % count($pickPool)];
    respond(["slot" => $picked, "alternatives" => array_slice($eligible, 0, 5)]);
}

if ($action === "create_payment_order") {
    requireFields(["user_id", "slot_id", "vehicle_number", "duration"]);

    $userId = (int)dataGet("user_id");
    $slotId = (int)dataGet("slot_id");
    $vehicleNumber = strtoupper(trim((string)dataGet("vehicle_number")));
    $duration = max(1, (int)dataGet("duration"));
    $vehicleType = trim((string)dataGet("vehicle_type", "car"));
    $user = loadUserRow($userId);
    $primeActive = getPrimeState($user);
    $bookingSource = normalizeBookingSource(dataGet("booking_source", "manual"));
    $expectedExitAt = normalizeExpectedExitAt(dataGet("expected_exit_at", null), $duration);

    $slotRes = db()->query("SELECT * FROM parking_slots WHERE slot_id=$slotId LIMIT 1");
    if (!$slotRes || $slotRes->num_rows === 0) {
        respond(["error" => "Selected slot not found"], 404);
    }
    $slot = $slotRes->fetch_assoc();
    if ($slot["status"] === "occupied") {
        respond(["error" => "Slot is already occupied"], 409);
    }
    if ($slot["status"] === "reserved" && !$primeActive) {
        respond(["error" => "This reserved slot is available only for Prime users"], 409);
    }

    $amount = calculateBookingAmount($slot, $duration, $vehicleType, $primeActive);
    $orderId = "ORD-" . strtoupper(substr(hash("crc32b", $userId . $slotId . microtime(true)), 0, 10));
    $notes = esc("Fake payment order for slot #$slotId");

    $sql = sprintf(
        "INSERT INTO payment_transactions (user_id, slot_id, provider, provider_order_id, amount, currency, vehicle_number, vehicle_type, duration_hours, status, notes, expires_at, expected_exit_at, booking_source) VALUES (%d, %d, 'fake', '%s', %s, 'INR', '%s', '%s', %d, 'created', '%s', DATE_ADD(NOW(), INTERVAL 15 MINUTE), '%s', '%s')",
        $userId,
        $slotId,
        esc($orderId),
        $amount,
        esc($vehicleNumber),
        esc($vehicleType),
        $duration,
        $notes,
        esc($expectedExitAt),
        esc($bookingSource)
    );

    if (!db()->query($sql)) {
        respond(["error" => "Unable to create payment order"], 500);
    }

    respond([
        "status" => "success",
        "payment_order" => [
            "id" => (int)db()->insert_id,
            "order_id" => $orderId,
            "amount" => $amount,
            "currency" => "INR",
            "status" => "created",
            "slot_id" => $slotId,
            "duration" => $duration,
        ],
    ]);
}


if ($action === "verify_payment") {
    requireFields(["payment_transaction_id", "user_id"]);

    $paymentId = (int)dataGet("payment_transaction_id");
    $userId = (int)dataGet("user_id");

    $payRes = db()->query(
        "SELECT * FROM payment_transactions 
         WHERE id=$paymentId AND user_id=$userId 
         LIMIT 1"
    );

    if (!$payRes || $payRes->num_rows === 0) {
        respond(["error" => "Payment order not found"], 404);
    }

    $payment = $payRes->fetch_assoc();

    if ($payment["status"] === "paid") {
        respond(["error" => "Payment is already verified"], 409);
    }

    if ($payment["status"] === "refunded") {
        respond(["error" => "This payment has already been refunded"], 409);
    }

    $booking = finalizeBooking(
        db(),
        $userId,
        $payment["slot_id"],
        $payment["vehicle_number"],
        $payment["duration_hours"],
        $payment["vehicle_type"],
        $paymentId,
        $payment["expected_exit_at"] ?? null,
        $payment["booking_source"] ?? "manual"
    );

    $paymentCode = strtoupper(substr(hash("crc32b", $paymentId . time()), 0, 10));

    db()->query(
        "UPDATE payment_transactions 
         SET provider_payment_id='PAY-$paymentCode' 
         WHERE id=$paymentId"
    );

    respond([
        "status" => "success",
        "payment" => [
            "id" => $paymentId,
            "status" => "paid",
            "amount" => (float)$payment["amount"]
        ],
        "ticket" => $booking["ticket"],
        "slot" => $booking["slot"]
    ]);
}


if ($action === "refund_payment") {
    requireFields(["payment_transaction_id", "user_id"]);
    $paymentId = (int)dataGet("payment_transaction_id");
    $userId = (int)dataGet("user_id");

    $conn = db();
    $conn->begin_transaction();
    $payRes = $conn->query("SELECT * FROM payment_transactions WHERE id=$paymentId AND user_id=$userId LIMIT 1 FOR UPDATE");
    if (!$payRes || $payRes->num_rows === 0) {
        $conn->rollback();
        respond(["error" => "Payment not found"], 404);
    }
    $payment = $payRes->fetch_assoc();
    if ($payment["status"] === "refunded") {
        $conn->rollback();
        respond(["error" => "Payment already refunded"], 409);
    }

    $refundAmount = (float)$payment["amount"];
    if (!$conn->query("UPDATE payment_transactions SET status='refunded', refunded_amount=$refundAmount, refunded_at=NOW(), provider_refund_id='RFND-$paymentId' WHERE id=$paymentId")) {
        $conn->rollback();
        respond(["error" => "Unable to mark refund"], 500);
    }

    if (!empty($payment["ticket_id"])) {
        $ticketId = (int)$payment["ticket_id"];
        $ticketRes = $conn->query("SELECT * FROM tickets WHERE id=$ticketId LIMIT 1 FOR UPDATE");
        if ($ticketRes && $ticketRes->num_rows > 0) {
            $ticket = $ticketRes->fetch_assoc();
            if ($ticket["status"] === "active") {
                $conn->query("UPDATE tickets SET status='completed', completed_at=NOW() WHERE id=$ticketId");
                $conn->query("UPDATE parking_slots SET status=CASE WHEN reserved_for_prime=1 THEN 'reserved' ELSE 'free' END WHERE slot_id=" . (int)$ticket["slot"]);
            }
        }
    }

    $conn->commit();
    respond(["status" => "success", "refunded_amount" => $refundAmount]);
}

if ($action === "payment_history") {
    $userId = (int)($_GET["user_id"] ?? dataGet("user_id"));
    if ($userId <= 0) {
        badRequest("User id is required");
    }
    $res = db()->query("SELECT pt.*, t.token FROM payment_transactions pt LEFT JOIN tickets t ON t.id = pt.ticket_id WHERE pt.user_id=$userId ORDER BY pt.created_at DESC");
    if (!$res) {
        respond(["error" => "Unable to load payment history"], 500);
    }
    $history = [];
    while ($row = $res->fetch_assoc()) {
        $history[] = [
            "id" => (int)$row["id"],
            "slot_id" => (int)$row["slot_id"],
            "ticket_id" => $row["ticket_id"] ? (int)$row["ticket_id"] : null,
            "token" => $row["token"] ?? null,
            "amount" => (float)$row["amount"],
            "refunded_amount" => (float)$row["refunded_amount"],
            "currency" => $row["currency"],
            "status" => $row["status"],
            "vehicle_number" => $row["vehicle_number"],
            "vehicle_type" => $row["vehicle_type"],
            "duration_hours" => (int)$row["duration_hours"],
            "order_id" => $row["provider_order_id"],
            "payment_id" => $row["provider_payment_id"],
            "refund_id" => $row["provider_refund_id"],
            "created_at" => $row["created_at"],
            "verified_at" => $row["verified_at"],
            "refunded_at" => $row["refunded_at"],
        ];
    }
    respond(["history" => $history]);
}


if ($action === "book_slot") {
    requireFields(["user_id", "slot_id", "vehicle_number", "duration"]);
    $booking = finalizeBooking(
        db(),
        (int)dataGet("user_id"),
        (int)dataGet("slot_id"),
        dataGet("vehicle_number"),
        (int)dataGet("duration"),
        dataGet("vehicle_type", "car"),
        null,
        dataGet("expected_exit_at", null),
        dataGet("booking_source", "manual")
    );

    respond(["status" => "success"] + $booking);
}

if ($action === "release_slot") {
    requireFields(["ticket_id"]);
    $ticketId = (int)dataGet("ticket_id");
    $conn = db();
    $conn->begin_transaction();

    $ticketRes = $conn->query("SELECT * FROM tickets WHERE id=$ticketId LIMIT 1 FOR UPDATE");
    if (!$ticketRes || $ticketRes->num_rows === 0) {
        $conn->rollback();
        respond(["error" => "Ticket not found"], 404);
    }
    $ticket = $ticketRes->fetch_assoc();

    if ($ticket["status"] !== "active") {
        $conn->rollback();
        respond(["error" => "Ticket is already closed"], 409);
    }

    $completedAt = date("Y-m-d H:i:s");
    $conn->query("UPDATE tickets SET status='completed', completed_at='$completedAt' WHERE id=$ticketId");
    $conn->query("UPDATE parking_slots SET status=CASE WHEN reserved_for_prime=1 THEN 'reserved' ELSE 'free' END WHERE slot_id=" . (int)$ticket["slot"]);
    $conn->commit();
    respond(["status" => "success"]);
}

if ($action === "exit_ticket") {
    requireFields(["user_id", "ticket_id", "amount", "cashback"]);
    $conn = db();
    $userId = (int)dataGet("user_id");
    $ticketId = (int)dataGet("ticket_id");
    $ticketToken = trim((string)dataGet("ticket_token", ""));
    $amount = (float)dataGet("amount");
    $cashback = (float)dataGet("cashback");
    $finalDeduction = max(0, $amount - $cashback);
    $completedAt = date("Y-m-d H:i:s");

    $conn->begin_transaction();
    $userRes = $conn->query("SELECT balance FROM profiles WHERE id=$userId LIMIT 1 FOR UPDATE");
    if (!$userRes || $userRes->num_rows === 0) {
        $conn->rollback();
        respond(["error" => "User not found"], 404);
    }
    $user = $userRes->fetch_assoc();
    $currentBalance = (float)$user["balance"];

    $ticket = null;
    if ($ticketId > 0) {
        $ticketRes = $conn->query("SELECT * FROM tickets WHERE id=$ticketId AND user_id=$userId LIMIT 1 FOR UPDATE");
        if ($ticketRes && $ticketRes->num_rows > 0) {
            $ticket = $ticketRes->fetch_assoc();
        }
    }

    if (!$ticket && $ticketToken !== "") {
        $safeToken = esc($ticketToken);
        $tokenRes = $conn->query("SELECT * FROM tickets WHERE token='$safeToken' AND user_id=$userId LIMIT 1 FOR UPDATE");
        if ($tokenRes && $tokenRes->num_rows > 0) {
            $ticket = $tokenRes->fetch_assoc();
            $ticketId = (int)$ticket["id"];
        }
    }

    if (!$ticket) {
        $fallbackRes = $conn->query("SELECT * FROM tickets WHERE user_id=$userId AND status='active' ORDER BY created_at DESC LIMIT 1 FOR UPDATE");
        if ($fallbackRes && $fallbackRes->num_rows > 0) {
            $ticket = $fallbackRes->fetch_assoc();
            $ticketId = (int)$ticket["id"];
        }
    }

    if (!$ticket) {
        $conn->rollback();
        respond(["error" => "No active ticket found for this user"], 409);
    }

    if ($ticket["status"] !== "active") {
        $conn->rollback();
        if (($ticket["status"] ?? "") === "completed") {
            respond([
                "status" => "success",
                "already_processed" => true,
                "new_balance" => $currentBalance,
                "amount_paid" => 0,
                "cashback" => $cashback
            ]);
        }
        respond(["error" => "Ticket is already closed"], 409);
    }

    if ($currentBalance < $finalDeduction) {
        $conn->rollback();
        respond(["error" => "Insufficient wallet balance"], 409);
    }

    if (!$conn->query("UPDATE profiles SET balance = balance - $finalDeduction WHERE id=$userId")) {
        $conn->rollback();
        respond(["error" => "Unable to update wallet"], 500);
    }
    if (!$conn->query("UPDATE tickets SET status='completed', amount=$amount, completed_at='$completedAt' WHERE id=$ticketId")) {
        $conn->rollback();
        respond(["error" => "Unable to close ticket"], 500);
    }
    if (!$conn->query("UPDATE parking_slots SET status=CASE WHEN reserved_for_prime=1 THEN 'reserved' ELSE 'free' END WHERE slot_id=" . (int)$ticket["slot"])) {
        $conn->rollback();
        respond(["error" => "Unable to release slot"], 500);
    }

    $balanceRes = $conn->query("SELECT balance FROM profiles WHERE id=$userId LIMIT 1");
    $newBalance = $balanceRes && $balanceRes->num_rows > 0
        ? (float)$balanceRes->fetch_assoc()["balance"]
        : max(0, $currentBalance - $finalDeduction);

    $conn->commit();
    respond([
        "status" => "success",
        "new_balance" => $newBalance,
        "amount_paid" => $finalDeduction,
        "cashback" => $cashback
    ]);
}

respond(["error" => "Invalid action"], 400);
