<?php
require_once __DIR__ . '/../Common/Database.php';
require_once __DIR__ . '/../Common/Logger.php';
require_once __DIR__ . '/../Common/Response.php';
require_once __DIR__ . '/../Common/Auth.php';
require_once __DIR__ . '/../Common/BiographyBundle.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') Response::Error('不正なリクエストです', 405);

try {
    $input = Response::GetJsonInput();
    // 従来の単一行リクエストにも同じ検証と保存処理を使用する。
    $batch = array_key_exists('Rows', $input);
    if ($batch && !is_array($input['Rows'])) throw new InvalidArgumentException('経歴の形式が不正です');
    $saved = BiographyBundle::Save(Database::GetConnection(), (string)$AuthWorkId, $AuthUserId,
        $IsAuthAdmin, $batch ? $input['Rows'] : [$input]);
    Response::Success($batch ? ['Rows'=>$saved] : $saved[0]);
} catch (InvalidArgumentException $error) {
    Response::Error($error->getMessage());
} catch (Throwable $error) {
    if ($error->getCode() === 409) Response::ConflictError();
    if ($error->getCode() === 403) Response::Error($error->getMessage(), 403);
    Logger::Error('経歴設定', '保存処理エラー', $AuthUserId, $error->getMessage());
    Response::Error('経歴の保存に失敗しました', 500);
}
