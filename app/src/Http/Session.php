<?php

declare(strict_types=1);

namespace App\Http;

use App\Security\RolePermissions;
use RuntimeException;

final class Session
{
    public static function start(string $name, bool $secure): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if (!session_start()) {
            throw new RuntimeException('Sitzung konnte nicht gestartet werden.');
        }
    }

    public static function csrfToken(): string
    {
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        return is_string($token) && isset($_SESSION['csrf_token']) && hash_equals((string) $_SESSION['csrf_token'], $token);
    }

    /** @param array<string,mixed> $user */
    public static function login(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => $user['id'],
            'username' => $user['username'],
            'displayName' => $user['display_name'],
            'role' => $user['role'],
            'preferredInterface' => $user['preferred_interface'] ?? null,
            // Stand der Anmeldedaten bei der Anmeldung; ein abweichender Wert beendet die Sitzung.
            'sessionVersion' => (int) ($user['session_version'] ?? 1),
        ];
        unset($_SESSION['csrf_token']);
    }

    /** @param array<string,mixed> $user */
    public static function refreshUser(array $user):void
    {
        if(!isset($_SESSION['user']))return;
        // Die Sitzungsversion bleibt die der Anmeldung (Vergleich in Application::handle).
        $_SESSION['user']=['id'=>$user['id'],'username'=>$user['username'],'displayName'=>$user['display_name'],'role'=>$user['role'],'preferredInterface'=>$user['preferred_interface']??null,
            'sessionVersion'=>(int)($_SESSION['user']['sessionVersion']??1)];
    }

    /** Nach eigener Passwortänderung bleibt die aktuelle Sitzung gültig, andere Sitzungen nicht. */
    public static function acceptSessionVersion(int $version): void
    {
        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            $_SESSION['user']['sessionVersion'] = $version;
        }
    }

    /**
     * Abmeldung: Sitzungsdaten leeren, Sitzung serverseitig zerstören und das Sitzungscookie im Browser löschen.
     *
     * Bei HTTP-Anfragen ist die Sitzung immer aktiv (index.php startet sie vor der Anwendung), die Header sind noch
     * nicht gesendet. Ohne aktive Sitzung – Konsole, Tests – gibt es weder eine serverseitige Sitzung noch ein
     * Cookie dieser Anfrage; dann werden nur die Daten geleert. Das Löschcookie trägt dieselben Attribute wie das
     * Sitzungscookie (einschließlich SameSite), damit der Browser es sicher ersetzt.
     */
    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $parameters = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $parameters['path'],
                'domain' => $parameters['domain'],
                'secure' => $parameters['secure'],
                'httponly' => $parameters['httponly'],
                'samesite' => $parameters['samesite'],
            ]);
        }
        session_destroy();
    }

    /** @return array<string,mixed>|null */
    public static function user(): ?array
    {
        return isset($_SESSION['user']) && is_array($_SESSION['user']) ? $_SESSION['user'] : null;
    }

    public static function can(string $permission): bool
    {
        $user = self::user();
        return $user !== null && RolePermissions::allows((string) ($user['role'] ?? ''), $permission);
    }

    public static function require(string $permission): void
    {
        if (!self::can($permission)) throw new AccessDeniedException($permission);
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    /** @return list<array{type:string,message:string}> */
    public static function consumeFlash(): array
    {
        $messages = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return is_array($messages) ? $messages : [];
    }
}
