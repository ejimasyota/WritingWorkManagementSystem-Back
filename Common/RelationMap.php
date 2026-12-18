<?php
require_once __DIR__ . '/RelationGraph.php';
final class RelationMap
{
    public static function Listing(PDO $db, string $work): array
    {
        $q = $db->prepare('SELECT m.relationMapId::text AS "RelationMapId",m.relationMapName AS "RelationMapName",
            m.description AS "Description",m.registDate AS "RegistDate",
            m.updateDate AS "UpdateDate",m.registUser AS "RegistUser",m.updateUser AS "UpdateUser",
            (SELECT count(*) FROM RelationObjectInfo o WHERE o.workId=m.workId AND o.relationMapId=m.relationMapId AND o.objType=1) AS "CharacterCount",
            (SELECT count(*) FROM RelationInfo r WHERE r.workId=m.workId AND r.relationMapId=m.relationMapId) AS "LineCount"
            FROM RelationMapInfo m WHERE m.workId=:work ORDER BY relationMapName,relationMapId');
        $q->execute(['work'=>$work]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function Find(PDO $db, string $work, string $id, bool $edit): array
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D',$id)) throw new InvalidArgumentException('相関図を選択してください');
        $q = $db->prepare('SELECT relationMapName AS "RelationMapName",description AS "Description",
            updateDate AS "UpdateDate" FROM RelationMapInfo
            WHERE workId=:work AND relationMapId=:id '.($edit ? 'FOR UPDATE' : 'FOR SHARE'));
        $q->execute(['work'=>$work,'id'=>$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('対象の相関図が見つかりません',409);
        return $row;
    }

    private static function CopyRows(PDO $db, string $work, string $source, string $target, string $user): void
    {
        // 採番した旧IDと新IDの対応表で、図内の線の両端を同時に置き換える。
        $q = $db->prepare("WITH ids AS MATERIALIZED (
            SELECT objId, nextval(pg_get_serial_sequence('relationobjectinfo','objid')) AS newId
            FROM RelationObjectInfo WHERE workId=:work AND relationMapId=:source
        ), copied AS (
            INSERT INTO RelationObjectInfo(objId,workId,relationMapId,objType,targetId,label,posX,posY,width,height,bgColor,orgIdGrpName,teamIdGrpName,registUser,updateUser)
            SELECT ids.newId,o.workId,:target,o.objType,o.targetId,o.label,o.posX,o.posY,o.width,o.height,o.bgColor,o.orgIdGrpName,o.teamIdGrpName,:user,:user
            FROM RelationObjectInfo o JOIN ids ON o.objId=ids.objId RETURNING objId
        )
        INSERT INTO RelationInfo(workId,relationMapId,sourceObjId,targetObjId,lineType,relationType,color,registUser,updateUser)
        SELECT r.workId,:target,a.newId,b.newId,r.lineType,r.relationType,r.color,:user,:user
        FROM RelationInfo r JOIN ids a ON a.objId=r.sourceObjId JOIN ids b ON b.objId=r.targetObjId
        JOIN copied c ON c.objId=a.newId
        WHERE r.workId=:work AND r.relationMapId=:source");
        $q->execute(compact('work','source','target','user'));
    }

    public static function Save(PDO $db, string $work, string $user, array $input): array
    {
        $action = $input['Operation'] ?? '';
        if (!in_array($action,['create','copy','delete','diagram'],true)) throw new InvalidArgumentException('操作が不正です');
        $id = (string)($input['RelationMapId'] ?? '');
        $db->beginTransaction();
        try {
            $before = [];
            if ($action !== 'create') {
                $before = self::Find($db,$work,$id,true);
                if ($before['UpdateDate'] !== ($input['UpdateDate'] ?? null)) throw new RuntimeException('相関図が更新されました。開き直してください',409);
            }
            $params = compact('work','user');
            $name = $before['RelationMapName'] ?? '';
            $changes = [];
            $result = [];
            $update = "updateUser=:user,updateDate=GREATEST(CURRENT_TIMESTAMP(3),updateDate+INTERVAL '1 millisecond')";
            if ($action === 'delete') {
                $db->prepare('DELETE FROM RelationMapInfo WHERE workId=:work AND relationMapId=:id')->execute(compact('work','id'));
                $changes[] = ['Label'=>'相関図名','Old'=>$name,'New'=>null];
            } else {
                $name = is_string($input['RelationMapName'] ?? null) ? trim($input['RelationMapName']) : '';
                $description = $input['Description'] ?? '';
                if ($name === '' || mb_strlen($name)>50 || !is_string($description)) throw new InvalidArgumentException('相関図名は1～50文字で入力してください');
                $values = $params + compact('name','description');
                if ($action === 'diagram') {
                    $result = RelationGraph::Save($db,$work,$id,$user,$input);
                    $q = $db->prepare("UPDATE RelationMapInfo SET relationMapName=:name,description=:description,$update
                        WHERE workId=:work AND relationMapId=:id RETURNING updateDate");
                    $q->execute($values+['id'=>$id]);
                    $result['UpdateDate'] = $q->fetchColumn();
                    $changes = $result['Changes'];
                    unset($result['Changes']);
                } else {
                    $q = $db->prepare('INSERT INTO RelationMapInfo(workId,relationMapName,description,registUser,updateUser)
                        VALUES (:work,:name,:description,:user,:user) RETURNING relationMapId');
                    $q->execute($values);
                    $newId = (string)$q->fetchColumn();
                    if ($action === 'copy') {
                        self::CopyRows($db,$work,$id,$newId,$user);
                        $changes[] = ['Label'=>'コピー元','Old'=>null,'New'=>$before['RelationMapName']];
                    }
                    $before = [];
                    $id = $newId;
                }
                foreach (['RelationMapName'=>'相関図名','Description'=>'説明'] as $key=>$label) {
                    $old = $before[$key] ?? null;
                    $new = $key === 'RelationMapName' ? $name : $description;
                    if ($old !== $new) $changes[] = ['Label'=>$label,'Old'=>$old,'New'=>$new];
                }
            }
            $operation = ['create'=>'登録','copy'=>'登録','diagram'=>'更新','delete'=>'削除'][$action];
            $detail = json_encode(['Type'=>['登録'=>'register','更新'=>'update','削除'=>'delete'][$operation],
                'Name'=>$name,'Summary'=>$name.'（'.($action==='copy'?'コピー':$operation).'）','Changes'=>$changes], JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $db->prepare('UPDATE WorkInfo SET updateDate=CURRENT_TIMESTAMP(3),updateUser=:user WHERE workId=:work')->execute($params);
            $db->prepare("INSERT INTO UpdateHistory(workId,functionName,operation,detail,registDate,updateDate,registUser,updateUser)
                VALUES (:work,'相関図作成',:operation,:detail,CURRENT_TIMESTAMP(3),CURRENT_TIMESTAMP(3),:user,:user)")->execute($params+compact('operation','detail'));
            if ($action !== 'diagram') $result['Maps'] = self::Listing($db,$work);
            $db->commit();
            return $result + ['RelationMapId'=>$id];
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // 旧形式は独立した図に復元し、移行済みの配置や線を上書きしない。
    public static function PrepareLegacyBackup(PDO $db, array &$parsed, string $work, string $user): void
    {
        if (empty($parsed['relationobjectinfo']['rows']) ||
            in_array('relationmapid', $parsed['relationobjectinfo']['columns'], true)) return;

        $q = $db->prepare("INSERT INTO RelationMapInfo(workId,relationMapName,registUser,updateUser)
            VALUES (?, '相関図（復元）', ?, ?) RETURNING relationMapId");
        $q->execute([$work, $user, $user]);
        $map = $q->fetchColumn();
        $ids = [];
        foreach (['relationobjectinfo'=>'objid', 'relationinfo'=>'relationid'] as $table=>$key) {
            if (empty($parsed[$table]['rows'])) continue;
            $columns = array_flip($parsed[$table]['columns']);
            $mapIndex = count($parsed[$table]['columns']);
            $parsed[$table]['columns'][] = 'relationmapid';
            $next = $db->prepare("SELECT nextval(pg_get_serial_sequence('$table','$key'))");
            foreach ($parsed[$table]['rows'] as &$row) {
                if (!isset($columns[$key], $row[$columns[$key]]) || isset($columns['relationmapid'])) {
                    throw new InvalidArgumentException('相関図のバックアップ形式が不正です');
                }
                $next->execute();
                $id = $next->fetchColumn();
                if ($key === 'objid') {
                    $ids[$row[$columns[$key]]] = $id;
                } else {
                    foreach (['sourceobjid','targetobjid'] as $end) {
                        if (!isset($columns[$end], $ids[$row[$columns[$end]] ?? ''])) {
                            throw new InvalidArgumentException('相関図の接続先が見つかりません');
                        }
                        $row[$columns[$end]] = $ids[$row[$columns[$end]]];
                    }
                }
                $row[$columns[$key]] = $id;
                $row[$mapIndex] = $map;
            }
            unset($row);
        }
    }
}
