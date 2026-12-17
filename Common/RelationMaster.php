<?php
final class RelationMaster
{
    private const BASIC = [
        1 => ['好意'=>'#ff0a23', '敵意'=>'#808080', '友情'=>'#3498db', '尊敬'=>'#00b841'],
        2 => ['友人'=>'#3498db', '恋人'=>'#e74c3c', '家族'=>'#27ae60', '同僚'=>'#1c4dce'],
    ];

    public static function Rows(PDO $db, string $work): array
    {
        $stmt = $db->prepare('SELECT relationMasterId AS "RelationMasterId", lineType AS "LineType",
            relationType AS "RelationType", color AS "Color", registDate AS "RegistDate",
            updateDate AS "UpdateDate", registUser AS "RegistUser", updateUser AS "UpdateUser"
            FROM RelationMasterInfo WHERE workId = :work ORDER BY lineType, relationType');
        $stmt->execute(['work'=>$work]);
        $rows = [];
        foreach (self::BASIC as $line=>$types) {
            foreach ($types as $name=>$color) {
                $rows[] = ['RelationMasterId'=>"basic-$line-$name", 'LineType'=>$line,
                    'RelationType'=>$name, 'Color'=>$color, 'Basic'=>true];
            }
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!isset(self::BASIC[$row['LineType']][$row['RelationType']])) $rows[] = $row + ['Basic'=>false];
        }
        return $rows;
    }

    public static function Run(PDO $db, string $work, string $user, array $input, bool $save): array
    {
        if (!$save) return self::Rows($db, $work);
        $id = $input['RelationMasterId'] ?? null;
        $action = $input['Operation'] ?? null;
        if (!in_array($action, ['save','delete'], true) || ($action === 'delete' && $id === null)) {
            throw new InvalidArgumentException('操作が不正です');
        }
        if ($id !== null && (!is_string($id) || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $id))) {
            throw new InvalidArgumentException('編集対象が不正です');
        }
        $values = [];
        if ($action === 'save') {
            $line = $input['LineType'] ?? null;
            $name = is_string($input['RelationType'] ?? null) ? trim($input['RelationType']) : '';
            $color = $input['Color'] ?? null;
            if (!in_array($line, [1,2], true)) throw new InvalidArgumentException('矢印区分を選択してください');
            if ($name === '' || mb_strlen($name) > 100) throw new InvalidArgumentException('関係名は1～100文字で入力してください');
            if (isset(self::BASIC[$line][$name])) throw new InvalidArgumentException('同じ矢印区分の基本候補にある名前です');
            if (!is_string($color) || !preg_match('/^#[0-9a-f]{6}$/iD', $color)) throw new InvalidArgumentException('カラーを確認してください');
            $values = ['lineType'=>$line, 'relationType'=>$name, 'color'=>strtolower($color)];
        }

        $db->beginTransaction();
        try {
            $before = [];
            $params = ['work'=>$work];
            if ($id !== null) {
                $params['id'] = $id;
                $lock = $db->prepare('SELECT lineType AS "lineType", relationType AS "relationType", color,
                    updateDate AS "UpdateDate" FROM RelationMasterInfo WHERE workId=:work AND relationMasterId=:id FOR UPDATE');
                $lock->execute($params);
                $before = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$before || $before['UpdateDate'] !== ($input['UpdateDate'] ?? null)) {
                    throw new RuntimeException('対象が変更または削除されています。一覧を再読み込みしてください', 409);
                }
            }
            if ($action === 'delete') {
                $operation = '削除';
                $sql = 'DELETE FROM RelationMasterInfo WHERE workId=:work AND relationMasterId=:id';
            } else {
                $params += $values + ['user'=>$user];
                if ($id === null) {
                    $operation = '登録';
                    $sql = 'INSERT INTO RelationMasterInfo (workId,lineType,relationType,color,registUser,updateUser)
                        VALUES (:work,:lineType,:relationType,:color,:user,:user)';
                } else {
                    $operation = '更新';
                    $sql = "UPDATE RelationMasterInfo SET lineType=:lineType, relationType=:relationType, color=:color,
                        updateDate=GREATEST(CURRENT_TIMESTAMP(3), updateDate + INTERVAL '1 millisecond'), updateUser=:user
                        WHERE workId=:work AND relationMasterId=:id";
                }
            }
            $changes = [];
            foreach (['lineType'=>'矢印区分','relationType'=>'関係名','color'=>'カラー'] as $key=>$label) {
                $old = $before[$key] ?? null;
                $new = $values[$key] ?? null;
                if ($old !== $new) $changes[] = ['Label'=>$label,'Old'=>$old,'New'=>$new];
            }
            if ($changes) {
                $db->prepare($sql)->execute($params);
                $audit = ['work'=>$work, 'user'=>$user];
                $db->prepare('UPDATE WorkInfo SET updateDate=CURRENT_TIMESTAMP(3),updateUser=:user WHERE workId=:work')->execute($audit);
                $name = $values['relationType'] ?? $before['relationType'];
                $audit['operation'] = $operation;
                $audit['detail'] = json_encode(['Type'=>$action === 'delete' ? 'delete' : ($id ? 'update' : 'register'),
                    'Name'=>$name,'Summary'=>$name.'（'.$operation.'）','Changes'=>$changes], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $db->prepare("INSERT INTO UpdateHistory(workId,functionName,operation,detail,registDate,updateDate,registUser,updateUser)
                    VALUES (:work,'関係マスタ',:operation,:detail,CURRENT_TIMESTAMP(3),CURRENT_TIMESTAMP(3),:user,:user)")->execute($audit);
            }
            $rows = self::Rows($db, $work);
            $db->commit();
            return $rows;
        } catch (Throwable $error) {
            $db->rollBack();
            if ((string)$error->getCode() === '23505') throw new RuntimeException('同じ矢印区分に同名の関係が登録されています', 409);
            throw $error;
        }
    }
}
