<?php
require_once __DIR__ . '/DateUtil.php';
require_once __DIR__ . '/HistoryDetail.php';
require_once __DIR__ . '/WorkDocumentAccess.php';

/** 変更された経歴だけを一括保存する。送信されなかった行には触れない。 */
final class BiographyBundle
{
    public static function Save(PDO $db, string $work, string $user, bool $admin, array $rows): array
    {
        if (!$rows) throw new InvalidArgumentException('経歴を追加してください');
        $db->beginTransaction();
        try {
            WorkDocumentAccess::Check($db, $work, $user, $admin, true);
            $saved = [];
            $seen = [];
            foreach ($rows as $row) {
                if (!is_array($row)) throw new InvalidArgumentException('経歴の形式が不正です');
                $id = $row['BiographyId'] ?? null;
                if ($id) {
                    if (isset($seen[$id])) throw new InvalidArgumentException('経歴が重複しています');
                    $seen[$id] = true;
                }
                $saved[] = self::Write($db, $work, $user, $row);
            }
            $db->prepare('UPDATE WorkInfo SET updateDate=CURRENT_TIMESTAMP(3), updateUser=:user WHERE workId=:work')
                ->execute(compact('user', 'work'));
            $db->commit();
            return $saved;
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private static function Write(PDO $db, string $work, string $user, array $row): array
    {
        $chara = $row['CharaId'] ?? '';
        if (!$chara) throw new InvalidArgumentException('キャラクターを選択してください');
        $character = $db->prepare('SELECT charaName,birthDate FROM CharacterInfo
            WHERE workId=:work AND charaId=:chara FOR SHARE');
        $character->execute(compact('work','chara'));
        $person = $character->fetch();
        if (!$person) throw new InvalidArgumentException('対象のキャラクターが見つかりません');
        $name = $person['charaname'];
        $id = $row['BiographyId'] ?? null;
        if ($id) {
            $version = $row['UpdateDate'] ?? null;
            $select = $db->prepare('SELECT eventDate,age,content FROM BiographyInfo
                WHERE biographyId=:id AND workId=:work AND charaId=:chara AND updateDate=:version FOR UPDATE');
            $select->execute(compact('id','work','chara','version'));
            $old = $select->fetch();
            if (!$old) throw new RuntimeException('経歴が他のユーザーにより変更されました。再読み込みしてください。', 409);
        }
        if (!empty($row['Deleted'])) {
            if (!$id) throw new InvalidArgumentException('削除対象が指定されていません');
            $operation = '削除';
            $detail = HistoryDetail::Delete($name);
            $db->prepare('DELETE FROM BiographyInfo WHERE biographyId=:id AND workId=:work')->execute(compact('id','work'));
            $result = ['BiographyId'=>$id, 'Deleted'=>true];
        } else {
            $date = trim((string)($row['EventDate'] ?? ''));
            $content = (string)($row['Content'] ?? '');
            if (trim($content) === '') throw new InvalidArgumentException('内容を入力してください');
            $age = DateUtil::CalcAge($date, $person['birthdate']);
            if ($age === null || strlen((string)$age) > 10 || mb_strlen($date) > 20) {
                throw new InvalidArgumentException('生年月日と経歴の年月日を確認してください');
            }
            $labels = ['eventDate'=>'年月日', 'age'=>'年齢', 'content'=>'内容'];
            $params = compact('work','date','age','content','user');
            if ($id) {
                $operation = '更新';
                $detail = HistoryDetail::Update($name, ['eventDate'=>$old['eventdate']] + $old,
                    ['eventDate'=>$date, 'age'=>$age, 'content'=>$content], $labels);
                $sql = 'UPDATE BiographyInfo SET eventDate=:date,age=:age,content=:content,
                    updateDate=CURRENT_TIMESTAMP(3),updateUser=:user WHERE biographyId=:id AND workId=:work';
                $params['id'] = $id;
            } else {
                $operation = '登録';
                $detail = HistoryDetail::Register($name, ['EventDate'=>$date,'Age'=>$age,'Content'=>$content], $labels);
                $sql = 'INSERT INTO BiographyInfo(workId,charaId,eventDate,age,content,registUser,updateUser)
                    VALUES (:work,:chara,:date,:age,:content,:user,:user)';
                $params['chara'] = $chara;
            }
            $stmt = $db->prepare($sql . ' RETURNING biographyId AS "BiographyId", updateDate AS "UpdateDate"');
            $stmt->execute($params);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if (HistoryDetail::HasChanges($detail)) {
            $db->prepare("INSERT INTO UpdateHistory(workId,functionName,operation,detail,registUser,updateUser)
                VALUES (:work,'経歴設定',:operation,:detail,:user,:user)")->execute(compact('work','operation','detail','user'));
        }
        return $result + ['Message'=>'経歴を' . $operation . 'しました'];
    }
}
