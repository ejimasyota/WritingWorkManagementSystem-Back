<?php
final class DisplayOrder
{
    // SQLの識別子はこの一覧からのみ取得する。
    private const MASTERS = [
        'Character' => ['CharacterInfo', 'charaId', 'charaName', 'キャラ'],
        'SpeakerPreset' => ['SpeakerPresetInfo', 'speakerName', 'speakerName', '汎用キャラ'],
        'Organization' => ['OrganizationInfo', 'orgId', 'orgName', '組織'],
        'Team' => ['TeamInfo', 'teamId', 'teamName', 'チーム'],
        'Race' => ['RaceInfo', 'raceId', 'raceName', '種族'],
        'Power' => ['PowerInfo', 'powerId', 'powerName', '能力'],
        'Move' => ['MoveInfo', 'moveId', 'moveName', '技'],
        'Weapon' => ['WeaponInfo', 'weaponId', 'weaponName', '武器'],
        'Item' => ['ItemInfo', 'itemId', 'itemName', 'アイテム'],
        'Stage' => ['StageInfo', 'stageId', 'stageName', '舞台'],
        'Build' => ['BuildInfo', 'buildId', 'buildName', '建物'],
        'Tag' => ['TagInfo', 'tagId', 'tagName', 'タグ'],
        'Term' => ['TermInfo', 'termId', 'termName', '作中用語'],
        'Plot' => ['PlotInfo', 'plotId', 'plotName', 'プロット'],
        'Story' => ['StoryInfo', 'storyId', 'storyName', 'ストーリー'],
    ];

    public static function Run(PDO $db, string $work, string $user, array $input, bool $save): array
    {
        $key = $input['Master'] ?? null;
        if (!is_string($key) || !isset(self::MASTERS[$key])) {
            throw new InvalidArgumentException('対象が不正です');
        }
        [$table, $id, $name, $label] = self::MASTERS[$key];
        $created = $key === 'SpeakerPreset' ? 'NULL' : 'registDate';
        $sql = "SELECT $id::text AS \"Id\", $name AS \"Name\", displayOrder AS \"DisplayOrder\",
                     row_number() OVER (ORDER BY $name, $id) AS \"NameRank\",
                     row_number() OVER (ORDER BY $created, $id) AS \"CreatedRank\"
                FROM $table WHERE workId = :work
                ORDER BY displayOrder NULLS LAST, $name, $id";
        $query = $db->prepare($sql);
        $read = static function () use ($query, $work) {
            $query->execute(['work'=>$work]);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
            return ['Rows'=>$rows, 'Version'=>hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        };
        if (!$save) return $read();

        $db->beginTransaction();
        try {
            $lock = $db->prepare("SELECT $id FROM $table WHERE workId = :work ORDER BY $id FOR UPDATE");
            $lock->execute(['work'=>$work]);
            $current = $read();
            if (($input['Version'] ?? null) !== $current['Version']) {
                throw new RuntimeException('一覧が変更されています。再読み込みしてください', 409);
            }
            $orders = $input['Orders'] ?? null;
            if (!is_array($orders) || count($orders) !== count($current['Rows'])) {
                throw new InvalidArgumentException('表示順の件数が不正です');
            }
            $byId = [];
            foreach ($orders as $row) {
                if (!is_array($row) || !is_string($row['Id'] ?? null) || !array_key_exists('DisplayOrder', $row)) {
                    throw new InvalidArgumentException('表示順のデータが不正です');
                }
                $value = $row['DisplayOrder'];
                if ($value !== null && (!is_int($value) || $value < 1 || $value > 2147483647)) {
                    throw new InvalidArgumentException('表示順は正の整数で指定してください');
                }
                $byId[$row['Id']] = $value;
            }
            $positions = array_values(array_filter($byId, static fn($value) => $value !== null));
            sort($positions, SORT_NUMERIC);
            foreach ($positions as $index => $position) {
                if ($position !== $index + 1) {
                    throw new InvalidArgumentException('表示順は1からの連番で指定してください');
                }
            }
            $changes = [];
            $updates = [];
            foreach ($current['Rows'] as $row) {
                if (!array_key_exists($row['Id'], $byId)) throw new InvalidArgumentException('対象が不正です');
                $value = $byId[$row['Id']];
                if ($row['DisplayOrder'] === $value) continue;
                $updates[] = ['id'=>$row['Id'], 'position'=>$value];
                $changes[] = ['Label'=>$row['Name'] ?: $row['Id'], 'Old'=>$row['DisplayOrder'] ?? '未指定', 'New'=>$value ?? '未指定'];
            }
            if ($updates) {
                $stmt = $db->prepare("UPDATE $table t SET displayOrder = x.position
                    FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS x(id text, position integer)
                    WHERE t.workId = :work AND t.$id::text = x.id");
                $stmt->execute(['work'=>$work, 'rows'=>json_encode($updates, JSON_THROW_ON_ERROR)]);
                $params = ['work'=>$work, 'user'=>$user];
                $db->prepare('UPDATE WorkInfo SET updateDate = CURRENT_TIMESTAMP(3), updateUser = :user WHERE workId = :work')->execute($params);
                $params['detail'] = json_encode(['Type'=>'update','Name'=>$label,'Summary'=>$label.'（表示順変更 '.count($changes).'件）','Changes'=>$changes], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $db->prepare("INSERT INTO UpdateHistory (workId,functionName,operation,detail,registDate,updateDate,registUser,updateUser)
                    VALUES (:work,'並び順設定','更新',:detail,CURRENT_TIMESTAMP(3),CURRENT_TIMESTAMP(3),:user,:user)")->execute($params);
                $current = $read();
            }
            $db->commit();
            return $current;
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
