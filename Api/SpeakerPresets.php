<?php
require_once __DIR__ . '/../Common/Auth.php';
require_once __DIR__ . '/../Common/WorkDocumentAccess.php';
require_once __DIR__ . '/../Common/SpeakerPreset.php';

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
    if ($Method === 'GET') {
        Response::Success(SpeakerPreset::Names($Pdo, $WorkId));
    }

    $PreviousName = SpeakerPreset::Name($Input['PreviousName'] ?? null);
    $Params = [':workId' => $WorkId, ':previousName' => $PreviousName];
    switch ($Input['Operation'] ?? '') {
        case 'rename':
            $Params[':name'] = SpeakerPreset::Name($Input['Name'] ?? null);
            $Sql = 'UPDATE SpeakerPresetInfo SET speakerName = :name WHERE workId = :workId AND speakerName = :previousName';
            break;
        case 'delete':
            $Sql = 'DELETE FROM SpeakerPresetInfo WHERE workId = :workId AND speakerName = :previousName';
            break;
        default:
            throw new InvalidArgumentException('操作が不正です');
    }
    $Pdo->beginTransaction();
    $Stmt = $Pdo->prepare($Sql);
    $Stmt->execute($Params);
    if (!$Stmt->rowCount()) {
        throw new RuntimeException('この汎用キャラは変更または削除されています', 409);
    }
    $Names = SpeakerPreset::Names($Pdo, $WorkId);
    $Pdo->commit();
    Response::Success($Names);
} catch (InvalidArgumentException $Error) {
    Response::Error($Error->getMessage());
} catch (Throwable $Error) {
    if (isset($Pdo) && $Pdo->inTransaction()) $Pdo->rollBack();
    if ((string) $Error->getCode() === '23505') Response::Error('同じ名前の汎用キャラが登録されています', 409);
    if (in_array($Error->getCode(), [403, 409], true)) Response::Error($Error->getMessage(), $Error->getCode());
    Logger::Error('汎用キャラ', '汎用キャラの処理エラー', (string) $AuthUserId, $Error->getMessage());
    Response::Error('汎用キャラの処理に失敗しました', 500);
}
