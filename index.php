<?php
/**
 * ============================================================================
 * e-Apel QR — Sistem Absensi Apel Digital Terpusat (Server Instansi)
 * Arsitektur: Single-File PHP 8+ & SQLite3 + Mobile-First Frontend
 * Fitur: Static Session QR Berlaku Sesuai Jam Aktif (24 Jam), Auto-Scheduler
 *        Task Scenarios, Geofencing GPS Wajib, Device-Lock (1 HP = 1x Absen/Sesi),
 *        QR Khusus Admin, Retensi Rekap Maks. 6 Bulan, PIN Admin, Export CSV & WA.
 * ============================================================================
 */

// Atur zona waktu default instansi (WIB - Asia/Jakarta)
date_default_timezone_set('Asia/Jakarta');

// Konfigurasi Keamanan Dasar Instansi (Silakan ubah sesuai kebutuhan instansi)
define('ADMIN_PIN_DEFAULT', '123456'); // PIN default Komandan/Admin
define('APP_SECRET_KEY', 'EAPEL-INSTANSI-SECRET-2026-CHANGE-ME');
define('DB_FILE', __DIR__ . '/eapel_instansi.sqlite');

// ============================================================================
// 1. INISIALISASI DATABASE SQLITE TERPUSAT
// ============================================================================
function getDatabase(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    try {
        $pdo = new PDO('sqlite:' . DB_FILE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Aktifkan WAL mode agar akses baca/tulis bersamaan berjalan lancar
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA synchronous = NORMAL;');

        // Tabel Pengaturan & Sesi Aktif (Single Row ID = 1)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS active_session (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                session_uid TEXT NOT NULL,
                name TEXT NOT NULL,
                session_date TEXT NOT NULL,
                location TEXT NOT NULL,
                start_time TEXT NOT NULL,
                late_time TEXT NOT NULL,
                end_time TEXT NOT NULL DEFAULT '10:00',
                qr_interval INTEGER NOT NULL DEFAULT 7200,
                geofence_enabled INTEGER NOT NULL DEFAULT 1,
                geofence_lat REAL,
                geofence_lng REAL,
                geofence_radius INTEGER NOT NULL DEFAULT 100,
                admin_pin TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );
        ");

        // Pastikan kolom end_time tersedia pada database lama jika belum ada
        $colsStmt = $pdo->query("PRAGMA table_info(active_session)");
        $existingCols = array_column($colsStmt->fetchAll(), 'name');
        if (!in_array('end_time', $existingCols, true)) {
            $pdo->exec("ALTER TABLE active_session ADD COLUMN end_time TEXT NOT NULL DEFAULT '10:00';");
        }

        // Tabel Riwayat Kehadiran Peserta
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS attendance_records (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                record_code TEXT NOT NULL UNIQUE,
                session_uid TEXT NOT NULL,
                session_name TEXT NOT NULL,
                session_date TEXT NOT NULL,
                nama TEXT NOT NULL,
                nip TEXT NOT NULL DEFAULT '-',
                unit TEXT NOT NULL,
                scan_time TEXT NOT NULL,
                status TEXT NOT NULL,
                method TEXT NOT NULL,
                device_id TEXT,
                ip_address TEXT,
                security_note TEXT,
                created_at TEXT NOT NULL
            );
        ");

        // Tabel Skenario Jadwal Otomatis (Task Scheduler Ala Cron/Windows Task)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS schedule_tasks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                location TEXT NOT NULL,
                days_of_week TEXT NOT NULL DEFAULT '1,2,3,4,5',
                open_time TEXT NOT NULL,
                late_time TEXT NOT NULL,
                close_time TEXT NOT NULL,
                qr_interval INTEGER NOT NULL DEFAULT 7200,
                auto_new_session INTEGER NOT NULL DEFAULT 1,
                enabled INTEGER NOT NULL DEFAULT 1,
                last_triggered_slot TEXT DEFAULT '',
                created_at TEXT NOT NULL
            );
        ");

        // Indeks untuk mencegah duplikasi nama & perangkat pada sesi yang sama
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_att_session_nama ON attendance_records(session_uid, nama);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_att_session_dev ON attendance_records(session_uid, device_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_att_created_at ON attendance_records(created_at);");

        // Seed sesi awal jika database baru dibuat
        $stmt = $pdo->query("SELECT COUNT(*) as cnt FROM active_session WHERE id = 1");
        if ((int)$stmt->fetch()['cnt'] === 0) {
            $now = new DateTime();
            $startStr = $now->format('H:i');
            $endObj = clone $now;
            $endObj->modify('+3 hours');

            $insert = $pdo->prepare("
                INSERT INTO active_session (
                    id, session_uid, name, session_date, location,
                    start_time, late_time, end_time, qr_interval, geofence_enabled,
                    geofence_lat, geofence_lng, geofence_radius, admin_pin, updated_at
                ) VALUES (
                    1, :uid, :name, :sdate, :loc,
                    :stime, :ltime, :etime, 7200, 1,
                    NULL, NULL, 100, :apin, :upd
                )
            ");
            $insert->execute([
                ':uid'   => 'SES-' . substr((string)time(), -6),
                ':name'  => 'Apel Pagi Rutin Instansi',
                ':sdate' => $now->format('Y-m-d'),
                ':loc'   => 'Lapangan Utama Instansi',
                ':stime' => $startStr,
                ':ltime' => $endObj->format('H:i'),
                ':etime' => $endObj->format('H:i'),
                ':apin'  => ADMIN_PIN_DEFAULT,
                ':upd'   => $now->format('Y-m-d H:i:s')
            ]);
        }

        // Seed skenario Task Scheduler bawaan jika tabel masih kosong
        $taskCountStmt = $pdo->query("SELECT COUNT(*) as cnt FROM schedule_tasks");
        if ((int)$taskCountStmt->fetch()['cnt'] === 0) {
            $seedTasks = [
                [
                    'name' => 'Apel Pagi Rutin',
                    'location' => 'Lapangan Utama Instansi',
                    'days_of_week' => '1,2,3,4,5',
                    'open_time' => '06:30',
                    'late_time' => '09:30',
                    'close_time' => '09:30',
                    'qr_interval' => 7200,
                    'auto_new_session' => 1,
                    'enabled' => 1
                ],
                [
                    'name' => 'Apel Sore Kepulangan',
                    'location' => 'Lapangan Utama Instansi',
                    'days_of_week' => '1,2,3,4',
                    'open_time' => '15:45',
                    'late_time' => '17:30',
                    'close_time' => '17:30',
                    'qr_interval' => 7200,
                    'auto_new_session' => 1,
                    'enabled' => 1
                ]
            ];

            $insertTask = $pdo->prepare("
                INSERT INTO schedule_tasks (
                    name, location, days_of_week, open_time, late_time, close_time,
                    qr_interval, auto_new_session, enabled, last_triggered_slot, created_at
                ) VALUES (
                    :name, :loc, :days, :open_t, :late_t, :close_t,
                    :intv, :auto_new, :en, '', :created
                )
            ");
            foreach ($seedTasks as $st) {
                $insertTask->execute([
                    ':name'     => $st['name'],
                    ':loc'      => $st['location'],
                    ':days'     => $st['days_of_week'],
                    ':open_t'   => $st['open_time'],
                    ':late_t'   => $st['late_time'],
                    ':close_t'  => $st['close_time'],
                    ':intv'     => $st['qr_interval'],
                    ':auto_new' => $st['auto_new_session'],
                    ':en'       => $st['enabled'],
                    ':created'  => date('Y-m-d H:i:s')
                ]);
            }
        }

        return $pdo;
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'message' => 'Gagal inisialisasi database SQLite: ' . $e->getMessage()]);
        exit;
    }
}

// ============================================================================
// 2. FUNGSI KRIPTOGRAFI, FORMAT JAM 24 JAM & HELPER KEAMANAN SERVER-SIDE
// ============================================================================
function computeStaticSessionSignature(string $sessionUid): string {
    $raw = "{$sessionUid}::STATIC-SESSION-QR::" . APP_SECRET_KEY;
    return strtoupper(substr(hash_hmac('sha256', $raw, APP_SECRET_KEY), 0, 16));
}

/**
 * Mengecek apakah jam saat ini (format HH:MM, 24 jam) berada dalam rentang [startTime, endTime].
 */
function isCurrentTimeInActiveWindow(string $currentHHMM, string $startTime, string $endTime): bool {
    if ($startTime === '' || $endTime === '') {
        return true;
    }
    if ($startTime <= $endTime) {
        return ($currentHHMM >= $startTime && $currentHHMM <= $endTime);
    }
    // Mendukung rentang lintas tengah malam (misal 22:00 - 02:00)
    return ($currentHHMM >= $startTime || $currentHHMM <= $endTime);
}

/**
 * Menormalkan input jam ke format 24 jam (HH:MM), termasuk jika input memakai AM/PM.
 */
function normalizeTime24h(string $rawTime, string $fallback = '07:30'): string {
    $val = trim($rawTime);
    if ($val === '') {
        return $fallback;
    }
    // Format standar 24 jam H:i atau H:i:s
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $val, $m)) {
        return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
    }
    // Format 12 jam dengan AM/PM (misal 04:10 PM atau 12:00 AM)
    if (preg_match('/^(0?\d|1[0-2]):([0-5]\d)\s*(AM|PM)$/i', $val, $m)) {
        $hour = (int)$m[1];
        $min = (int)$m[2];
        $meridiem = strtoupper($m[3]);
        if ($meridiem === 'AM') {
            if ($hour === 12) $hour = 0;
        } else {
            if ($hour < 12) $hour += 12;
        }
        return sprintf('%02d:%02d', $hour, $min);
    }
    $dt = date_create($val);
    return $dt ? $dt->format('H:i') : $fallback;
}

function calculateHaversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): int {
    $earthRadius = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return (int)round($earthRadius * $c);
}

function jsonResponse(array $data, int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Menghapus otomatis catatan kehadiran yang usianya lebih dari 6 bulan.
 */
function purgeExpiredSixMonthRecords(PDO $pdo): int {
    $cutoffDate = (new DateTime('-6 months'))->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("DELETE FROM attendance_records WHERE created_at < :cutoff");
    $stmt->execute([':cutoff' => $cutoffDate]);
    return $stmt->rowCount();
}

/**
 * Mengevaluasi skenario jadwal otomatis (Task Scheduler) berdasarkan hari & jam server (24 jam).
 * Mengembalikan informasi status scheduler serta window waktu aktif dari jadwal yang cocok.
 */
function evaluateScheduledTasks(PDO $pdo): array {
    try {
        $nowDate = date('Y-m-d');
        $currentHHMM = date('H:i');
        $dayIso = date('N'); // 1 (Senin) .. 7 (Minggu)

        $tasks = $pdo->query("SELECT * FROM schedule_tasks WHERE enabled = 1 ORDER BY open_time ASC, id ASC")->fetchAll();
        $matchedTask = null;

        foreach ($tasks as $task) {
            $allowedDays = array_filter(array_map('trim', explode(',', (string)$task['days_of_week'])));
            if (!in_array($dayIso, $allowedDays, true)) {
                continue;
            }

            $openTime = normalizeTime24h((string)$task['open_time'], '07:00');
            $closeTime = normalizeTime24h((string)$task['close_time'], '09:00');
            $lateTime = $closeTime;
            $task['open_time'] = $openTime;
            $task['late_time'] = $lateTime;
            $task['close_time'] = $closeTime;

            $isWithinWindow = isCurrentTimeInActiveWindow($currentHHMM, $openTime, $closeTime);

            if ($isWithinWindow) {
                $matchedTask = $task;
                break;
            }
        }

        $currentSession = $pdo->query("SELECT * FROM active_session WHERE id = 1")->fetch();

        if ($matchedTask) {
            $slotKey = "{$nowDate}#{$matchedTask['id']}#{$matchedTask['open_time']}";
            $shouldCreateNewUid = ((int)$matchedTask['auto_new_session'] === 1 && $matchedTask['last_triggered_slot'] !== $slotKey);
            $nextUid = $shouldCreateNewUid ? ('SCH-' . $matchedTask['id'] . '-' . substr((string)time(), -5)) : $currentSession['session_uid'];

            $needsUpdate = (
                $currentSession['name'] !== $matchedTask['name'] ||
                $currentSession['location'] !== $matchedTask['location'] ||
                $currentSession['session_date'] !== $nowDate ||
                normalizeTime24h((string)$currentSession['start_time'], '07:00') !== $matchedTask['open_time'] ||
                normalizeTime24h((string)$currentSession['end_time'], '10:00') !== $matchedTask['close_time'] ||
                $shouldCreateNewUid
            );

            if ($needsUpdate) {
                $updSession = $pdo->prepare("
                    UPDATE active_session SET
                        session_uid = :uid,
                        name = :name,
                        session_date = :sdate,
                        location = :loc,
                        start_time = :stime,
                        late_time = :ltime,
                        end_time = :etime,
                        updated_at = :upd
                    WHERE id = 1
                ");
                $updSession->execute([
                    ':uid'   => $nextUid,
                    ':name'  => $matchedTask['name'],
                    ':sdate' => $nowDate,
                    ':loc'   => $matchedTask['location'],
                    ':stime' => $matchedTask['open_time'],
                    ':ltime' => $matchedTask['close_time'],
                    ':etime' => $matchedTask['close_time'],
                    ':upd'   => date('Y-m-d H:i:s')
                ]);
            }

            if ($matchedTask['last_triggered_slot'] !== $slotKey) {
                $updTask = $pdo->prepare("UPDATE schedule_tasks SET last_triggered_slot = :slot WHERE id = :id");
                $updTask->execute([':slot' => $slotKey, ':id' => $matchedTask['id']]);
                $matchedTask['last_triggered_slot'] = $slotKey;
            }

            return [
                'active_task' => $matchedTask,
                'has_active_schedule' => true,
                'window' => [
                    'start_time' => $matchedTask['open_time'],
                    'end_time' => $matchedTask['close_time'],
                    'source' => 'TASK_SCHEDULER'
                ]
            ];
        }

        return [
            'active_task' => null,
            'has_active_schedule' => false,
            'window' => [
                'start_time' => null,
                'end_time' => null,
                'source' => 'NO_ACTIVE_SCHEDULE'
            ]
        ];
    } catch (Throwable $e) {
        return [
            'active_task' => null,
            'has_active_schedule' => false,
            'window' => [
                'start_time' => null,
                'end_time' => null,
                'source' => 'ERROR'
            ]
        ];
    }
}

// ============================================================================
// 3. REST API ROUTER (DITANGANI DALAM FILE YANG SAMA)
// ============================================================================
if (isset($_GET['api'])) {
    $action = $_GET['api'];
    $pdo = getDatabase();

    // Jalankan pembersihan otomatis data > 6 bulan
    purgeExpiredSixMonthRecords($pdo);

    // Evaluasi jadwal otomatis (Task Scheduler) pada setiap sinkronisasi
    $schedulerResult = evaluateScheduledTasks($pdo);
    $activeWindow = $schedulerResult['window'];
    $hasActiveSchedule = (bool)$schedulerResult['has_active_schedule'];

    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    // --- API A: Ambil Status Sesi, QR Statis Terkini, Jadwal & Kehadiran ---
    if ($action === 'state') {
        $session = $pdo->query("SELECT * FROM active_session WHERE id = 1")->fetch();
        $session['start_time'] = normalizeTime24h((string)$session['start_time'], '07:00');
        $session['end_time'] = normalizeTime24h((string)$session['end_time'], '10:00');
        $session['geofence_enabled'] = 1;

        $nowMs = (int)round(microtime(true) * 1000);
        $sig = computeStaticSessionSignature($session['session_uid']);

        $currentHHMM = date('H:i');
        $isWindowActive = $hasActiveSchedule && isCurrentTimeInActiveWindow(
            $currentHHMM,
            (string)$activeWindow['start_time'],
            (string)$activeWindow['end_time']
        );

        // Ringkasan statistik kehadiran
        $statsRow = $pdo->query("
            SELECT
                COUNT(*) AS total_count,
                SUM(CASE WHEN status IN ('Hadir', 'Hadir Tepat Waktu', 'Terlambat') THEN 1 ELSE 0 END) AS hadir_count
            FROM attendance_records
        ")->fetch();
        $totalCount = (int)($statsRow['total_count'] ?? 0);
        $ontimeCount = (int)($statsRow['hadir_count'] ?? 0);
        $lateOrOtherCount = max(0, $totalCount - $ontimeCount);

        // Riwayat detail & payload QR hanya dikirim jika PIN Admin terverifikasi
        $reqPin = trim((string)($_GET['admin_pin'] ?? ''));
        $isAdminAuthorized = ($reqPin !== '' && hash_equals((string)$session['admin_pin'], $reqPin));

        $records = [];
        if ($isAdminAuthorized) {
            $recordsStmt = $pdo->query("SELECT * FROM attendance_records ORDER BY id DESC LIMIT 200");
            $records = $recordsStmt->fetchAll();
        }

        // Ambil daftar skenario Task Scheduler
        $schedules = $pdo->query("SELECT * FROM schedule_tasks ORDER BY open_time ASC, id ASC")->fetchAll();

        // Jangan kirim admin_pin ke publik
        unset($session['admin_pin']);

        $qrToken = null;
        if ($isAdminAuthorized) {
            $qrToken = [
                'app' => 'E-APEL-INSTANSI',
                'v' => 6,
                'mode' => 'STATIC_SCHEDULE',
                'sid' => $session['session_uid'],
                'name' => $session['name'],
                'date' => $session['session_date'],
                'loc' => $session['location'],
                'start' => $activeWindow['start_time'],
                'end' => $activeWindow['end_time'],
                'sig' => $sig,
                'geo' => ($session['geofence_lat'] !== null && $session['geofence_lng'] !== null) ? [
                    'lat' => (float)$session['geofence_lat'],
                    'lng' => (float)$session['geofence_lng'],
                    'rad' => (int)$session['geofence_radius']
                ] : null
            ];
        }

        jsonResponse([
            'ok' => true,
            'server_time_ms' => $nowMs,
            'server_clock' => date('H:i:s'),
            'server_date' => date('Y-m-d'),
            'qr_mode' => 'STATIC_SCHEDULE',
            'qr_window_active' => $isWindowActive,
            'active_schedule_window' => $activeWindow,
            'session' => $session,
            'scheduler' => [
                'active_task' => $schedulerResult['active_task'],
                'has_active_schedule' => $hasActiveSchedule
            ],
            'qr_token' => $qrToken,
            'stats' => [
                'total' => $totalCount,
                'ontime' => $ontimeCount,
                'late_or_other' => $lateOrOtherCount
            ],
            'admin_authorized' => $isAdminAuthorized,
            'records' => $records,
            'schedules' => $schedules
        ]);
    }

    // --- API B: Verifikasi PIN Admin Komandan ---
    if ($action === 'verify_admin') {
        $pin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT admin_pin FROM active_session WHERE id = 1")->fetch();
        if (hash_equals($session['admin_pin'], $pin)) {
            jsonResponse(['ok' => true, 'message' => 'Akses Komandan/Admin terverifikasi.']);
        }
        jsonResponse(['ok' => false, 'message' => 'PIN Admin salah!'], 401);
    }

    // --- API C: Perbarui Pengaturan Sesi & PIN Admin (Wajib PIN Admin) ---
    if ($action === 'update_session') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $current = $pdo->query("SELECT * FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($current['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin tidak valid. Perubahan ditolak server.'], 401);
        }

        $newAdminPin = trim((string)($input['new_admin_pin'] ?? ''));
        $nextPin = $current['admin_pin'];
        if ($newAdminPin !== '') {
            if (strlen($newAdminPin) < 4) {
                jsonResponse(['ok' => false, 'message' => 'PIN Admin baru minimal 4 karakter/digit.'], 400);
            }
            $nextPin = $newAdminPin;
        }

        $geoLat = isset($input['geofence_lat']) && $input['geofence_lat'] !== '' && $input['geofence_lat'] !== null
            ? (float)$input['geofence_lat']
            : $current['geofence_lat'];
        $geoLng = isset($input['geofence_lng']) && $input['geofence_lng'] !== '' && $input['geofence_lng'] !== null
            ? (float)$input['geofence_lng']
            : $current['geofence_lng'];
        $geoRad = isset($input['geofence_radius']) ? max(20, min(2000, (int)$input['geofence_radius'])) : (int)$current['geofence_radius'];

        $stmt = $pdo->prepare("
            UPDATE active_session SET
                geofence_enabled = 1,
                geofence_lat = :glat,
                geofence_lng = :glng,
                geofence_radius = :grad,
                admin_pin = :apin,
                updated_at = :upd
            WHERE id = 1
        ");
        $stmt->execute([
            ':glat' => $geoLat,
            ':glng' => $geoLng,
            ':grad' => $geoRad,
            ':apin' => $nextPin,
            ':upd'  => date('Y-m-d H:i:s')
        ]);

        jsonResponse(['ok' => true, 'message' => 'Pengaturan GPS wajib & PIN di server instansi berhasil diperbarui.']);
    }

    // --- API D: Submit Scan Absensi Peserta (Validasi Ketat di Server) ---
    if ($action === 'scan_attendance') {
        $nama = trim((string)($input['nama'] ?? ''));
        $unit = trim((string)($input['unit'] ?? ''));
        $deviceId = trim((string)($input['device_id'] ?? 'UNKNOWN-DEV'));
        $qrPayload = $input['qr_payload'] ?? null;
        $userLat = isset($input['user_lat']) && is_numeric($input['user_lat']) ? (float)$input['user_lat'] : null;
        $userLng = isset($input['user_lng']) && is_numeric($input['user_lng']) ? (float)$input['user_lng'] : null;

        if ($nama === '' || $unit === '') {
            jsonResponse(['ok' => false, 'message' => 'Nama dan Ruangan / Unit wajib diisi lengkap.'], 400);
        }

        if (!is_array($qrPayload) || ($qrPayload['app'] ?? '') !== 'E-APEL-INSTANSI') {
            jsonResponse(['ok' => false, 'message' => 'Format QR Code tidak valid untuk server instansi ini.'], 400);
        }

        $session = $pdo->query("SELECT * FROM active_session WHERE id = 1")->fetch();

        // 1. Cocokkan ID Sesi
        if (($qrPayload['sid'] ?? '') !== $session['session_uid']) {
            jsonResponse(['ok' => false, 'message' => 'QR Code berasal dari sesi apel lama atau sudah diganti.'], 403);
        }

        // 2. Verifikasi Signature Statis Sesi Server-Side
        $expectedSig = computeStaticSessionSignature($session['session_uid']);
        if (!hash_equals($expectedSig, (string)($qrPayload['sig'] ?? ''))) {
            jsonResponse(['ok' => false, 'message' => 'Tanda tangan kriptografis QR tidak sah (Terindikasi manipulasi).'], 403);
        }

        // 3. Validasi Jam Berlaku Sesuai Task Scheduler Aktif (Format 24 Jam HH:MM)
        $currentHHMM = date('H:i');
        $startTime = (string)($activeWindow['start_time'] ?? '');
        $endTime = (string)($activeWindow['end_time'] ?? '');

        if (!$hasActiveSchedule || $startTime === '' || $endTime === '') {
            jsonResponse([
                'ok' => false,
                'message' => "Absensi Ditolak! Tidak ada jadwal Task Scheduler yang aktif pada pukul {$currentHHMM} WIB."
            ], 403);
        }

        if (!isCurrentTimeInActiveWindow($currentHHMM, $startTime, $endTime)) {
            jsonResponse([
                'ok' => false,
                'message' => "QR Hanya Berlaku Pukul {$startTime} – {$endTime} WIB! Saat ini pukul {$currentHHMM} WIB (di luar jam berlaku)."
            ], 403);
        }

        // 4. Cek Apakah Peserta (Nama + Unit) Sudah Absen pada Sesi Ini
        $dupNamaStmt = $pdo->prepare("SELECT * FROM attendance_records WHERE session_uid = :sid AND LOWER(nama) = LOWER(:nama) AND LOWER(unit) = LOWER(:unit) LIMIT 1");
        $dupNamaStmt->execute([':sid' => $session['session_uid'], ':nama' => $nama, ':unit' => $unit]);
        if ($existing = $dupNamaStmt->fetch()) {
            jsonResponse([
                'ok' => false,
                'already_recorded' => true,
                'record' => $existing,
                'message' => "{$nama} ({$unit}) sudah tercatat hadir pada sesi ini pukul {$existing['scan_time']} WIB."
            ], 409);
        }

        // 5. Anti-Titip Absen: 1 Handphone = 1x Absen per Sesi Apel
        $dupDevAnyStmt = $pdo->prepare("SELECT nama, unit, scan_time FROM attendance_records WHERE session_uid = :sid AND device_id = :dev LIMIT 1");
        $dupDevAnyStmt->execute([':sid' => $session['session_uid'], ':dev' => $deviceId]);
        if ($devUsed = $dupDevAnyStmt->fetch()) {
            jsonResponse([
                'ok' => false,
                'message' => "Absensi hanya diperbolehkan 1x per 1 handphone! HP ini sudah digunakan absen oleh {$devUsed['nama']} ({$devUsed['unit']}) pukul {$devUsed['scan_time']} WIB pada sesi ini."
            ], 403);
        }

        // 6. Validasi Geofencing GPS Wajib di Server
        if ($userLat === null || $userLng === null) {
            jsonResponse([
                'ok' => false,
                'require_gps' => true,
                'message' => 'Validasi GPS wajib! Aktifkan izin lokasi GPS pada browser Anda untuk melakukan absensi.'
            ], 403);
        }

        $securityNote = 'GPS Wajib Aktif + Jam Berlaku + 1x/HP';
        if ($session['geofence_lat'] !== null && $session['geofence_lng'] !== null) {
            $distance = calculateHaversineMeters(
                $userLat,
                $userLng,
                (float)$session['geofence_lat'],
                (float)$session['geofence_lng']
            );
            $maxRad = (int)$session['geofence_radius'];

            if ($distance > $maxRad) {
                jsonResponse([
                    'ok' => false,
                    'message' => "Di Luar Radius Apel! Jarak Anda {$distance}m dari titik apel (Maksimal {$maxRad}m)."
                ], 403);
            }
            $securityNote = "GPS Valid ({$distance}m) + Jam Berlaku + 1x/HP";
        } else {
            $securityNote = sprintf("GPS Tercatat (%.5f, %.5f) + Jam Berlaku + 1x/HP", $userLat, $userLng);
        }

        // 7. Catat Kehadiran Tanpa Pembagian Tepat Waktu / Terlambat
        $status = 'Hadir';
        $scanTime = date('H:i:s');
        $recordCode = 'APL-' . random_int(10000, 99999);
        $ipAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        $insert = $pdo->prepare("
            INSERT INTO attendance_records (
                record_code, session_uid, session_name, session_date,
                nama, nip, unit, scan_time, status, method,
                device_id, ip_address, security_note, created_at
            ) VALUES (
                :code, :sid, :sname, :sdate,
                :nama, '-', :unit, :stime, :status, 'Static QR',
                :dev, :ip, :snote, :created
            )
        ");
        $insert->execute([
            ':code'    => $recordCode,
            ':sid'     => $session['session_uid'],
            ':sname'   => $session['name'],
            ':sdate'   => $session['session_date'],
            ':nama'    => $nama,
            ':unit'    => $unit,
            ':stime'   => $scanTime,
            ':status'  => $status,
            ':dev'     => $deviceId,
            ':ip'      => $ipAddr,
            ':snote'   => $securityNote,
            ':created' => date('Y-m-d H:i:s')
        ]);

        $newId = $pdo->lastInsertId();
        $savedRecord = $pdo->query("SELECT * FROM attendance_records WHERE id = " . (int)$newId)->fetch();

        jsonResponse([
            'ok' => true,
            'message' => "Absensi berhasil dicatat ({$status}) pukul {$scanTime} WIB.",
            'record' => $savedRecord
        ]);
    }

    // --- API E: Input Manual Admin (Izin / Sakit / Dinas Luar) ---
    if ($action === 'manual_entry') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT * FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($session['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin salah! Hanya Komandan/Admin yang dapat menambah data manual.'], 401);
        }

        $nama = trim((string)($input['nama'] ?? ''));
        $unit = trim((string)($input['unit'] ?? ''));
        $status = trim((string)($input['status'] ?? 'Dinas Luar'));

        if ($nama === '' || $unit === '') {
            jsonResponse(['ok' => false, 'message' => 'Nama dan Ruangan / Unit belum lengkap.'], 400);
        }

        $recordCode = 'MAN-' . random_int(10000, 99999);
        $scanTime = date('H:i:s');
        $ipAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        $insert = $pdo->prepare("
            INSERT INTO attendance_records (
                record_code, session_uid, session_name, session_date,
                nama, nip, unit, scan_time, status, method,
                device_id, ip_address, security_note, created_at
            ) VALUES (
                :code, :sid, :sname, :sdate,
                :nama, '-', :unit, :stime, :status, 'Input Admin',
                'ADMIN-CONSOLE', :ip, 'Verifikasi Komandan', :created
            )
        ");
        $insert->execute([
            ':code'    => $recordCode,
            ':sid'     => $session['session_uid'],
            ':sname'   => $session['name'],
            ':sdate'   => $session['session_date'],
            ':nama'    => $nama,
            ':unit'    => $unit,
            ':stime'   => $scanTime,
            ':status'  => $status,
            ':ip'      => $ipAddr,
            ':created' => date('Y-m-d H:i:s')
        ]);

        jsonResponse(['ok' => true, 'message' => "{$nama} berhasil dicatat ({$status})."]);
    }

    // --- API F: Hapus Satu Data atau Reset Database Kehadiran (Wajib PIN Admin) ---
    if ($action === 'delete_record') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT admin_pin FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($session['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin salah! Penghapusan ditolak.'], 401);
        }

        $id = (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM attendance_records WHERE id = :id");
        $stmt->execute([':id' => $id]);

        jsonResponse(['ok' => true, 'message' => '1 entri kehadiran dihapus dari server.']);
    }

    if ($action === 'reset_records') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT admin_pin FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($session['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin salah! Reset database ditolak.'], 401);
        }

        $pdo->exec("DELETE FROM attendance_records;");
        jsonResponse(['ok' => true, 'message' => 'Seluruh riwayat kehadiran di server berhasil dikosongkan.']);
    }

    // --- API G: Hapus Paksa Riwayat yang Lebih Tua dari 6 Bulan (Wajib PIN Admin) ---
    if ($action === 'purge_six_months') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT admin_pin FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($session['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin salah! Pembersihan data > 6 bulan ditolak.'], 401);
        }

        $deleted = purgeExpiredSixMonthRecords($pdo);
        jsonResponse([
            'ok' => true,
            'deleted_count' => $deleted,
            'message' => $deleted > 0
                ? "{$deleted} data kehadiran yang berusia lebih dari 6 bulan berhasil dihapus."
                : "Tidak ada data kehadiran yang berusia lebih dari 6 bulan."
        ]);
    }

    // --- API H: Kelola Skenario Jadwal Otomatis / Task Scheduler (Wajib PIN Admin) ---
    if ($action === 'save_schedule') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT admin_pin FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($session['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin salah! Perubahan jadwal otomatis ditolak.'], 401);
        }

        $taskId = (int)($input['id'] ?? 0);
        $name = trim((string)($input['name'] ?? 'Skenario Apel'));
        $location = trim((string)($input['location'] ?? 'Lapangan Utama Instansi'));
        $daysArr = is_array($input['days_of_week'] ?? null)
            ? $input['days_of_week']
            : explode(',', (string)($input['days_of_week'] ?? '1,2,3,4,5'));
        $validDays = [];
        foreach ($daysArr as $d) {
            $dClean = trim((string)$d);
            if (in_array($dClean, ['1', '2', '3', '4', '5', '6', '7'], true) && !in_array($dClean, $validDays, true)) {
                $validDays[] = $dClean;
            }
        }
        sort($validDays);
        if (empty($validDays)) {
            $validDays = ['1', '2', '3', '4', '5'];
        }
        $daysCsv = implode(',', $validDays);

        $openTime = normalizeTime24h((string)($input['open_time'] ?? '07:00'), '07:00');
        $closeTime = normalizeTime24h((string)($input['close_time'] ?? '09:00'), '09:00');
        $lateTime = $closeTime;
        $interval = in_array((int)($input['qr_interval'] ?? 7200), [7200, 3600, 60], true) ? (int)$input['qr_interval'] : 7200;
        $autoNewSession = !empty($input['auto_new_session']) ? 1 : 0;
        $enabled = isset($input['enabled']) ? (!empty($input['enabled']) ? 1 : 0) : 1;

        if ($name === '') {
            jsonResponse(['ok' => false, 'message' => 'Nama skenario jadwal wajib diisi.'], 400);
        }

        if ($taskId > 0) {
            $stmt = $pdo->prepare("
                UPDATE schedule_tasks SET
                    name = :name,
                    location = :loc,
                    days_of_week = :days,
                    open_time = :open_t,
                    late_time = :late_t,
                    close_time = :close_t,
                    qr_interval = :intv,
                    auto_new_session = :auto_new,
                    enabled = :en,
                    last_triggered_slot = ''
                WHERE id = :id
            ");
            $stmt->execute([
                ':name'     => $name,
                ':loc'      => $location,
                ':days'     => $daysCsv,
                ':open_t'   => $openTime,
                ':late_t'   => $lateTime,
                ':close_t'  => $closeTime,
                ':intv'     => $interval,
                ':auto_new' => $autoNewSession,
                ':en'       => $enabled,
                ':id'       => $taskId
            ]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO schedule_tasks (
                    name, location, days_of_week, open_time, late_time, close_time,
                    qr_interval, auto_new_session, enabled, last_triggered_slot, created_at
                ) VALUES (
                    :name, :loc, :days, :open_t, :late_t, :close_t,
                    :intv, :auto_new, :en, '', :created
                )
            ");
            $stmt->execute([
                ':name'     => $name,
                ':loc'      => $location,
                ':days'     => $daysCsv,
                ':open_t'   => $openTime,
                ':late_t'   => $lateTime,
                ':close_t'  => $closeTime,
                ':intv'     => $interval,
                ':auto_new' => $autoNewSession,
                ':en'       => $enabled,
                ':created'  => date('Y-m-d H:i:s')
            ]);
        }

        evaluateScheduledTasks($pdo);
        jsonResponse(['ok' => true, 'message' => 'Skenario jadwal otomatis tersimpan ke Task Scheduler server.']);
    }

    if ($action === 'toggle_schedule') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT admin_pin FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($session['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin salah!'], 401);
        }

        $taskId = (int)($input['id'] ?? 0);
        $enabled = !empty($input['enabled']) ? 1 : 0;
        $stmt = $pdo->prepare("UPDATE schedule_tasks SET enabled = :en, last_triggered_slot = '' WHERE id = :id");
        $stmt->execute([':en' => $enabled, ':id' => $taskId]);

        evaluateScheduledTasks($pdo);
        jsonResponse(['ok' => true, 'message' => $enabled ? 'Skenario jadwal diaktifkan.' : 'Skenario jadwal dijeda.']);
    }

    if ($action === 'delete_schedule') {
        $adminPin = trim((string)($input['admin_pin'] ?? ''));
        $session = $pdo->query("SELECT admin_pin FROM active_session WHERE id = 1")->fetch();

        if (!hash_equals($session['admin_pin'], $adminPin)) {
            jsonResponse(['ok' => false, 'message' => 'PIN Admin salah!'], 401);
        }

        $taskId = (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM schedule_tasks WHERE id = :id");
        $stmt->execute([':id' => $taskId]);

        jsonResponse(['ok' => true, 'message' => 'Skenario jadwal dihapus dari server.']);
    }

    jsonResponse(['ok' => false, 'message' => 'Endpoint API tidak dikenal.'], 404);
}

// ============================================================================
// 4. ANTARMUKA WEB MOBILE-FIRST (HTML + TAILWIND + JS CLIENT)
// ============================================================================
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>e-Apel QR — Server Absensi Instansi</title>

    <link rel="icon" type="image/png" href="images/logors.png">
    
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    
    <!-- Google Fonts: Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- FontAwesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- QRCode.js -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    
    <!-- HTML5-QRCode -->
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>

    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter', 'sans-serif'] }
                }
            }
        }
    </script>
</head>
<body class="bg-slate-200 text-slate-800 font-sans antialiased selection:bg-emerald-500 selection:text-white">

    <!-- Container Utama Mobile-First -->
    <div class="max-w-md mx-auto min-h-screen bg-slate-50 shadow-2xl relative flex flex-col border-x border-slate-300/60">
        
        <!-- Header Instansi -->
        <header class="bg-slate-900 text-white px-4 pt-4 pb-5 rounded-b-3xl shadow-lg sticky top-0 z-30">
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-2xl bg-white flex items-center justify-center shadow-md shadow-black/20">
                        <img src="images/logors.png" alt="Logo" class="logo-img rounded-xl w-8 h-8 object-contain">
                    </div>

                    <div>
                        <h1 class="font-bold text-base tracking-tight leading-tight flex items-center gap-1.5">
                            e-APEL
                            <span id="server-sync-badge" class="text-[9px] font-semibold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 px-1.5 py-0.5 rounded-full">Aplikasi Absensi Apel</span>
                        </h1>
                        <p class="text-[11px] text-slate-400" id="header-subtitle">RSUD Bayung Lencir</p>
                    </div>
                </div>
                <div class="text-right">
                    <div id="live-clock" class="text-sm font-bold font-mono text-emerald-400 tracking-wider">00:00:00</div>
                    <div id="live-date" class="text-[10px] text-slate-400">Memuat server...</div>
                </div>
            </div>
        </header>

        <!-- Toast Notifikasi -->
        <div id="toast-container" class="fixed top-20 left-1/2 -translate-x-1/2 z-50 w-11/12 max-w-sm pointer-events-none transition-all duration-300 opacity-0 -translate-y-4">
            <div class="bg-slate-900 text-white px-4 py-3 rounded-2xl shadow-xl border border-slate-700 flex items-center gap-3">
                <i id="toast-icon" class="fa-solid fa-circle-check text-emerald-400 text-lg"></i>
                <div class="flex-1">
                    <p id="toast-title" class="text-xs font-bold">Notifikasi</p>
                    <p id="toast-message" class="text-[11px] text-slate-300 leading-snug">Pesan sistem</p>
                </div>
            </div>
        </div>

        <!-- Konten Utama -->
        <main class="flex-1 px-4 pt-4 pb-28 overflow-y-auto">

            <!-- ========================================== -->
            <!-- TAB 1: SCAN ABSENSI (DEFAULT UTAMA PESERTA)-->
            <!-- ========================================== -->
            <section id="tab-scan" class="space-y-4">
                
                <!-- Kartu Identitas Peserta -->
                <div class="bg-white rounded-3xl p-5 shadow-sm border border-slate-200/80">
                    <div class="flex items-center justify-between mb-3">
                        <h3 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                            <i class="fa-solid fa-id-card text-emerald-600"></i> Data Pegawai
                        </h3>
                        <span id="profile-saved-badge" class="hidden text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200 px-2 py-0.5 rounded-full">
                            <i class="fa-solid fa-check mr-1"></i>Tersimpan di HP
                        </span>
                    </div>

                    <div class="space-y-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Nama Lengkap *</label>
                            <input type="text" id="peserta-nama" oninput="saveParticipantProfile()"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs font-medium text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition"
                                placeholder="Contoh: Budi Santoso, S.Kom">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Ruangan / Unit *</label>
                            <input type="text" id="peserta-unit" oninput="saveParticipantProfile()"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs font-medium text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:bg-white transition"
                                placeholder="Contoh: Ruang Pelayanan / Unit IT / Sekretariat">
                        </div>
                    </div>
                </div>

                <!-- Kartu Pemindai Kamera -->
                <div class="bg-white rounded-3xl p-5 shadow-sm border border-slate-200/80">
                    <div class="flex items-center justify-between mb-3">
                        <div>
                            <h3 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                                <i class="fa-solid fa-qrcode text-slate-700"></i> Scan QR Apel
                            </h3>
                            <p id="scan-active-session-info" class="text-[10px] text-slate-500 mt-0.5">Memuat sesi aktif...</p>
                        </div>
                        <button id="btn-switch-camera" onclick="switchCamera()" class="hidden text-[11px] font-semibold bg-slate-100 hover:bg-slate-200 text-slate-700 px-2.5 py-1 rounded-xl transition">
                            <i class="fa-solid fa-camera-rotate mr-1"></i>Balik
                        </button>
                    </div>

                    <!-- Box Kamera -->
                    <div class="relative w-full bg-slate-900 rounded-2xl overflow-hidden min-h-[240px] flex flex-col items-center justify-center border-2 border-slate-800">
                        <div id="qr-reader" class="w-full"></div>
                        
                        <div id="camera-placeholder" class="p-6 text-center">
                            <div class="w-14 h-14 rounded-2xl bg-slate-800 text-emerald-400 flex items-center justify-center mx-auto mb-3 border border-slate-700">
                                <i class="fa-solid fa-camera text-2xl"></i>
                            </div>
                            <p class="text-xs font-semibold text-white mb-1">Siap Memindai QR Apel</p>
                            <p class="text-[11px] text-slate-400 mb-4 max-w-[230px] mx-auto">Arahkan kamera ke QR Code sesi apel yang sedang berlaku pada jam tugas.</p>
                            <button onclick="startScanner()" class="px-5 py-2.5 bg-emerald-500 hover:bg-emerald-600 text-white text-xs font-bold rounded-2xl shadow-lg shadow-emerald-500/25 transition inline-flex items-center gap-2">
                                <i class="fa-solid fa-video"></i> Buka Kamera Scan
                            </button>
                        </div>
                    </div>

                    <div id="camera-controls" class="hidden mt-3">
                        <button onclick="stopScanner()" class="w-full py-2.5 bg-rose-50 hover:bg-rose-100 text-rose-600 border border-rose-200 text-xs font-bold rounded-2xl transition flex items-center justify-center gap-2">
                            <i class="fa-solid fa-stop"></i> Tutup Kamera
                        </button>
                    </div>

                    <!-- Indikator Keamanan Perangkat & GPS Wajib -->
                    <div class="mt-3 bg-slate-50 border border-slate-200/80 rounded-2xl p-2.5 space-y-1.5 text-[10px]">
                        <div class="flex items-center justify-between">
                            <span class="text-slate-600 font-medium flex items-center gap-1.5">
                                <i class="fa-solid fa-mobile-screen-button text-slate-500"></i>
                                ID HP: <strong id="display-device-id" class="font-mono text-slate-800">DEV-0000</strong>
                            </span>
                            <span id="participant-gps-badge" class="font-bold text-sky-700">
                                <i class="fa-solid fa-location-dot mr-1"></i>GPS: Wajib Aktif
                            </span>
                        </div>
                        <p class="text-[10px] font-semibold text-amber-800 bg-amber-50 border border-amber-200/80 rounded-xl px-2.5 py-1 flex items-center gap-1.5">
                            <i class="fa-solid fa-circle-exclamation text-amber-600 shrink-0"></i>
                            <span>Absensi wajib mengaktifkan GPS dan hanya diperbolehkan 1x per 1 handphone pada setiap sesi apel.</span>
                        </p>
                    </div>
                </div>

                <!-- Bukti Kehadiran Server -->
                <div id="attendance-receipt-card" class="hidden bg-white rounded-3xl p-5 shadow-md border-2 border-emerald-500 relative overflow-hidden">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Bukti Tercatat di Server</span>
                        <span id="receipt-status-badge" class="px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-100 text-emerald-700">
                            Hadir
                        </span>
                    </div>

                    <div class="flex items-center gap-3 mb-4">
                        <div id="receipt-icon-bg" class="w-12 h-12 rounded-2xl bg-emerald-500 text-white flex items-center justify-center text-xl shadow-md">
                            <i class="fa-solid fa-check"></i>
                        </div>
                        <div>
                            <h4 id="receipt-name" class="text-base font-extrabold text-slate-900">Nama Peserta</h4>
                            <p id="receipt-unit" class="text-xs text-slate-500">Ruangan / Unit</p>
                        </div>
                    </div>

                    <div class="bg-slate-50 rounded-2xl p-3 space-y-2 border border-slate-100 text-xs">
                        <div class="flex justify-between">
                            <span class="text-slate-500">Sesi Apel:</span>
                            <span id="receipt-session" class="font-bold text-slate-800">-</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-slate-500">Waktu Server:</span>
                            <span id="receipt-timestamp" class="font-mono font-bold text-slate-900">-</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-slate-500">Validasi:</span>
                            <span id="receipt-security" class="font-mono text-[11px] font-semibold text-emerald-700">-</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-slate-500">Kode Bukti:</span>
                            <span id="receipt-id" class="font-mono text-[11px] text-slate-600">-</span>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ========================================== -->
            <!-- TAB 2: DISPLAY QR & PENGATURAN KOMANDAN    -->
            <!-- ========================================== -->
            <section id="tab-admin" class="hidden space-y-4">
                
                <!-- Kartu Display QR Statis (Terkunci Khusus Admin) -->
                <div id="qr-admin-locked-card" class="bg-white rounded-3xl p-6 shadow-sm border border-slate-200/80 text-center space-y-2">
                    <div class="w-12 h-12 rounded-2xl bg-slate-100 text-slate-600 flex items-center justify-center mx-auto text-lg">
                        <i class="fa-solid fa-lock"></i>
                    </div>
                    <h2 class="text-sm font-extrabold text-slate-900">QR Code Khusus Admin</h2>
                    <p class="text-xs text-slate-500">Masukkan PIN Admin pada panel <strong class="text-slate-700">Kontrol Admin</strong> di bawah untuk menampilkan QR Code apel.</p>
                </div>

                <div id="qr-admin-display-card" class="hidden bg-white rounded-3xl p-5 shadow-sm border border-slate-200/80 text-center relative overflow-hidden">
                    <h2 id="display-session-name" class="text-lg font-extrabold text-slate-900">Apel Pagi Rutin</h2>
                    <p id="display-session-meta" class="text-xs text-slate-500 mt-0.5 mb-4">Lapangan Utama • Menunggu Jadwal Aktif</p>

                    <!-- QR Code Box -->
                    <div class="relative inline-block p-4 bg-white rounded-3xl border-2 border-slate-900 shadow-md mx-auto">
                        <div id="qrcode-canvas" class="flex items-center justify-center"></div>
                        <div class="absolute inset-0 flex items-center justify-center pointer-events-none">
                            <div class="w-9 h-9 bg-slate-900 rounded-xl flex items-center justify-center border-2 border-white shadow">
                                <i class="fa-solid fa-shield-halved text-emerald-400 text-xs"></i>
                            </div>
                        </div>
                    </div>

                    <!-- Status Jam Berlaku QR Statis -->
                    <div class="mt-4 max-w-[275px] mx-auto space-y-2">
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="inline-flex items-center gap-1 font-bold text-slate-700">
                                <i class="fa-solid fa-clock text-emerald-600"></i> QR Statis (Sesuai Jadwal)
                            </span>
                            <span id="qr-window-status-badge" class="font-mono text-[10px] font-bold px-2 py-0.5 rounded-full bg-rose-100 text-rose-700">
                                DI LUAR JADWAL
                            </span>
                        </div>
                        <div id="qr-active-window-text" class="text-[11px] font-mono text-rose-800 bg-rose-50 border border-rose-200 rounded-xl px-2.5 py-1.5">
                            Tidak ada jadwal Task Scheduler aktif saat ini
                        </div>
                        <div class="flex items-center justify-between bg-slate-50 px-2.5 py-1.5 rounded-xl border border-slate-200/80">
                            <span class="text-[10px] text-slate-500 font-semibold">Sesi: <strong id="display-session-uid" class="font-mono text-slate-900">-</strong></span>
                            <span class="text-[10px] text-slate-500 font-mono">Mode: <strong class="text-slate-800">STATIS</strong></span>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5 mt-4">
                        <button onclick="openFullscreenQR()" class="w-full py-3 px-3 bg-slate-900 hover:bg-slate-800 active:scale-[0.98] text-white text-xs font-bold rounded-2xl transition flex items-center justify-center gap-2 shadow-sm">
                            <i class="fa-solid fa-tv"></i> Layar Proyeksi
                        </button>
                        <button onclick="downloadQRCode()" class="w-full py-3 px-3 bg-emerald-600 hover:bg-emerald-700 active:scale-[0.98] text-white text-xs font-bold rounded-2xl transition flex items-center justify-center gap-2 shadow-sm">
                            <i class="fa-solid fa-download"></i> Unduh QR PNG
                        </button>
                    </div>
                </div>

                <!-- Panel Pengaturan Sesi (Terkunci PIN Komandan) -->
                <div class="bg-white rounded-3xl p-5 shadow-sm border border-slate-200/80 space-y-4">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                            <i class="fa-solid fa-user-shield text-slate-700"></i> Kontrol Admin
                        </h3>
                        <span id="admin-lock-badge" class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800">
                            <i class="fa-solid fa-lock mr-1"></i>Terkunci
                        </span>
                    </div>

                    <!-- Banner Status Task Scheduler -->
                    <div id="scheduler-banner" class="p-3 rounded-2xl bg-slate-900 text-white flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-emerald-400 flex items-center gap-1.5">
                                <i class="fa-solid fa-clock-rotate-left"></i> Auto-Scheduler (Task)
                            </p>
                            <p id="scheduler-status-text" class="text-xs font-semibold text-slate-200 truncate mt-0.5">
                                Memeriksa jadwal otomatis...
                            </p>
                        </div>
                        <span id="scheduler-status-pill" class="shrink-0 text-[10px] font-mono font-bold px-2.5 py-1 rounded-full bg-slate-800 text-slate-300 border border-slate-700">
                            STANDBY
                        </span>
                    </div>

                    <!-- Box Login PIN Admin -->
                    <div id="admin-unlock-box" class="space-y-3">
                        <p class="text-xs text-slate-500">Masukkan PIN Admin untuk menampilkan QR Code, mengatur radius GPS wajib, mengganti PIN, atau mengatur Task Scheduler.</p>
                        <div class="flex gap-2">
                            <input type="password" id="input-admin-pin-login" inputmode="numeric" maxlength="12"
                                class="flex-1 px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs font-mono tracking-widest focus:outline-none focus:ring-2 focus:ring-slate-900"
                                placeholder="PIN Admin (Default: 123456)">
                            <button onclick="unlockAdminPanel()" class="px-4 py-2.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold rounded-2xl transition">
                                Buka
                            </button>
                        </div>
                    </div>

                    <!-- Form Pengaturan GPS Wajib & PIN Admin (Muncul setelah PIN terverifikasi) -->
                    <form id="session-form" onsubmit="submitSessionUpdate(event)" class="hidden space-y-3 pt-2 border-t border-slate-100">
                        <div class="p-3 bg-sky-50/70 rounded-2xl border border-sky-200/80 space-y-2">
                            <div class="flex items-center justify-between">
                                <p class="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                                    <i class="fa-solid fa-location-crosshairs text-sky-600"></i> GPS Wajib Aktif
                                </p>
                                <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-sky-100 text-sky-800">WAJIB</span>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <button type="button" onclick="captureAdminGPS()" class="flex-1 py-2 px-3 bg-sky-600 hover:bg-sky-700 text-white text-[11px] font-bold rounded-xl transition flex items-center justify-center gap-1.5">
                                    <i class="fa-solid fa-satellite-dish"></i> Kunci Titik GPS Apel
                                </button>
                                <select id="input-geofence-radius" class="text-[11px] bg-white border border-slate-200 rounded-xl px-2.5 py-2 font-bold text-slate-700">
                                    <option value="50">Radius 50m</option>
                                    <option value="100" selected>Radius 100m</option>
                                    <option value="200">Radius 200m</option>
                                    <option value="500">Radius 500m</option>
                                </select>
                            </div>
                            <div id="admin-gps-status" class="text-[10px] text-slate-600 bg-white px-3 py-2 rounded-xl border border-slate-200 font-mono">
                                Titik GPS Apel: Belum dikunci (GPS tetap wajib aktif saat scan)
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Ganti PIN Admin (Opsional)</label>
                            <input type="password" id="input-new-admin-pin" inputmode="numeric" placeholder="Kosongkan jika tetap (min. 4 digit)"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs">
                        </div>

                        <button type="submit" class="w-full py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-2xl shadow-md transition flex items-center justify-center gap-2">
                            <i class="fa-solid fa-floppy-disk"></i> Simpan Pengaturan ke Server Instansi
                        </button>
                    </form>

                    <!-- Panel Skenario Jadwal Otomatis Ala Task Scheduler (Muncul setelah PIN terverifikasi) -->
                    <div id="auto-scheduler-panel" class="hidden pt-3 border-t border-slate-200 space-y-3">
                        <div class="flex items-center justify-between">
                            <div>
                                <h4 class="text-xs font-extrabold text-slate-900 flex items-center gap-1.5">
                                    <i class="fa-solid fa-calendar-check text-emerald-600"></i> Skenario Jadwal Otomatis
                                </h4>
                                <p class="text-[10px] text-slate-500">Server mengaktifkan sesi & jam berlaku QR (format 24 jam) otomatis</p>
                            </div>
                            <button type="button" onclick="resetScheduleTaskForm()" class="text-[11px] font-bold text-emerald-700 hover:text-emerald-800 bg-emerald-50 border border-emerald-200 px-2.5 py-1 rounded-xl">
                                + Skenario Baru
                            </button>
                        </div>

                        <!-- Form Tambah / Edit Skenario Task -->
                        <form id="schedule-task-form" onsubmit="submitScheduleTask(event)" class="p-3 bg-slate-50 rounded-2xl border border-slate-200/80 space-y-2.5">
                            <input type="hidden" id="schedule-task-id" value="">

                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] font-semibold text-slate-600 mb-1">Nama Skenario *</label>
                                    <input type="text" id="schedule-name" required placeholder="Contoh: Apel Pagi Rutin"
                                        class="w-full px-2.5 py-1.5 bg-white border border-slate-200 rounded-xl text-xs font-medium">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-semibold text-slate-600 mb-1">Lokasi Apel *</label>
                                    <input type="text" id="schedule-location" required placeholder="Lapangan Utama"
                                        class="w-full px-2.5 py-1.5 bg-white border border-slate-200 rounded-xl text-xs font-medium">
                                </div>
                            </div>

                            <!-- Hari Aktif (Senin - Minggu) -->
                            <div>
                                <label class="block text-[10px] font-semibold text-slate-600 mb-1">Hari Aktif</label>
                                <div class="grid grid-cols-7 gap-1 text-center">
                                    <label class="cursor-pointer">
                                        <input type="checkbox" value="1" class="schedule-day-chk sr-only peer" checked>
                                        <span class="block py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-600 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:border-slate-900">Sen</span>
                                    </label>
                                    <label class="cursor-pointer">
                                        <input type="checkbox" value="2" class="schedule-day-chk sr-only peer" checked>
                                        <span class="block py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-600 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:border-slate-900">Sel</span>
                                    </label>
                                    <label class="cursor-pointer">
                                        <input type="checkbox" value="3" class="schedule-day-chk sr-only peer" checked>
                                        <span class="block py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-600 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:border-slate-900">Rab</span>
                                    </label>
                                    <label class="cursor-pointer">
                                        <input type="checkbox" value="4" class="schedule-day-chk sr-only peer" checked>
                                        <span class="block py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-600 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:border-slate-900">Kam</span>
                                    </label>
                                    <label class="cursor-pointer">
                                        <input type="checkbox" value="5" class="schedule-day-chk sr-only peer" checked>
                                        <span class="block py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-600 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:border-slate-900">Jum</span>
                                    </label>
                                    <label class="cursor-pointer">
                                        <input type="checkbox" value="6" class="schedule-day-chk sr-only peer">
                                        <span class="block py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-600 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:border-slate-900">Sab</span>
                                    </label>
                                    <label class="cursor-pointer">
                                        <input type="checkbox" value="7" class="schedule-day-chk sr-only peer">
                                        <span class="block py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-600 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:border-slate-900">Min</span>
                                    </label>
                                </div>
                            </div>

                            <!-- Jam Buka & Jam Tutup (Format 24 Jam HH:MM) -->
                            <div class="grid grid-cols-2 gap-2">
                                <div>
                                    <label class="block text-[10px] font-semibold text-slate-600 mb-1">Jam Buka (24j)</label>
                                    <input type="text" id="schedule-open-time" required value="06:30" pattern="([01]\d|2[0-3]):[0-5]\d" placeholder="06:30" inputmode="numeric"
                                        class="w-full px-2 py-1.5 bg-white border border-slate-200 rounded-xl text-xs font-mono font-medium">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-semibold text-slate-600 mb-1">Jam Tutup (24j)</label>
                                    <input type="text" id="schedule-close-time" required value="09:30" pattern="([01]\d|2[0-3]):[0-5]\d" placeholder="09:30" inputmode="numeric"
                                        class="w-full px-2 py-1.5 bg-white border border-slate-200 rounded-xl text-xs font-mono font-medium">
                                </div>
                            </div>

                            <div class="flex items-center justify-between pt-1">
                                <label class="inline-flex items-center gap-1.5 text-[11px] text-slate-700 font-medium cursor-pointer">
                                    <input type="checkbox" id="schedule-auto-new" checked class="w-3.5 h-3.5 accent-emerald-600 rounded">
                                    <span>Sesi baru tiap jadwal dimulai</span>
                                </label>
                                <button type="submit" id="schedule-submit-btn" class="px-3.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white text-[11px] font-bold rounded-xl transition">
                                    Simpan Skenario
                                </button>
                            </div>
                        </form>

                        <!-- Daftar Skenario Jadwal Tersimpan -->
                        <div id="schedule-tasks-list" class="space-y-2"></div>
                    </div>
                </div>
            </section>

            <!-- ========================================== -->
            <!-- TAB 3: REKAP TERPUSAT SERVER INSTANSI      -->
            <!-- ========================================== -->
            <section id="tab-rekap" class="hidden space-y-4">
                
                <!-- Ringkasan Total Angka Kehadiran (Terlihat untuk Semua User) -->
                <div class="grid grid-cols-3 gap-2.5">
                    <div class="bg-white p-3.5 rounded-3xl border border-slate-200/80 shadow-sm text-center">
                        <p class="text-[11px] font-semibold text-slate-500">Total Tercatat</p>
                        <p id="stat-total" class="text-2xl font-extrabold text-slate-900 mt-0.5">0</p>
                    </div>
                    <div class="bg-white p-3.5 rounded-3xl border border-emerald-200/80 shadow-sm text-center">
                        <p class="text-[11px] font-semibold text-emerald-700">Hadir</p>
                        <p id="stat-ontime" class="text-2xl font-extrabold text-emerald-600 mt-0.5">0</p>
                    </div>
                    <div class="bg-white p-3.5 rounded-3xl border border-sky-200/80 shadow-sm text-center">
                        <p class="text-[11px] font-semibold text-sky-700">Izin / Sakit / DL</p>
                        <p id="stat-late" class="text-2xl font-extrabold text-sky-600 mt-0.5">0</p>
                    </div>
                </div>

                <!-- Informasi Ringkas Sesi & Retensi 6 Bulan -->
                <div class="bg-white p-4 rounded-3xl border border-slate-200/80 shadow-sm text-center space-y-1">
                    <p class="text-[11px] font-bold text-slate-700 uppercase tracking-wider">Rekapitulasi Total Angka</p>
                    <p id="rekap-session-summary" class="text-xs text-slate-500">Memuat informasi sesi...</p>
                    <p class="text-[10px] text-slate-400">Penyimpanan rekap dibatasi otomatis maksimal 6 bulan</p>
                </div>

                <!-- Akses Admin Rekap (Export, Input Manual, Hapus & Daftar Detail Hanya untuk Admin) -->
                <div id="rekap-admin-locked-notice" class="bg-slate-100/90 border border-slate-200 rounded-3xl p-4 text-center space-y-2">
                    <p class="text-xs font-semibold text-slate-700">
                        <i class="fa-solid fa-lock text-slate-500 mr-1"></i> Mode User: Hanya menampilkan total angka rekap.
                    </p>
                    <p class="text-[11px] text-slate-500">
                        Export data, input manual, rincian nama, dan penghapusan database khusus Admin.
                    </p>
                    <button type="button" onclick="openRekapAdminUnlock()" class="px-3.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white text-[11px] font-bold rounded-xl transition">
                        Masuk Mode Admin Rekap
                    </button>
                </div>

                <div id="rekap-admin-panel" class="hidden space-y-4">
                    <!-- Tombol Laporan & Input Manual -->
                    <div class="bg-white p-4 rounded-3xl border border-slate-200/80 shadow-sm space-y-2.5">
                        <div class="grid grid-cols-2 gap-2">
                            <button onclick="exportToCSV()" class="py-2.5 px-3 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-2xl transition flex items-center justify-center gap-1.5">
                                <i class="fa-solid fa-file-excel"></i> Export CSV
                            </button>
                            <button onclick="copyWhatsAppReport()" class="py-2.5 px-3 bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold rounded-2xl transition flex items-center justify-center gap-1.5">
                                <i class="fa-brands fa-whatsapp text-emerald-400 text-sm"></i> Laporan WA
                            </button>
                        </div>
                        <button onclick="openManualEntryModal()" class="w-full py-2.5 px-3 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold rounded-2xl transition flex items-center justify-center gap-2">
                            <i class="fa-solid fa-user-plus text-slate-600"></i> Input Manual Admin (Izin / Sakit / DL)
                        </button>
                    </div>

                    <!-- Pencarian -->
                    <div class="bg-white p-3.5 rounded-3xl border border-slate-200/80 shadow-sm">
                        <div class="relative">
                            <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                            <input type="text" id="search-attendance" oninput="renderAttendanceList()"
                                class="w-full pl-9 pr-4 py-2 bg-slate-50 border border-slate-200 rounded-2xl text-xs font-medium text-slate-900 focus:outline-none"
                                placeholder="Cari nama atau ruangan / unit...">
                        </div>
                    </div>

                    <!-- Daftar Kehadiran Live -->
                    <div class="space-y-2.5">
                        <div class="flex items-center justify-between px-1 gap-2">
                            <h3 class="text-xs font-bold text-slate-700 uppercase tracking-wider">Rekap Maks. 6 Bulan (<span id="filtered-count">0</span>)</h3>
                            <div class="flex items-center gap-2.5">
                                <button onclick="purgeOldSixMonthRecords()" class="text-[11px] font-semibold text-amber-700 hover:text-amber-800 flex items-center gap-1" title="Hapus riwayat yang sudah lewat 6 bulan">
                                    <i class="fa-solid fa-clock-rotate-left"></i> Hapus &gt;6 Bln
                                </button>
                                <button onclick="resetServerRecords()" class="text-[11px] font-semibold text-rose-600 hover:text-rose-700 flex items-center gap-1">
                                    <i class="fa-solid fa-trash-can"></i> Kosongkan
                                </button>
                            </div>
                        </div>
                        <div id="attendance-list-container" class="space-y-2.5"></div>
                    </div>
                </div>

            </section>
        </main>

        <!-- Bottom Navigation -->
        <nav class="fixed bottom-0 left-1/2 -translate-x-1/2 w-full max-w-md bg-white/95 backdrop-blur-md border-t border-slate-200 px-3 py-2 z-30 shadow-[0_-4px_20px_rgba(0,0,0,0.05)]">
            <div class="grid grid-cols-3 gap-1">
                <button onclick="switchTab('admin')" id="nav-admin" class="nav-btn flex flex-col items-center justify-center py-2 px-1 rounded-2xl text-slate-400 hover:text-slate-700 transition">
                    <i class="fa-solid fa-qrcode text-lg mb-1"></i>
                    <span class="text-[11px] font-bold">Layar QR</span>
                </button>
                <button onclick="switchTab('scan')" id="nav-scan" class="nav-btn flex flex-col items-center justify-center py-2 px-1 rounded-2xl text-emerald-700 transition relative">
                    <div class="w-10 h-10 -mt-5 mb-0.5 rounded-2xl bg-emerald-600 text-white flex items-center justify-center shadow-lg shadow-emerald-600/30 border-2 border-white">
                        <i class="fa-solid fa-expand text-base"></i>
                    </div>
                    <span class="text-[11px] font-bold">Scan Absensi</span>
                </button>
                <button onclick="switchTab('rekap')" id="nav-rekap" class="nav-btn flex flex-col items-center justify-center py-2 px-1 rounded-2xl text-slate-400 hover:text-slate-700 transition relative">
                    <i class="fa-solid fa-clipboard-list text-lg mb-1"></i>
                    <span class="text-[11px] font-bold">Rekap (<span id="nav-badge-count">0</span>)</span>
                </button>
            </div>
        </nav>
    </div>

    <!-- MODAL FULLSCREEN QR PROYEKTOR -->
    <div id="fullscreen-qr-modal" class="fixed inset-0 bg-slate-950/95 z-50 hidden flex-col items-center justify-between p-6 text-white backdrop-blur-sm">
        <div class="w-full max-w-md flex items-center justify-between">
            <div>
                <span class="text-[10px] font-bold uppercase tracking-widest text-emerald-400">Layar Proyeksi Server Instansi</span>
                <h3 id="fs-session-name" class="text-lg font-extrabold">-</h3>
            </div>
            <button onclick="closeFullscreenQR()" class="w-10 h-10 rounded-2xl bg-slate-800 hover:bg-slate-700 text-white flex items-center justify-center transition">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <div class="text-center my-auto">
            <div class="bg-white p-6 rounded-3xl shadow-2xl inline-block border-4 border-emerald-500">
                <div id="fs-qrcode-canvas"></div>
            </div>
            <p id="fs-session-meta" class="text-sm text-slate-300 mt-4 font-medium">-</p>
            <div class="mt-3 inline-flex items-center gap-2 px-4 py-1.5 rounded-full bg-slate-900 border border-slate-800 text-xs text-emerald-400 font-mono">
                <i class="fa-solid fa-qrcode"></i>
                <span>QR Statis Berlaku Sesuai Jadwal • Hadir: <strong id="fs-live-count">0</strong></span>
            </div>
        </div>

        <button onclick="closeFullscreenQR()" class="w-full max-w-md py-3.5 bg-slate-800 hover:bg-slate-700 text-white text-xs font-bold rounded-2xl transition">
            Tutup Layar Penuh
        </button>
    </div>

    <!-- MODAL INPUT MANUAL ADMIN -->
    <div id="manual-entry-modal" class="fixed inset-0 bg-slate-900/70 z-50 hidden items-end sm:items-center justify-center p-4 backdrop-blur-xs">
        <div class="bg-white w-full max-w-md rounded-3xl p-5 shadow-2xl">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-base font-extrabold text-slate-900">Input Kehadiran Manual (Admin)</h3>
                <button onclick="closeManualEntryModal()" class="w-8 h-8 rounded-full bg-slate-100 text-slate-600 flex items-center justify-center">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <form onsubmit="submitManualEntry(event)" class="space-y-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">PIN Admin *</label>
                    <input type="password" id="manual-admin-pin" required inputmode="numeric" class="w-full px-3.5 py-2.5 bg-amber-50 border border-amber-200 rounded-2xl text-xs font-mono" placeholder="Masukkan PIN Admin">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Lengkap *</label>
                    <input type="text" id="manual-nama" required class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Ruangan / Unit *</label>
                    <input type="text" id="manual-unit" required class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs" placeholder="Contoh: Ruang Rapat / Unit Keuangan">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Status *</label>
                    <select id="manual-status" class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-2xl text-xs font-semibold">
                        <option value="Hadir">Hadir</option>
                        <option value="Dinas Luar">Dinas Luar (DL)</option>
                        <option value="Izin">Izin Resmi</option>
                        <option value="Sakit">Sakit</option>
                    </select>
                </div>
                <div class="pt-2 flex gap-2">
                    <button type="button" onclick="closeManualEntryModal()" class="flex-1 py-2.5 bg-slate-100 text-slate-700 text-xs font-bold rounded-2xl">Batal</button>
                    <button type="submit" class="flex-1 py-2.5 bg-slate-900 text-white text-xs font-bold rounded-2xl">Simpan ke Server</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- CLIENT JAVASCRIPT                          -->
    <!-- ========================================== -->
    <script>
        const STORAGE_KEYS = {
            PROFILE: 'eapel_instansi_profile_v1',
            DEVICE_ID: 'eapel_instansi_device_v1'
        };

        let serverState = null;
        let attendanceRecords = [];
        let scheduleTasks = [];
        let verifiedAdminPin = null;
        let lastRenderedQrSig = '';
        let capturedAdminCoords = null;

        // Scanner
        let html5QrCode = null;
        let isScanning = false;
        let currentFacingMode = 'environment';

        window.addEventListener('DOMContentLoaded', async () => {
            ensureDeviceId();
            loadParticipantProfile();
            await syncServerState(true);

            // Polling sinkronisasi otomatis ke server setiap 3 detik
            setInterval(() => syncServerState(false), 3000);
        });

        function ensureDeviceId() {
            let devId = localStorage.getItem(STORAGE_KEYS.DEVICE_ID);
            if (!devId) {
                devId = 'DEV-' + Math.random().toString(36).substring(2, 8).toUpperCase();
                localStorage.setItem(STORAGE_KEYS.DEVICE_ID, devId);
            }
            document.getElementById('display-device-id').textContent = devId;
            return devId;
        }

        // --- FORMAT JAM 24 JAM (HH:MM) ---
        function formatJam24(val, fallback = '00:00') {
            if (!val) return fallback;
            const s = String(val).trim();
            const m24 = s.match(/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/);
            if (m24) return `${String(m24[1]).padStart(2, '0')}:${m24[2]}`;
            const m12 = s.match(/^(0?\d|1[0-2]):([0-5]\d)\s*(AM|PM)$/i);
            if (m12) {
                let h = parseInt(m12[1], 10);
                const mer = m12[3].toUpperCase();
                if (mer === 'AM') { if (h === 12) h = 0; }
                else { if (h < 12) h += 12; }
                return `${String(h).padStart(2, '0')}:${m12[2]}`;
            }
            return s.slice(0, 5) || fallback;
        }

        // --- SINKRONISASI REAL-TIME DENGAN SERVER INSTANSI ---
        async function syncServerState(isInitial = false) {
            try {
                const pinQuery = verifiedAdminPin ? `&admin_pin=${encodeURIComponent(verifiedAdminPin)}` : '';
                const res = await fetch(`?api=state${pinQuery}`, { cache: 'no-store' });
                const data = await res.json();
                if (!data.ok) return;

                serverState = data;
                attendanceRecords = data.records || [];
                scheduleTasks = data.schedules || [];

                // Update Jam Server (24 jam)
                document.getElementById('live-clock').textContent = data.server_clock + ' WIB';
                document.getElementById('live-date').textContent = data.server_date;

                const s = data.session;
                const schedWin = data.active_schedule_window || {};
                const isActiveWin = Boolean(data.qr_window_active);
                const startT = schedWin.start_time ? formatJam24(schedWin.start_time) : '';
                const endT = schedWin.end_time ? formatJam24(schedWin.end_time) : '';

                const meta = isActiveWin && startT && endT
                    ? `${s.location} • Jadwal: ${startT}–${endT}`
                    : `${s.location} • Di Luar Jadwal`;
                const scanInfoText = isActiveWin && startT && endT
                    ? `${s.name} (${s.location} • Berlaku ${startT}–${endT} WIB)`
                    : `${s.name} (${s.location} • Tidak ada jadwal aktif saat ini)`;
                const rekapSummaryText = isActiveWin && startT && endT
                    ? `${s.name} (${s.session_date}) • Jam Berlaku QR: ${startT}–${endT} WIB`
                    : `${s.name} (${s.session_date}) • Di Luar Jadwal Task Scheduler`;

                document.getElementById('display-session-name').textContent = s.name;
                document.getElementById('display-session-meta').textContent = meta;
                document.getElementById('fs-session-name').textContent = s.name;
                document.getElementById('fs-session-meta').textContent = isActiveWin && startT && endT
                    ? `${meta} • Berlaku ${startT}–${endT}`
                    : meta;
                document.getElementById('display-session-uid').textContent = s.session_uid;
                document.getElementById('scan-active-session-info').textContent = scanInfoText;
                document.getElementById('rekap-session-summary').textContent = rekapSummaryText;

                // Sinkronkan status GPS Admin jika ada di server
                if (!capturedAdminCoords && s.geofence_lat !== null && s.geofence_lng !== null) {
                    capturedAdminCoords = { lat: Number(s.geofence_lat), lng: Number(s.geofence_lng) };
                }
                const radiusSelect = document.getElementById('input-geofence-radius');
                if (radiusSelect && s.geofence_radius && document.activeElement !== radiusSelect) {
                    radiusSelect.value = String(s.geofence_radius);
                }
                updateAdminGpsStatusUI();

                // Status jam berlaku QR statis mengikuti jadwal Task Scheduler aktif
                const windowBadge = document.getElementById('qr-window-status-badge');
                const windowText = document.getElementById('qr-active-window-text');
                if (isActiveWin && startT && endT) {
                    windowBadge.textContent = 'JADWAL AKTIF';
                    windowBadge.className = 'font-mono text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800';
                    windowText.className = 'text-[11px] font-mono text-emerald-900 bg-emerald-50/80 border border-emerald-200/80 rounded-xl px-2.5 py-1.5';
                    windowText.textContent = `Jadwal Aktif: ${startT} – ${endT} WIB`;
                } else {
                    windowBadge.textContent = 'DI LUAR JADWAL';
                    windowBadge.className = 'font-mono text-[10px] font-bold px-2 py-0.5 rounded-full bg-rose-100 text-rose-700';
                    windowText.className = 'text-[11px] font-mono text-rose-800 bg-rose-50 border border-rose-200 rounded-xl px-2.5 py-1.5';
                    windowText.textContent = 'Tidak ada jadwal Task Scheduler aktif saat ini';
                }

                // Badge GPS wajib pada tab scan
                const gpsBadge = document.getElementById('participant-gps-badge');
                if (s.geofence_lat !== null && s.geofence_lng !== null) {
                    gpsBadge.innerHTML = `<i class="fa-solid fa-location-dot text-sky-600 mr-1"></i>GPS Wajib ≤${s.geofence_radius}m`;
                } else {
                    gpsBadge.innerHTML = `<i class="fa-solid fa-location-dot text-sky-600 mr-1"></i>GPS: Wajib Aktif`;
                }
                gpsBadge.className = 'font-bold text-sky-700';

                // Status Auto-Scheduler
                const schedStatusText = document.getElementById('scheduler-status-text');
                const schedStatusPill = document.getElementById('scheduler-status-pill');
                if (data.scheduler && data.scheduler.active_task) {
                    const at = data.scheduler.active_task;
                    schedStatusText.textContent = `${at.name} (${formatJam24(at.open_time)}–${formatJam24(at.close_time)})`;
                    schedStatusPill.textContent = 'AKTIF';
                    schedStatusPill.className = 'shrink-0 text-[10px] font-mono font-bold px-2.5 py-1 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/40';
                } else {
                    schedStatusText.textContent = 'Tidak ada jadwal otomatis aktif saat ini';
                    schedStatusPill.textContent = 'STANDBY';
                    schedStatusPill.className = 'shrink-0 text-[10px] font-mono font-bold px-2.5 py-1 rounded-full bg-slate-800 text-slate-300 border border-slate-700';
                }

                // Render ulang QR statis hanya jika Admin terverifikasi dan payload tersedia
                const lockedCard = document.getElementById('qr-admin-locked-card');
                const displayCard = document.getElementById('qr-admin-display-card');
                if (verifiedAdminPin && data.admin_authorized && data.qr_token) {
                    lockedCard?.classList.add('hidden');
                    displayCard?.classList.remove('hidden');
                    const qrSigKey = `${data.qr_token.sid}|${data.qr_token.sig}|${data.qr_token.name}|${data.qr_token.start}|${data.qr_token.end}`;
                    if (qrSigKey !== lastRenderedQrSig) {
                        lastRenderedQrSig = qrSigKey;
                        renderQRFromServerToken(data.qr_token);
                    }
                } else {
                    lastRenderedQrSig = '';
                    lockedCard?.classList.remove('hidden');
                    displayCard?.classList.add('hidden');
                    document.getElementById('qrcode-canvas').innerHTML = '';
                    document.getElementById('fs-qrcode-canvas').innerHTML = '';
                }

                updateStats(data.stats);
                updateRekapAdminAccessUI(Boolean(data.admin_authorized));
                if (verifiedAdminPin && data.admin_authorized) {
                    renderScheduleTasksList();
                    renderAttendanceList();
                }
            } catch (e) {
                console.warn('Menunggu koneksi server...', e);
            }
        }

        function updateAdminGpsStatusUI() {
            const statusEl = document.getElementById('admin-gps-status');
            if (!statusEl) return;
            if (capturedAdminCoords && typeof capturedAdminCoords.lat === 'number' && typeof capturedAdminCoords.lng === 'number') {
                statusEl.innerHTML = `<span class="text-emerald-700 font-bold">✓ Terkunci:</span> ${capturedAdminCoords.lat.toFixed(6)}, ${capturedAdminCoords.lng.toFixed(6)}`;
            } else {
                statusEl.textContent = 'Titik GPS Apel: Belum dikunci (GPS tetap wajib aktif saat scan)';
            }
        }

        function captureAdminGPS() {
            if (!navigator.geolocation) {
                showToast('GPS Tidak Didukung', 'Browser ini tidak mendukung Geolocation API.', 'error');
                return;
            }
            const statusEl = document.getElementById('admin-gps-status');
            if (statusEl) statusEl.textContent = 'Mengambil koordinat GPS saat ini...';

            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    capturedAdminCoords = {
                        lat: Number(pos.coords.latitude.toFixed(6)),
                        lng: Number(pos.coords.longitude.toFixed(6))
                    };
                    updateAdminGpsStatusUI();
                    showToast('Koordinat GPS Diambil', `Titik ${capturedAdminCoords.lat}, ${capturedAdminCoords.lng} siap disimpan ke server.`);
                },
                () => {
                    updateAdminGpsStatusUI();
                    showToast('Izin GPS Ditolak', 'Aktifkan izin lokasi di browser untuk mengunci titik GPS apel.', 'warning');
                },
                { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
            );
        }

        function renderQRFromServerToken(tokenObj) {
            const str = JSON.stringify(tokenObj);

            const box = document.getElementById('qrcode-canvas');
            box.innerHTML = '';
            new QRCode(box, {
                text: str,
                width: 190,
                height: 190,
                colorDark: '#0f172a',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });

            const fsBox = document.getElementById('fs-qrcode-canvas');
            fsBox.innerHTML = '';
            new QRCode(fsBox, {
                text: str,
                width: 240,
                height: 240,
                colorDark: '#0f172a',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });
        }

        // --- NAVIGASI TAB ---
        function switchTab(tabName) {
            if (tabName !== 'scan' && isScanning) stopScanner();

            ['admin', 'scan', 'rekap'].forEach(t => {
                document.getElementById(`tab-${t}`).classList.add('hidden');
                const btn = document.getElementById(`nav-${t}`);
                if (t !== 'scan') {
                    btn.classList.remove('text-slate-900', 'bg-slate-100');
                    btn.classList.add('text-slate-400');
                }
            });

            document.getElementById(`tab-${tabName}`).classList.remove('hidden');
            const active = document.getElementById(`nav-${tabName}`);
            if (tabName !== 'scan') {
                active.classList.remove('text-slate-400');
                active.classList.add('text-slate-900', 'bg-slate-100');
            }
        }

        // --- TOAST ---
        let toastTimer;
        function showToast(title, message, type = 'success') {
            const c = document.getElementById('toast-container');
            const icon = document.getElementById('toast-icon');
            document.getElementById('toast-title').textContent = title;
            document.getElementById('toast-message').textContent = message;

            icon.className = 'text-lg fa-solid ' + (
                type === 'success' ? 'fa-circle-check text-emerald-400' :
                type === 'warning' ? 'fa-triangle-exclamation text-amber-400' :
                'fa-circle-xmark text-rose-400'
            );

            c.classList.remove('opacity-0', '-translate-y-4');
            c.classList.add('opacity-100', 'translate-y-0');
            clearTimeout(toastTimer);
            toastTimer = setTimeout(() => {
                c.classList.remove('opacity-100', 'translate-y-0');
                c.classList.add('opacity-0', '-translate-y-4');
            }, 4000);
        }

        // --- PROFIL PESERTA ---
        function loadParticipantProfile() {
            try {
                const p = JSON.parse(localStorage.getItem(STORAGE_KEYS.PROFILE) || '{}');
                document.getElementById('peserta-nama').value = p.nama || '';
                document.getElementById('peserta-unit').value = p.unit || '';
                if (p.nama && p.unit) document.getElementById('profile-saved-badge').classList.remove('hidden');
            } catch (e) {}
        }

        function saveParticipantProfile() {
            const nama = document.getElementById('peserta-nama').value.trim();
            const unit = document.getElementById('peserta-unit').value.trim();
            localStorage.setItem(STORAGE_KEYS.PROFILE, JSON.stringify({ nama, unit }));
            document.getElementById('profile-saved-badge').classList.toggle('hidden', !(nama && unit));
        }

        function downloadQRCode() {
            if (!verifiedAdminPin || !serverState?.admin_authorized) {
                showToast('Khusus Admin', 'Buka kunci PIN Admin terlebih dahulu untuk mengunduh QR Code.', 'warning');
                return;
            }
            const canvas = document.querySelector('#qrcode-canvas canvas');
            if (!canvas) {
                showToast('QR Belum Siap', 'QR Code belum dirender di layar.', 'warning');
                return;
            }
            const sName = serverState?.session?.name || 'Apel';
            const sUid = serverState?.session?.session_uid || 'SESI';
            const exportCanvas = document.createElement('canvas');
            const pad = 32;
            exportCanvas.width = canvas.width + pad * 2;
            exportCanvas.height = canvas.height + pad * 2 + 44;
            const ctx = exportCanvas.getContext('2d');

            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, exportCanvas.width, exportCanvas.height);
            ctx.drawImage(canvas, pad, pad);

            ctx.fillStyle = '#0f172a';
            ctx.font = 'bold 14px Inter, sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(`${sName} (${sUid})`, exportCanvas.width / 2, canvas.height + pad + 24);

            const link = document.createElement('a');
            link.download = `QR_${sName.replace(/\s+/g, '_')}_${sUid}.png`;
            link.href = exportCanvas.toDataURL('image/png');
            link.click();
            showToast('QR Diunduh', 'File PNG QR Code berhasil diunduh.');
        }

        // --- SCANNER KAMERA & SUBMIT KE SERVER ---
        async function startScanner() {
            const nama = document.getElementById('peserta-nama').value.trim();
            const unit = document.getElementById('peserta-unit').value.trim();

            if (!nama || !unit) {
                showToast('Data Belum Lengkap', 'Isi Nama dan Ruangan / Unit terlebih dahulu.', 'warning');
                return;
            }

            try {
                if (!html5QrCode) html5QrCode = new Html5Qrcode('qr-reader');
                document.getElementById('camera-placeholder').classList.add('hidden');
                document.getElementById('camera-controls').classList.remove('hidden');
                document.getElementById('btn-switch-camera').classList.remove('hidden');

                await html5QrCode.start(
                    { facingMode: currentFacingMode },
                    { fps: 10, qrbox: { width: 210, height: 210 } },
                    (decodedText) => {
                        stopScanner();
                        submitScanToServer(decodedText);
                    },
                    () => {}
                );
                isScanning = true;
            } catch (err) {
                document.getElementById('camera-placeholder').classList.remove('hidden');
                document.getElementById('camera-controls').classList.add('hidden');
                showToast('Kamera Tidak Tersedia', 'Pastikan website diakses via HTTPS dan izin kamera aktif.', 'error');
            }
        }

        async function stopScanner() {
            if (html5QrCode && isScanning) {
                try { await html5QrCode.stop(); } catch (e) {}
            }
            isScanning = false;
            document.getElementById('camera-placeholder').classList.remove('hidden');
            document.getElementById('camera-controls').classList.add('hidden');
            document.getElementById('btn-switch-camera').classList.add('hidden');
        }

        async function switchCamera() {
            currentFacingMode = currentFacingMode === 'environment' ? 'user' : 'environment';
            if (isScanning) {
                await stopScanner();
                startScanner();
            }
        }

        function getGPSCoordinates() {
            return new Promise((resolve, reject) => {
                if (!navigator.geolocation) return reject(new Error('No GPS'));
                navigator.geolocation.getCurrentPosition(
                    (pos) => resolve({ lat: pos.coords.latitude, lng: pos.coords.longitude }),
                    (err) => reject(err),
                    { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
                );
            });
        }

        async function submitScanToServer(rawQrText) {
            let parsedQr;
            try {
                parsedQr = JSON.parse(rawQrText);
            } catch (e) {
                showToast('QR Tidak Valid', 'QR Code bukan format resmi server instansi.', 'error');
                return;
            }

            const nama = document.getElementById('peserta-nama').value.trim();
            const unit = document.getElementById('peserta-unit').value.trim();
            const deviceId = ensureDeviceId();

            let userLat = null, userLng = null;
            try {
                showToast('Verifikasi GPS Wajib...', 'Mengambil koordinat lokasi GPS Anda.', 'warning');
                const coords = await getGPSCoordinates();
                userLat = coords.lat;
                userLng = coords.lng;
            } catch (e) {
                showToast('GPS Wajib Aktif', 'Absensi wajib mengaktifkan izin lokasi GPS pada browser Anda.', 'error');
                return;
            }

            try {
                const res = await fetch('?api=scan_attendance', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        nama,
                        unit,
                        device_id: deviceId,
                        qr_payload: parsedQr,
                        user_lat: userLat,
                        user_lng: userLng
                    })
                });
                const result = await res.json();

                if (result.ok) {
                    showToast('Absensi Berhasil!', result.message, 'success');
                    displayReceiptCard(result.record);
                    await syncServerState(false);
                } else {
                    showToast('Absensi Ditolak Server', result.message, result.already_recorded ? 'warning' : 'error');
                    if (result.record) displayReceiptCard(result.record);
                }
            } catch (err) {
                showToast('Gangguan Jaringan', 'Gagal mengirim data absensi ke server instansi.', 'error');
            }
        }

        function displayReceiptCard(rec) {
            const card = document.getElementById('attendance-receipt-card');
            card.classList.remove('hidden');
            document.getElementById('receipt-name').textContent = rec.nama;
            document.getElementById('receipt-unit').textContent = rec.unit;
            document.getElementById('receipt-session').textContent = rec.session_name;
            document.getElementById('receipt-timestamp').textContent = `${rec.scan_time} WIB`;
            document.getElementById('receipt-security').textContent = rec.security_note || 'Server Verified';
            document.getElementById('receipt-id').textContent = `#${rec.record_code}`;
            document.getElementById('receipt-status-badge').textContent = rec.status;
        }

        // --- KONTROL ADMIN / KOMANDAN ---
        async function unlockAdminPanel(customPin = null) {
            const pin = (customPin !== null ? customPin : document.getElementById('input-admin-pin-login').value).trim();
            if (!pin) return false;

            const res = await fetch('?api=verify_admin', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ admin_pin: pin })
            });
            const data = await res.json();
            if (data.ok) {
                verifiedAdminPin = pin;
                document.getElementById('admin-unlock-box').classList.add('hidden');
                document.getElementById('session-form').classList.remove('hidden');
                document.getElementById('auto-scheduler-panel').classList.remove('hidden');
                const badge = document.getElementById('admin-lock-badge');
                badge.innerHTML = '<i class="fa-solid fa-lock-open mr-1"></i>Terbuka';
                badge.className = 'text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800';
                showToast('Akses Dibuka', data.message);
                await syncServerState(false);
                return true;
            } else {
                showToast('Akses Ditolak', data.message, 'error');
                return false;
            }
        }

        async function submitSessionUpdate(e) {
            e.preventDefault();
            if (!verifiedAdminPin) return;

            const newPin = document.getElementById('input-new-admin-pin').value.trim();
            const geoRadius = parseInt(document.getElementById('input-geofence-radius')?.value || '100', 10);

            const res = await fetch('?api=update_session', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    admin_pin: verifiedAdminPin,
                    new_admin_pin: newPin,
                    geofence_enabled: 1,
                    geofence_lat: capturedAdminCoords ? capturedAdminCoords.lat : null,
                    geofence_lng: capturedAdminCoords ? capturedAdminCoords.lng : null,
                    geofence_radius: geoRadius
                })
            });
            const data = await res.json();
            if (data.ok) {
                if (newPin.length >= 4) {
                    verifiedAdminPin = newPin;
                    document.getElementById('input-new-admin-pin').value = '';
                }
                showToast('Server Diperbarui', data.message);
                await syncServerState(false);
            } else {
                showToast('Gagal Menyimpan', data.message, 'error');
            }
        }

        // --- SKENARIO JADWAL OTOMATIS (TASK SCHEDULER) ---
        function resetScheduleTaskForm() {
            document.getElementById('schedule-task-id').value = '';
            document.getElementById('schedule-name').value = '';
            document.getElementById('schedule-location').value = serverState?.session?.location || 'Lapangan Utama Instansi';
            document.getElementById('schedule-open-time').value = '06:30';
            document.getElementById('schedule-close-time').value = '09:30';
            document.getElementById('schedule-auto-new').checked = true;
            document.querySelectorAll('.schedule-day-chk').forEach(chk => {
                chk.checked = ['1', '2', '3', '4', '5'].includes(chk.value);
            });
            document.getElementById('schedule-submit-btn').textContent = 'Simpan Skenario';
        }

        function editScheduleTask(id) {
            const task = scheduleTasks.find(t => Number(t.id) === Number(id));
            if (!task) return;
            document.getElementById('schedule-task-id').value = task.id;
            document.getElementById('schedule-name').value = task.name;
            document.getElementById('schedule-location').value = task.location;
            document.getElementById('schedule-open-time').value = formatJam24(task.open_time, '06:30');
            document.getElementById('schedule-close-time').value = formatJam24(task.close_time, '09:30');
            document.getElementById('schedule-auto-new').checked = Number(task.auto_new_session) === 1;

            const activeDays = String(task.days_of_week || '').split(',').map(d => d.trim());
            document.querySelectorAll('.schedule-day-chk').forEach(chk => {
                chk.checked = activeDays.includes(chk.value);
            });

            document.getElementById('schedule-submit-btn').textContent = 'Update Skenario';
        }

        async function submitScheduleTask(e) {
            e.preventDefault();
            if (!verifiedAdminPin) return;

            const selectedDays = Array.from(document.querySelectorAll('.schedule-day-chk:checked')).map(c => c.value);
            if (selectedDays.length === 0) {
                showToast('Pilih Hari Aktif', 'Pilih minimal 1 hari aktif untuk skenario jadwal.', 'warning');
                return;
            }

            const payload = {
                admin_pin: verifiedAdminPin,
                id: document.getElementById('schedule-task-id').value || 0,
                name: document.getElementById('schedule-name').value.trim(),
                location: document.getElementById('schedule-location').value.trim(),
                days_of_week: selectedDays,
                open_time: formatJam24(document.getElementById('schedule-open-time').value, '06:30'),
                close_time: formatJam24(document.getElementById('schedule-close-time').value, '09:30'),
                qr_interval: 7200,
                auto_new_session: document.getElementById('schedule-auto-new').checked ? 1 : 0,
                enabled: 1
            };

            const res = await fetch('?api=save_schedule', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (data.ok) {
                showToast('Task Scheduler Tersimpan', data.message);
                resetScheduleTaskForm();
                await syncServerState(false);
            } else {
                showToast('Gagal Menyimpan Jadwal', data.message, 'error');
            }
        }

        async function toggleScheduleTask(id, enabled) {
            if (!verifiedAdminPin) return;
            const res = await fetch('?api=toggle_schedule', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ admin_pin: verifiedAdminPin, id, enabled: enabled ? 1 : 0 })
            });
            const data = await res.json();
            if (data.ok) {
                showToast('Status Jadwal', data.message);
                await syncServerState(false);
            } else {
                showToast('Gagal', data.message, 'error');
            }
        }

        async function deleteScheduleTask(id) {
            if (!verifiedAdminPin) return;
            const res = await fetch('?api=delete_schedule', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ admin_pin: verifiedAdminPin, id })
            });
            const data = await res.json();
            if (data.ok) {
                showToast('Jadwal Dihapus', data.message);
                await syncServerState(false);
            } else {
                showToast('Gagal', data.message, 'error');
            }
        }

        function formatDaysLabel(daysCsv) {
            const names = { '1': 'Sen', '2': 'Sel', '3': 'Rab', '4': 'Kam', '5': 'Jum', '6': 'Sab', '7': 'Min' };
            const arr = String(daysCsv || '').split(',').map(d => d.trim()).filter(Boolean);
            if (!arr.length) return '-';
            if (arr.join(',') === '1,2,3,4,5') return 'Sen–Jum';
            if (arr.join(',') === '1,2,3,4,5,6,7') return 'Setiap Hari';
            return arr.map(d => names[d] || d).join(', ');
        }

        function renderScheduleTasksList() {
            const container = document.getElementById('schedule-tasks-list');
            if (!container) return;

            if (!scheduleTasks.length) {
                container.innerHTML = `<div class="p-3 rounded-2xl border border-dashed border-slate-200 text-center text-[11px] text-slate-400">Belum ada skenario jadwal otomatis.</div>`;
                return;
            }

            const activeTaskId = serverState?.scheduler?.active_task ? Number(serverState.scheduler.active_task.id) : -1;

            container.innerHTML = scheduleTasks.map(t => {
                const isEnabled = Number(t.enabled) === 1;
                const isRunningNow = isEnabled && Number(t.id) === activeTaskId;
                return `
                    <div class="p-3 rounded-2xl border ${isRunningNow ? 'bg-emerald-50/60 border-emerald-300' : 'bg-white border-slate-200/80'} flex items-center justify-between gap-2">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5">
                                <span class="text-xs font-bold text-slate-900 truncate">${escapeHtml(t.name)}</span>
                                ${isRunningNow ? '<span class="text-[9px] font-bold px-1.5 py-0.5 rounded-full bg-emerald-600 text-white">BERJALAN</span>' : (!isEnabled ? '<span class="text-[9px] font-semibold px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500">JEDA</span>' : '')}
                            </div>
                            <p class="text-[10px] text-slate-600 font-mono mt-0.5">Buka ${formatJam24(t.open_time)} • Tutup ${formatJam24(t.close_time)}</p>
                            <p class="text-[10px] text-slate-400 mt-0.5">${escapeHtml(formatDaysLabel(t.days_of_week))} • ${escapeHtml(t.location)}</p>
                        </div>
                        <div class="flex items-center gap-1 shrink-0">
                            <button type="button" onclick="toggleScheduleTask(${t.id}, ${isEnabled ? 0 : 1})" class="p-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px]" title="${isEnabled ? 'Jeda' : 'Aktifkan'}">
                                <i class="fa-solid ${isEnabled ? 'fa-pause' : 'fa-play'}"></i>
                            </button>
                            <button type="button" onclick="editScheduleTask(${t.id})" class="p-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px]" title="Edit">
                                <i class="fa-solid fa-pen"></i>
                            </button>
                            <button type="button" onclick="deleteScheduleTask(${t.id})" class="p-1.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 text-[11px]" title="Hapus">
                                <i class="fa-solid fa-trash"></i>
                            </button>
                        </div>
                    </div>
                `;
            }).join('');
        }

        function openFullscreenQR() {
            if (!verifiedAdminPin || !serverState?.admin_authorized) {
                showToast('Khusus Admin', 'Buka kunci PIN Admin terlebih dahulu untuk layar proyeksi QR.', 'warning');
                return;
            }
            document.getElementById('fullscreen-qr-modal').classList.remove('hidden');
            document.getElementById('fullscreen-qr-modal').classList.add('flex');
        }

        function closeFullscreenQR() {
            document.getElementById('fullscreen-qr-modal').classList.add('hidden');
            document.getElementById('fullscreen-qr-modal').classList.remove('flex');
        }

        // --- REKAP, EXPORT & LAPORAN ---
        function updateRekapAdminAccessUI(isAuthorized) {
            const lockedNotice = document.getElementById('rekap-admin-locked-notice');
            const adminPanel = document.getElementById('rekap-admin-panel');
            if (!lockedNotice || !adminPanel) return;

            if (isAuthorized && verifiedAdminPin) {
                lockedNotice.classList.add('hidden');
                adminPanel.classList.remove('hidden');
            } else {
                lockedNotice.classList.remove('hidden');
                adminPanel.classList.add('hidden');
            }
        }

        async function openRekapAdminUnlock() {
            const pin = prompt('Masukkan PIN Admin / Komandan untuk membuka menu Export, Input Manual & Hapus:');
            if (!pin) return;
            await unlockAdminPanel(pin);
        }

        function updateStats(serverStats = null) {
            const total = serverStats ? Number(serverStats.total || 0) : attendanceRecords.length;
            const hadir = serverStats ? Number(serverStats.ontime || 0) : attendanceRecords.filter(r => ['Hadir', 'Hadir Tepat Waktu', 'Terlambat'].includes(r.status)).length;
            const other = serverStats ? Number(serverStats.late_or_other || 0) : Math.max(0, total - hadir);

            document.getElementById('stat-total').textContent = total;
            document.getElementById('stat-ontime').textContent = hadir;
            document.getElementById('stat-late').textContent = other;
            document.getElementById('nav-badge-count').textContent = total;
            document.getElementById('fs-live-count').textContent = total;
        }

        function renderAttendanceList() {
            const container = document.getElementById('attendance-list-container');
            if (!verifiedAdminPin) {
                container.innerHTML = '';
                return;
            }
            const q = document.getElementById('search-attendance').value.toLowerCase().trim();
            const filtered = attendanceRecords.filter(r =>
                r.nama.toLowerCase().includes(q) ||
                r.unit.toLowerCase().includes(q)
            );

            document.getElementById('filtered-count').textContent = filtered.length;

            if (filtered.length === 0) {
                container.innerHTML = `<div class="bg-white rounded-3xl p-8 text-center border border-slate-200 text-xs text-slate-400">Belum ada data kehadiran di server.</div>`;
                return;
            }

            container.innerHTML = filtered.map(r => {
                const badge = ['Hadir', 'Hadir Tepat Waktu', 'Terlambat'].includes(r.status)
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : 'bg-sky-50 text-sky-700 border-sky-200';

                return `
                    <div class="bg-white p-3.5 rounded-2xl border border-slate-200/80 shadow-xs flex items-center justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <h4 class="text-xs font-bold text-slate-900 truncate">${escapeHtml(r.nama)}</h4>
                            <p class="text-[11px] text-slate-600 font-medium truncate mt-0.5"><i class="fa-solid fa-door-open text-slate-400 mr-1"></i>${escapeHtml(r.unit)}</p>
                            <p class="text-[10px] text-slate-400 mt-1">${r.scan_time} WIB • ${escapeHtml(r.session_name)}</p>
                        </div>
                        <div class="flex flex-col items-end gap-1.5 shrink-0">
                            <span class="px-2.5 py-1 rounded-full text-[10px] font-bold border ${badge}">${escapeHtml(r.status)}</span>
                            <button onclick="deleteServerRecord(${r.id})" class="text-[10px] text-slate-400 hover:text-rose-600 px-1" title="Hapus"><i class="fa-solid fa-trash"></i></button>
                        </div>
                    </div>
                `;
            }).join('');
        }

        function openManualEntryModal() {
            if (!verifiedAdminPin) {
                showToast('Khusus Admin', 'Buka mode Admin terlebih dahulu untuk input manual.', 'warning');
                return;
            }
            document.getElementById('manual-entry-modal').classList.remove('hidden');
            document.getElementById('manual-entry-modal').classList.add('flex');
            document.getElementById('manual-admin-pin').value = verifiedAdminPin;
        }

        function closeManualEntryModal() {
            document.getElementById('manual-entry-modal').classList.add('hidden');
            document.getElementById('manual-entry-modal').classList.remove('flex');
        }

        async function submitManualEntry(e) {
            e.preventDefault();
            const res = await fetch('?api=manual_entry', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    admin_pin: document.getElementById('manual-admin-pin').value.trim(),
                    nama: document.getElementById('manual-nama').value.trim(),
                    unit: document.getElementById('manual-unit').value.trim(),
                    status: document.getElementById('manual-status').value
                })
            });
            const data = await res.json();
            if (data.ok) {
                showToast('Tersimpan', data.message);
                closeManualEntryModal();
                e.target.reset();
                await syncServerState(false);
            } else {
                showToast('Gagal', data.message, 'error');
            }
        }

        async function deleteServerRecord(id) {
            const pin = verifiedAdminPin || prompt('Masukkan PIN Admin untuk menghapus data:');
            if (!pin) return;
            const res = await fetch('?api=delete_record', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ admin_pin: pin, id })
            });
            const data = await res.json();
            if (data.ok) {
                showToast('Dihapus', data.message);
                await syncServerState(false);
            } else {
                showToast('Ditolak', data.message, 'error');
            }
        }

        async function resetServerRecords() {
            const pin = verifiedAdminPin || prompt('Masukkan PIN Admin untuk mengosongkan seluruh rekap server:');
            if (!pin) return;
            const res = await fetch('?api=reset_records', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ admin_pin: pin })
            });
            const data = await res.json();
            if (data.ok) {
                showToast('Database Dikosongkan', data.message);
                await syncServerState(false);
            } else {
                showToast('Ditolak', data.message, 'error');
            }
        }

        async function purgeOldSixMonthRecords() {
            const pin = verifiedAdminPin || prompt('Masukkan PIN Admin untuk menghapus data kehadiran > 6 bulan:');
            if (!pin) return;
            const res = await fetch('?api=purge_six_months', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ admin_pin: pin })
            });
            const data = await res.json();
            if (data.ok) {
                showToast('Retensi 6 Bulan', data.message);
                await syncServerState(false);
            } else {
                showToast('Ditolak', data.message, 'error');
            }
        }

        function exportToCSV() {
            if (!verifiedAdminPin) {
                showToast('Khusus Admin', 'Export CSV hanya tersedia untuk Admin.', 'warning');
                return;
            }
            if (!attendanceRecords.length) {
                showToast('Data Kosong', 'Belum ada data untuk diekspor.', 'warning');
                return;
            }
            const headers = ['No', 'Kode', 'Tanggal', 'Sesi Apel', 'Nama', 'Ruangan / Unit', 'Waktu', 'Status', 'Metode', 'IP'];
            const rows = attendanceRecords.map((r, i) => [
                i + 1, r.record_code, r.session_date, `"${r.session_name}"`, `"${r.nama}"`,
                `"${r.unit}"`, r.scan_time, `"${r.status}"`, r.method, r.ip_address
            ]);
            const csv = '\uFEFF' + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = `Rekap_Apel_Instansi_${serverState?.server_date || 'export'}.csv`;
            a.click();
            showToast('Export CSV Berhasil', 'File siap dibuka di Excel.');
        }

        function copyWhatsAppReport() {
            if (!verifiedAdminPin) {
                showToast('Khusus Admin', 'Laporan WA detail hanya tersedia untuk Admin.', 'warning');
                return;
            }
            const s = serverState?.session || {};
            const total = attendanceRecords.length;
            const hadir = attendanceRecords.filter(r => ['Hadir', 'Hadir Tepat Waktu', 'Terlambat'].includes(r.status)).length;
            const lain = Math.max(0, total - hadir);

            let text = `*LAPORAN ABSENSI ${(s.name || 'APEL').toUpperCase()}*\n`;
            text += `📅 Tanggal: ${s.session_date || '-'}\n`;
            text += `📍 Lokasi: ${s.location || '-'}\n\n`;
            text += `*REKAPITULASI:*\n• Total: ${total} Personil\n• Hadir: ${hadir}\n• Izin/Sakit/DL: ${lain}\n\n`;
            text += `*DAFTAR KEHADIRAN:*\n`;
            attendanceRecords.forEach((r, i) => {
                text += `${i + 1}. ${r.nama} (${r.unit}) — ${r.status} [${r.scan_time}]\n`;
            });

            const ta = document.createElement('textarea');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            showToast('Laporan Disalin', 'Siap ditempel (Paste) ke grup WhatsApp instansi.');
        }

        function escapeHtml(str) {
            const d = document.createElement('div');
            d.textContent = str ?? '';
            return d.innerHTML;
        }
    </script>
</body>
</html>