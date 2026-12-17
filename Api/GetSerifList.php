<?php
/**
 * GetSerifList.php
 * セリフ一覧取得API
 */

require_once __DIR__ . '/../Common/Database.php';
require_once __DIR__ . '/../Common/Logger.php';
require_once __DIR__ . '/../Common/Response.php';
require_once __DIR__ . '/../Common/Auth.php';

// GETメソッドのみ許可
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::Error('不正なリクエストです', 405);
}

$FunctionName = 'セリフ設定';
$UserId = '';

try {
    /** リクエストデータを取得 */
    $WorkId = $AuthWorkId ?? '';
    $UserId = $AuthUserId;

    Logger::Info($FunctionName, '一覧取得処理開始', $UserId);

    /** 入力チェック */
    if (empty($WorkId)) {
        Response::Error('作品IDが指定されていません');
    }

    /** DB接続 */
    $Pdo = Database::GetConnection();

    /** セリフ一覧を取得 */
    $Sql = "
        SELECT
            s.serifId AS \"SerifId\",
            s.workId AS \"WorkId\",
            s.charaId AS \"CharaId\",
            s.speaker AS \"Speaker\",
            COALESCE(c.charaName, s.speaker) AS \"CharaName\",
            s.content AS \"Content\",
            s.flashback AS \"Flashback\", s.monologue AS \"Monologue\",
            s.situation AS \"Situation\",
            s.registDate AS \"RegistDate\",
            s.updateDate AS \"UpdateDate\",
            s.registUser AS \"RegistUser\",
            s.updateUser AS \"UpdateUser\"
        FROM SerifInfo s
        LEFT JOIN CharacterInfo c ON s.charaId = c.charaId
        WHERE s.workId = :workId
        ORDER BY s.registDate DESC
    ";

    $Stmt = $Pdo->prepare($Sql);
    $Stmt->execute([':workId' => $WorkId]);
    $SerifList = $Stmt->fetchAll();

    /** キャラクターリストを取得（プルダウン用） */
    $CharaSql = "
        SELECT
            charaId AS \"CharaId\",
            charaName AS \"CharaName\"
        FROM CharacterInfo
        WHERE workId = :workId
        ORDER BY displayOrder NULLS LAST, charaName ASC, charaId ASC
    ";
    $CharaStmt = $Pdo->prepare($CharaSql);
    $CharaStmt->execute([':workId' => $WorkId]);
    $CharacterList = $CharaStmt->fetchAll();

    Logger::Info($FunctionName, '一覧取得処理終了', $UserId);

    Response::Success([
        'SerifList' => $SerifList,
        'CharacterList' => $CharacterList,
        'TotalCount' => count($SerifList)
    ]);

} catch (Exception $E) {
    Logger::Error($FunctionName, '一覧取得処理エラー', $UserId, $E->getMessage());
    Response::Error('セリフ一覧の取得に失敗しました');
}
