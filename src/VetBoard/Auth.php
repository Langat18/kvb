<?php

declare(strict_types=1);

namespace VetBoard;

class Auth
{
    /**
     * Structural permission dependencies. If a role holds the key permission,
     * it automatically also holds each listed permission — regardless of
     * whether that permission is explicitly checked on the role's edit page.
     */
    private const PERMISSION_IMPLIES = [
        'create_events'              => ['view_events'],
        'manage_events'              => ['view_events'],
        'review_flagged_attendance'  => ['view_events'],
        'record_manual_attendance'   => ['view_events'],
        'print_attendance_register'  => ['view_events'],
        'edit_attendee_details'      => ['view_events'],
        'award_manual_points'        => ['view_events'],
        'reduce_points'              => ['view_events'],
        'verify_provider_points'     => ['view_events'],
        'delete_registrations'       => ['view_events'],
        'send_pms_points'            => ['view_events'],
    ];

    public static function startSession(): void
    {
        Csp::send();

        if (session_status() === PHP_SESSION_NONE) {
            // Secure by default: unless APP_ENV is explicitly "development",
            // errors are logged but never displayed to the browser. 
            $isProduction = ($_ENV['APP_ENV'] ?? 'production') !== 'development';

            error_reporting(E_ALL);
            ini_set('display_errors', $isProduction ? '0' : '1');
            ini_set('log_errors', '1');

            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'domain'   => '',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            session_start();
        }
    }

    public static function requireLogin(): void
    {
        if (empty($_SESSION['user_id'])) {
            header('Location: /login.php');
            exit;
        }
    }

    public static function requireRole(string ...$roles): void
    {
        self::requireLogin();
        $user = self::user();

        if (!in_array($user['role'], $roles, true)) {
            http_response_code(403);
            \VetBoard\ErrorPage::stop('Access denied.');
        }
    }

    public static function requirePermission(string $permissionKey): void
    {
        self::requireLogin();

        if (!self::can($permissionKey)) {
            http_response_code(403);
            \VetBoard\ErrorPage::stop('Access denied.');
        }
    }

    public static function can(string $permissionKey): bool
    {
        self::requireLogin();

        return in_array($permissionKey, $_SESSION['user_permissions'] ?? [], true);
    }

    public static function user(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }

        return [
            'id'    => $_SESSION['user_id'],
            'name'  => $_SESSION['user_name']  ?? '',
            'email' => $_SESSION['user_email'] ?? '',
            'role'  => $_SESSION['user_role']  ?? '',
            'role_label' => $_SESSION['user_role_label'] ?? '',
        ];
    }

    public static function login(array $staff): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id']    = $staff['id'];
        $_SESSION['user_name']  = $staff['name'];
        $_SESSION['user_email'] = $staff['email'];
        $_SESSION['user_role']  = $staff['role'];
        $_SESSION['user_role_label'] = $staff['role_label'] ?? $staff['role'];

        $roleModel = new Role();
        $roleRow   = $roleModel->findByKey($staff['role']);
        $rawPermissions = $roleRow ? $roleModel->getPermissionKeys((int) $roleRow['id']) : [];
        $_SESSION['user_permissions'] = self::expandPermissions($rawPermissions);

        $pdo  = Database::getInstance()->getPdo();
        $stmt = $pdo->prepare('UPDATE staff SET last_login_at = now() WHERE id = :id');
        $stmt->execute([':id' => $staff['id']]);
    }

    public static function refreshPermissions(): void
    {
        if (empty($_SESSION['user_role'])) {
            return;
        }

        $roleModel = new Role();
        $roleRow   = $roleModel->findByKey($_SESSION['user_role']);
        $rawPermissions = $roleRow ? $roleModel->getPermissionKeys((int) $roleRow['id']) : [];
        $_SESSION['user_permissions'] = self::expandPermissions($rawPermissions);
    }

    /**
     * Expands a raw list of granted permission keys to also include any
     * permissions implied by them, per PERMISSION_IMPLIES.
     */
    private static function expandPermissions(array $keys): array
    {
        $expanded = $keys;
        $changed  = true;

        while ($changed) {
            $changed = false;

            foreach ($expanded as $key) {
                foreach (self::PERMISSION_IMPLIES[$key] ?? [] as $implied) {
                    if (!in_array($implied, $expanded, true)) {
                        $expanded[]  = $implied;
                        $changed     = true;
                    }
                }
            }
        }

        return $expanded;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie('PHPSESSID', '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    public static function validateCsrf(string $token): bool
    {
        if (empty($_SESSION['csrf_token']) || empty($token)) {
            return false;
        }

        return hash_equals($_SESSION['csrf_token'], $token);
    }

    // Long-lived device identifier for public self-scan attendance, independent
    // of the login session. HttpOnly so page JS cannot read or clear it —
    // deliberately harder to bypass than the earlier localStorage-only check.
    public static function deviceId(): string
    {
        if (!empty($_COOKIE['vb_device_id']) && preg_match('/^[a-f0-9]{32}$/', $_COOKIE['vb_device_id'])) {
            return $_COOKIE['vb_device_id'];
        }

        $id = bin2hex(random_bytes(16));
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        setcookie('vb_device_id', $id, [
            'expires'  => time() + 60 * 60 * 24 * 365,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['vb_device_id'] = $id;

        return $id;
    }
}
