<?php
require_once __DIR__ . '/../Common/Auth.php';
require_once __DIR__ . '/../Common/WorkDocumentAccess.php';
require_once __DIR__ . '/../Common/RelationMap.php';

$Method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($Method !== 'GET' && $Method !== 'POST') {
    Response::Error('不正なリクエストです', 405);
}

try {
    $Input = $Method === 'GET' ? $_GET : Response::GetJsonInput();
    $WorkId = (string) $AuthWorkId;
    if ($WorkId === '' || ($Input['WorkId'] ?? null) !== $WorkId) {
        Response::Error('現在の作品を確認してください', 409);
    }

    $Pdo = Database::GetConnection();
    WorkDocumentAccess::Check($Pdo, $WorkId, (string) $AuthUserId, $IsAuthAdmin, $Method === 'POST');
    Response::Success($Method === 'GET' ? RelationMap::Listing($Pdo, $WorkId) : RelationMap::Save($Pdo, $WorkId, (string)$AuthUserId, $Input));
} catch (InvalidArgumentException $Error) {
    Response::Error($Error->getMessage(), 400);
} catch (Throwable $Error) {
    if (in_array($Error->getCode(), [403, 409], true)) Response::Error($Error->getMessage(), $Error->getCode());
    Logger::Error('相関図', '相関図の処理エラー', (string) $AuthUserId, $Error->getMessage());
    Response::Error('相関図の処理に失敗しました', 500);
}
