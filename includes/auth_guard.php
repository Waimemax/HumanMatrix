<?php
/**
 * HumanMatrix - Central Authentication and Session Validation
 *
 * Must be called after includes/session.php.
 */

function humanMatrixValidateSession(string $loginUrl): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        require_once __DIR__ . "/session.php";
    }

    // No authenticated user: return to login.
    if (
        !isset($_SESSION["user_id"]) ||
        !is_numeric($_SESSION["user_id"])
    ) {
        header("Location: " . $loginUrl);
        exit;
    }

    // Load the database only for authenticated requests.
    // Keep the connection available to the calling page.
    global $pdo;
    require_once __DIR__ . "/../config/database.php";

    try {
        $stmt = $pdo->prepare("
            SELECT status, session_version
            FROM users
            WHERE id = :id
            LIMIT 1
        ");

        $stmt->execute([
            ":id" => (int) $_SESSION["user_id"]
        ]);

        $account = $stmt->fetch(PDO::FETCH_ASSOC);

    } catch (Throwable $exception) {
        error_log(
            "HumanMatrix session validation error: "
            . $exception->getMessage()
        );

        http_response_code(503);
        exit("A temporary application error occurred. Please try again later.");
    }

    $validSession = (
        $account &&
        $account["status"] === "active" &&
        isset($_SESSION["session_version"]) &&
        (int) $_SESSION["session_version"] === (int) $account["session_version"]
    );

    if (!$validSession) {
        // Invalidate the current browser session.
        $_SESSION = [];

        $cookieParams = session_get_cookie_params();

        if (ini_get("session.use_cookies")) {
            $cookieOptions = [
                "expires" => time() - 42000,
                "path" => $cookieParams["path"],
                "secure" => $cookieParams["secure"],
                "httponly" => $cookieParams["httponly"],
                "samesite" => $cookieParams["samesite"]
            ];

            if ($cookieParams["domain"] !== "") {
                $cookieOptions["domain"] = $cookieParams["domain"];
            }

            setcookie(session_name(), "", $cookieOptions);
        }

        session_destroy();

        header("Location: " . $loginUrl);
        exit;
    }
}
