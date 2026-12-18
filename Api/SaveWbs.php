<?php
require_once __DIR__ . '/../Common/Database.php';
require_once __DIR__ . '/../Common/Logger.php';
require_once __DIR__ . '/../Common/Response.php';
require_once __DIR__ . '/../Common/Auth.php';
require_once __DIR__ . '/../Common/WbsBundle.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') Response::Error('不正なリクエストです', 405);
try {
    if (empty($AuthWorkId)) throw new InvalidArgumentException('作品IDが指定されていません');
    $Input = Response::GetJsonInput();
    $Pdo = Database::GetConnection();
    Database::BeginTransaction();
    $Saved = WbsBundle::Save($Pdo, $AuthWorkId, $AuthUserId, $Input);
    Database::Commit();
    Response::Success($Saved);
} catch (Throwable $Error) {
    Database::Rollback();
    Logger::Error('WBS', '一括保存エラー', $AuthUserId, $Error->getMessage());
    $Code = $Error->getCode();
    if ($Error instanceof InvalidArgumentException) Response::Error($Error->getMessage(), 400);
    if (in_array($Code, [403, 404, 409], true)) Response::Error($Error->getMessage(), $Code);
    Response::Error('WBSの保存に失敗しました', 500);
}
