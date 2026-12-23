<?php
require_once __DIR__.'/Database.php';
require_once __DIR__.'/Response.php';
require_once __DIR__.'/Logger.php';
require_once __DIR__.'/PasswordPolicy.php';

final class EmailAuth
{
    public static function address($value, bool $allowLegacy = false): string
    {
        $email = is_string($value) ? strtolower(trim($value)) : '';
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || (!$allowLegacy && str_ends_with($email, '.invalid'))) {
            Response::Error('有効なメールアドレスを入力してください', 400, ['Field' => 'UserId']);
        }
        return $email;
    }

    public static function password(array $input, string $email): string
    {
        $password = $input['Password'] ?? null;
        if (!is_string($password) || $password !== ($input['ConfirmPassword'] ?? null)) {
            Response::Error('確認用パスワードが一致しません');
        }
        if (strtolower(trim($password)) === $email) Response::Error('メールアドレスと異なるパスワードを指定してください');
        if ($error = PasswordPolicy::Validate($password)) Response::Error($error);
        return password_hash($password, PASSWORD_DEFAULT);
    }

    // 同時リクエストでも上限を超えないよう、カウンタは単一SQLで確定する。
    private static function limit(PDO $db, string $key, int $max): bool
    {
        $query = $db->prepare("INSERT INTO email_limits VALUES (?,1,now()+interval '15 minutes')
            ON CONFLICT (bucket) DO UPDATE SET
              hits=CASE WHEN email_limits.until_at<=now() THEN 1 ELSE email_limits.hits+1 END,
              until_at=CASE WHEN email_limits.until_at<=now() THEN excluded.until_at ELSE email_limits.until_at END
            RETURNING hits");
        $query->execute([hash('sha256', $key)]);
        return $query->fetchColumn() <= $max;
    }

    public static function request(array $input, string $purpose): void
    {
        $register = $purpose === 'register';
        $email = self::address($input['UserId'] ?? null, !$register);
        if ($register && ($input['Agreed'] ?? null) !== true) Response::Error('利用規約に同意してください');
        // 設定不備では送信制限を消費しない。URLはリクエストのHostから生成しない。
        $key = Env::Get('RESEND_API_KEY');
        $from = Env::Get('RESEND_FROM');
        $base = rtrim(Env::Get('APP_URL',''),'/');
        $invalid = [];
        if (!$key) $invalid[] = 'RESEND_API_KEY';
        if (!$from) $invalid[] = 'RESEND_FROM';
        $host = parse_url($base, PHP_URL_HOST) ?: '';
        $scheme = parse_url($base, PHP_URL_SCHEME);
        // 明示した開発環境のローカルアドレスに限りHTTPを許可。
        $localHttp = Env::Get('APP_ENV') === 'development' && $scheme === 'http'
            && ($host === 'localhost' || $host === '127.0.0.1'
                || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    && preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host)));
        if (!filter_var($base, FILTER_VALIDATE_URL) || !$host || ($scheme !== 'https' && !$localHttp)
            || strpbrk($base, '@?#') !== false) $invalid[] = 'APP_URL';
        if (!function_exists('curl_init')) $invalid[] = 'php-curl';
        if ($invalid) {
            Logger::Error('EmailAuth', $purpose, '', '設定不足または不正: '.implode(', ', $invalid));
            Response::Error('メール送信の設定に問題があります。管理者にお問い合わせください。', 503);
        }
        $db = Database::GetConnection();
        if (!self::limit($db, 'ip:'.($_SERVER['REMOTE_ADDR'] ?? ''), 20)
            || !self::limit($db, $purpose.':'.$email, 3)) {
            Response::Error('時間をおいて再度お試しください', 429);
        }
        $hash = $register ? self::password($input,$email) : null;
        // 登録状況やResendの応答速度に応じて受付時間が変わらないようにする。
        $deadline = hrtime(true) + (self::SEND_TIMEOUT_MS + 250) * 1000000;
        try {
            $query = $db->prepare('SELECT authversion FROM userinfo WHERE userid=?');
            $query->execute([$email]);
            $version = $query->fetchColumn();
            $eligible = $register ? $version === false : $version !== false;
            if ($eligible && !str_ends_with($email, '.invalid')) {
                $token = bin2hex(random_bytes(32));
                $insert = $db->prepare('INSERT INTO email_requests(email,purpose,password_hash,authversion,token_hash)
                    VALUES (?,?,?,?,?) RETURNING id');
                $insert->execute([$email,$purpose,$hash,$register ? null : $version,hash('sha256',$token)]);
                $id = $insert->fetchColumn();
                // 通信中にDBロックを保持しない。失敗したリンクは即時破棄する。
                $sent = false;
                try {
                    $sent = self::send($email,$purpose,$token,$key,$from,$base);
                } catch (Throwable $error) {
                    self::logException($purpose, $error);
                } finally {
                    if (!$sent) {
                        $db->prepare('DELETE FROM email_requests WHERE id=?')->execute([$id]);
                    }
                }
            }
        } finally {
            $remaining = $deadline - hrtime(true);
            if ($remaining > 0) time_nanosleep(intdiv($remaining,1000000000),$remaining%1000000000);
        }
        Response::Success();
    }

    private const SEND_TIMEOUT_MS = 3000;

    private static function send(string $email, string $purpose, string $token, string $key, string $from, string $base): bool
    {
        $register = $purpose === 'register';
        $subject = $register ? '会員登録の確認' : 'パスワードの再設定';
        $link = $base.'/login/#'.$purpose.'='.$token;
        $curl = curl_init('https://api.resend.com/emails');
        curl_setopt_array($curl,[
            CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT_MS=>self::SEND_TIMEOUT_MS,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode([
                'from'=>$from,'to'=>[$email],'subject'=>'創作管理システム '.$subject,
                'text'=>"{$subject}のリンクです。30分以内に開いてください。\n{$link}\nご自身で申請していない場合は開かず破棄してください。"
            ],JSON_THROW_ON_ERROR)
        ]);
        $result = curl_exec($curl);
        $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        if ($result === false || $status < 200 || $status >= 300) {
            // Resendの本文にはアドレス等が含まれるため、エラー名だけを記録する。
            $name = json_decode((string)$result, true)['name'] ?? '';
            $name = is_string($name) && preg_match('/^[a-z_]{1,64}$/iD', $name) ? $name : 'unknown';
            $errno = $result === false ? curl_errno($curl) : 0;
            Logger::Error('EmailAuth', $purpose, '', "Resend HTTP=$status name=$name curl_errno=$errno");
            return false;
        }
        return true;
    }

    public static function redeem(array $input): void
    {
        $action = $input['Action'] ?? '';
        $purpose = $action === 'register' ? 'register' : 'reset';
        $token = $input['Token'] ?? '';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)
            || !in_array($action,['register','check','reset'],true)) {
            Response::Error('無効なリンクです');
        }
        $db = Database::GetConnection();
        $db->beginTransaction();
        $query = $db->prepare("SELECT r.* FROM email_requests r WHERE token_hash=? AND purpose=?
            AND used_at IS NULL AND expires_at>clock_timestamp()
            AND (purpose='register' OR EXISTS (SELECT FROM userinfo WHERE userid=r.email AND authversion=r.authversion))
            FOR UPDATE OF r");
        $query->execute([hash('sha256',$token),$purpose]);
        $row = $query->fetch();
        if (!$row) {
            $db->rollBack();
            Response::Error('リンクは無効または期限切れです。再度お申し込みください');
        }
        if ($action === 'check') {
            $db->commit();
            Response::Success();
        }
        if ($action === 'register') {
            $db->prepare('INSERT INTO userinfo(userid,passwordhash,registuser,updateuser) VALUES (?,?,?,?)')
                ->execute([$row['email'],$row['password_hash'],$row['email'],$row['email']]);
        } else {
            $update = $db->prepare('UPDATE userinfo SET passwordhash=?,authversion=gen_random_uuid(),
                trylogincount=0,loginlockdate=now(),updatedate=now(),updateuser=userid
                WHERE userid=? AND authversion=?');
            $update->execute([self::password($input,$row['email']),$row['email'],$row['authversion']]);
            if (!$update->rowCount()) {
                $db->rollBack();
                Response::Error('リンクは無効です');
            }
        }
        $consume = $db->prepare('UPDATE email_requests SET used_at=now(),password_hash=NULL
            WHERE id=? AND used_at IS NULL AND expires_at>clock_timestamp()');
        $consume->execute([$row['id']]);
        if (!$consume->rowCount()) {
            $db->rollBack();
            Response::Error('リンクの期限が切れました');
        }
        $db->commit();
        Response::Success();
    }

    public static function change(array $input): void
    {
        $email = self::address($input['UserId'] ?? null);
        $old = $_SESSION['UserId'];
        if ($email === $old) Response::Error('現在と異なるメールアドレスを入力してください');
        $db = Database::GetConnection();
        $db->beginTransaction();
        // PKによる重複検査、FKと監査列の追従、セッション失効を一括確定。
        $update = $db->prepare('UPDATE userinfo SET userid=?,authversion=gen_random_uuid(),
            updatedate=now(),updateuser=? WHERE userid=? AND authversion=?');
        $update->execute([$email,$email,$old,$_SESSION['AuthVersion']]);
        if (!$update->rowCount()) {
            $db->rollBack();
            Response::Error('再度ログインしてください',401);
        }
        $db->prepare('DELETE FROM email_requests WHERE email IN (?,?)')->execute([$old,$email]);
        $db->commit();
        $_SESSION = [];
        session_destroy();
        Response::Success();
    }

    private static function logException(string $operation, Throwable $error): void
    {
        // 生の例外メッセージには接続情報や入力値が含まれる場合がある。
        $cause = $error->getPrevious() ?? $error;
        Logger::Error('EmailAuth', $operation, '', sprintf('%s code=%s %s:%d',
            get_class($cause), $cause->getCode(), basename($cause->getFile()), $cause->getLine()));
    }

    public static function handle(string $operation): void
    {
        require_once __DIR__.'/Csrf.php';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') Response::Error('POSTのみ利用できます',405);
        try {
            $input = Response::GetJsonInput();
            if ($operation === 'change') self::change($input);
            elseif ($operation === 'redeem') self::redeem($input);
            else self::request($input,$operation);
        } catch (Throwable $error) {
            Database::Rollback();
            if ($error->getCode() === '23505') Response::Error('このメールアドレスは使用済みです',409);
            self::logException($operation, $error);
            Response::Error('処理に失敗しました。時間をおいて再度お試しください',500);
        }
    }
}
