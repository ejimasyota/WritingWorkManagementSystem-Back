<?php
/** 親の更新ロック取得後、同じ作品・相関図の行だけを差分保存する。 */
final class RelationGraph
{
    private static function ValidateNode(PDO $db, string $work, array $row): void
    {
        $type = $row['ObjType'] ?? null;
        if (!in_array($type,[1,2],true)) throw new InvalidArgumentException('配置種別が不正です');
        foreach (['PosX','PosY','Width','Height'] as $key) {
            $value = $row[$key] ?? null;
            if ($value === null && in_array($key,['Width','Height'])) continue;
            if (!is_numeric($value) || !is_finite((float)$value)) throw new InvalidArgumentException('配置情報が不正です');
        }
        if ($type===1 && empty($row['TargetId'])) throw new InvalidArgumentException('キャラを選択してください');
        if ($type===2 && trim((string)($row['Label'] ?? ''))==='') throw new InvalidArgumentException('グループ名を入力してください');
        foreach (['TargetId'=>['CharacterInfo','charaId'],'OrgIdGrpName'=>['OrganizationInfo','orgId'],'TeamIdGrpName'=>['TeamInfo','teamId']] as $key=>[$table,$column]) {
            if (empty($row[$key])) continue;
            $q = $db->prepare("SELECT 1 FROM $table WHERE workId=:work AND $column=:id");
            $q->execute(['work'=>$work,'id'=>$row[$key]]);
            if (!$q->fetchColumn()) throw new InvalidArgumentException('この作品に存在しない参照です');
        }
    }

    public static function Save(PDO $db, string $work, string $map, string $user, array $input): array
    {
        if (!$db->inTransaction()) throw new LogicException('トランザクションが必要です');
        $scope = compact('work','map');
        $where = 'workId=:work AND relationMapId=:map';
        $ids = [];
        $changes = [];
        $characters = [];
        $result = [];
        $deletions = [];
        $definitions = [
            'ObjectList'=>['RelationObjectInfo','ObjId',['ObjType','TargetId','Label','PosX','PosY','Width','Height','BgColor','OrgIdGrpName','TeamIdGrpName']],
            'RelationList'=>['RelationInfo','RelationId',['SourceObjId','TargetObjId','LineType','RelationType','Color']]
        ];
        foreach ($definitions as $key=>[$table,$pk,$columns]) {
            $nodes = $key==='ObjectList';
            $rows = $input[$key] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) throw new InvalidArgumentException('相関図の保存データが不正です');
            $q = $db->prepare("SELECT * FROM $table WHERE $where FOR UPDATE");
            $q->execute($scope);
            $existing = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $old) $existing[$old[strtolower($pk)]] = $old;
            $seen = [];
            $changed = 0;
            $versions = [];
            foreach ($rows as $row) {
                $id = (string)($row[$pk] ?? '');
                if (!preg_match('/^(?:new_)?[1-9][0-9]*$/D',$id) || isset($seen[$id])) throw new InvalidArgumentException('相関図の行IDが不正です');
                $seen[$id] = true;
                $new = str_starts_with($id,'new_');
                $old = $existing[$id] ?? null;
                if (!$new && (!$old || $old['updatedate'] !== ($row['UpdateDate'] ?? null))) throw new RuntimeException('対象の配置または線が更新されています',409);
                if ($nodes) {
                    if (($row['ObjType'] ?? null)===1) {
                        $target = strtolower((string)($row['TargetId'] ?? ''));
                        if (isset($characters[$target])) throw new InvalidArgumentException('同じキャラを重複して配置できません');
                        $characters[$target] = true;
                    }
                } else {
                    foreach (['SourceObjId','TargetObjId'] as $end) {
                        $row[$end] = $ids[$row[$end] ?? ''] ?? null;
                        if (!$row[$end]) throw new InvalidArgumentException('同じ相関図の配置を選択してください');
                    }
                    if ($row['SourceObjId']===$row['TargetObjId'] || !in_array($row['LineType'] ?? null,[1,2],true)) throw new InvalidArgumentException('関係線が不正です');
                }
                $values = [];
                $different = $new;
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    if ($value === '') $value = null;
                    $values[$column] = $value;
                    if ((string)($old[strtolower($column)] ?? '') !== (string)$value) $different = true;
                }
                if ($different) {
                    if ($nodes) self::ValidateNode($db,$work,$row);
                    $params = $scope + $values + compact('user');
                    if ($new) {
                        $cols = implode(',',$columns);
                        $bind = ':'.implode(',:',$columns);
                        $sql = "INSERT INTO $table (workId,relationMapId,$cols,registUser,updateUser) VALUES (:work,:map,$bind,:user,:user)";
                    } else {
                        $set = implode(',',array_map(static fn($c)=>"$c=:$c",$columns));
                        $sql = "UPDATE $table SET $set,updateDate=CURRENT_TIMESTAMP(3),updateUser=:user WHERE $where AND $pk=:id";
                        $params['id'] = $id;
                    }
                    $q = $db->prepare("$sql RETURNING $pk,updateDate");
                    $q->execute($params);
                    $old = $q->fetch(PDO::FETCH_ASSOC);
                    $changed++;
                }
                $savedId = (string)$old[strtolower($pk)];
                if ($nodes) $ids[$id] = $savedId;
                $versions[$id] = ['Id'=>$savedId,'UpdateDate'=>$old['updatedate']];
            }
            $removed = array_diff_key($existing,$seen);
            if ($removed) {
                $delete = $db->prepare("DELETE FROM $table WHERE $where AND $pk=:id");
                $deletions[] = [$delete, array_keys($removed)];
            }
            $result[$key] = (object)$versions;
            $changes[] = ['Label'=>($nodes?'配置':'関係線').'（登録・更新 '.$changed.'件、削除 '.count($removed).'件）',
                'Old'=>count($existing),'New'=>count($rows)];
        }
        // 線の削除件数を記録してから、線、配置の順に削除する。
        foreach (array_reverse($deletions) as [$delete, $removedIds]) {
            foreach ($removedIds as $id) $delete->execute($scope+['id'=>$id]);
        }
        return $result + ['Changes'=>$changes];
    }
}
