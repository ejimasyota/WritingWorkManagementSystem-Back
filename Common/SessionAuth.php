<?php
/**
 * 全アプリ共通のセッション検証。選択中の作品には依存しない。
 * 認証後に $AuthUserId と $IsAuthAdmin を提供する。
 */
require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/Csrf.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/Logger.php';

// セッションタイムアウト時間（秒）。.env の SESSION_TIMEOUT_SEC で上書き可能（未設定時は3600=1時間）
define('SESSION_TIMEOUT_SEC', (int) Env::Get('SESSION_TIMEOUT_SEC', 3600));

// セッションCookieのセキュリティ設定
session_set_cookie_params([
    'httponly'  => true,     // JavaScriptからのCookieアクセスを禁止
    'secure'   => ($_SERVER['HTTPS'] ?? '') === 'on', // HTTPS時のみCookieを送信
    'samesite' => 'Strict', // クロスサイトリクエストでのCookie送信を禁止
]);

// 認証情報を含む応答を共有キャッシュに残さない。
header('Cache-Control: no-store');
// セッション開始
session_start();

// 未ログインチェック
if (!isset($_SESSION['UserId'])) {
    Response::Error('認証が必要です', 401);
}

// アドレス再利用時にも旧セッションで別アカウントを操作させない。
try {
    $VersionCheck = Database::GetConnection()->prepare('SELECT authversion FROM userinfo WHERE userid=?');
    $VersionCheck->execute([$_SESSION['UserId']]);
    if (!isset($_SESSION['AuthVersion']) || $VersionCheck->fetchColumn() !== $_SESSION['AuthVersion']) {
        $_SESSION = [];
        session_destroy();
        Response::Error('再度ログインしてください', 401);
    }
} catch (Throwable $error) {
    Response::Error('認証状態を確認できません', 503);
}

// 無操作タイムアウトチェック
if (isset($_SESSION['LastActivity']) && (time() - $_SESSION['LastActivity']) > SESSION_TIMEOUT_SEC) {
    // セッションを破棄
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $Params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $Params['path'],
            $Params['domain'],
            $Params['secure'],
            $Params['httponly']
        );
    }
    session_destroy();
    Response::Error('セッションがタイムアウトしました', 401);
}

// 最終操作時刻を更新
$_SESSION['LastActivity'] = time();

// 認証済みユーザー情報を提供
$AuthUserId = $_SESSION['UserId'];
$IsAuthAdmin = !empty($_SESSION['AuthFlg']) && $_SESSION['AuthFlg'] === true;
