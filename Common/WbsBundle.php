<?php
require_once __DIR__ . '/DateUtil.php';
require_once __DIR__ . '/HistoryDetail.php';

/** WBSと全タスクを同じトランザクションで保存する。確定・取消は呼出側で行う。 */
final class WbsBundle
{
    public static function Lock(PDO $Pdo, string $WorkId): void
    {
        $Stmt = $Pdo->prepare('SELECT pg_advisory_xact_lock(1004, hashtext(:workId))');
        $Stmt->execute([':workId' => $WorkId]);
    }

    private static function Query(PDO $Pdo, string $Sql, array $Params = []): PDOStatement
    {
        $Stmt = $Pdo->prepare($Sql);
        $Stmt->execute($Params);
        return $Stmt;
    }

    private static function Text(array $Input, string $Key): string
    {
        $Value = $Input[$Key] ?? '';
        if (!is_string($Value) && !is_int($Value)) throw new InvalidArgumentException('入力形式が不正です');
        return trim((string)$Value);
    }

    private static function Period(array $Input): array
    {
        $Start = self::Text($Input, 'StartDate');
        $End = self::Text($Input, 'EndDate');
        foreach ([$Start, $End] as $Date) {
            $Parts = explode('-', $Date);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $Date) || !checkdate((int)$Parts[1], (int)$Parts[2], (int)$Parts[0]) || !DateUtil::IsInScheduleRange($Date)) {
                throw new InvalidArgumentException('予定日は1950年から2100年の有効な年月日で入力してください');
            }
        }
        if ($Start > $End) throw new InvalidArgumentException('終了予定日は開始予定日以降の日付を入力してください');
        return [$Start, $End];
    }

    private static function Progress(array $Input): int
    {
        $Progress = $Input['Progress'] ?? null;
        if ((!is_int($Progress) && !is_string($Progress)) || !preg_match('/^\d{1,3}$/D', (string)$Progress) || (int)$Progress > 100) {
            throw new InvalidArgumentException('進捗率は0～100の整数で入力してください');
        }
        return (int)$Progress;
    }

    public static function Normalize(array $Input): array
    {
        $Name = self::Text($Input, 'WbsName');
        if ($Name === '' || mb_strlen($Name) > 30) throw new InvalidArgumentException('WBS名は1～30文字で入力してください');
        [$Start, $End] = self::Period($Input);
        if (!isset($Input['Tasks']) || !is_array($Input['Tasks'])) throw new InvalidArgumentException('タスク情報が不正です');
        $Tasks = [];
        foreach ($Input['Tasks'] as $Task) {
            if (!is_array($Task)) throw new InvalidArgumentException('タスク情報が不正です');
            $Id = self::Text($Task, 'TaskId');
            if (!preg_match('/^(?:[1-9]\d*|draft:[1-9]\d*)$/D', $Id) || isset($Tasks[$Id])) throw new InvalidArgumentException('タスクIDが不正です');
            $TaskName = self::Text($Task, 'TaskName');
            if ($TaskName === '' || mb_strlen($TaskName) > 20) throw new InvalidArgumentException('タスク名は1～20文字で入力してください');
            [$TaskStart, $TaskEnd] = self::Period($Task);
            if ($TaskStart < $Start || $TaskEnd > $End) throw new InvalidArgumentException('タスクの期間をWBSの期間内に設定してください');
            $Assignees = $Task['AssigneeIds'] ?? null;
            if (!is_array($Assignees) || !$Assignees) throw new InvalidArgumentException('担当者を1人以上選択してください');
            foreach ($Assignees as $User) if (!is_string($User) || trim($User) === '') throw new InvalidArgumentException('担当者が不正です');
            $Assignees = array_values(array_unique(array_map('trim', $Assignees)));
            sort($Assignees);
            $Tasks[$Id] = [
                'TaskId' => $Id, 'ParentTaskId' => self::Text($Task, 'ParentTaskId'),
                'TaskName' => $TaskName, 'Description' => self::Text($Task, 'Description'),
                'StartDate' => $TaskStart, 'EndDate' => $TaskEnd, 'Progress' => self::Progress($Task),
                'AssigneeIds' => $Assignees, 'UpdateDate' => self::Text($Task, 'UpdateDate')
            ];
        }
        foreach ($Tasks as $Id => $Task) {
            $ParentId = $Task['ParentTaskId'];
            if ($ParentId === '') continue;
            $Parent = $Tasks[$ParentId] ?? null;
            if ((string)$Id === $ParentId || !$Parent || $Parent['ParentTaskId'] !== '') throw new InvalidArgumentException('親タスクは同じWBS内の大タスクを指定してください');
            if ($Task['StartDate'] < $Parent['StartDate'] || $Task['EndDate'] > $Parent['EndDate']) throw new InvalidArgumentException('子タスクの期間を親タスクの期間内に設定してください');
        }
        return ['WbsName' => $Name, 'Description' => self::Text($Input, 'Description'), 'StartDate' => $Start, 'EndDate' => $End, 'Tasks' => $Tasks];
    }

    public static function CheckSnapshot(array $Existing, $Snapshot): void
    {
        if (!is_array($Snapshot)) throw new InvalidArgumentException('タスクの更新情報が不正です');
        $Actual = [];
        foreach ($Existing as $Row) $Actual[(string)$Row['taskid']] = (string)$Row['updatedate'];
        $Expected = [];
        foreach ($Snapshot as $Row) {
            if (!is_array($Row)) throw new InvalidArgumentException('タスクの更新情報が不正です');
            $Id = self::Text($Row, 'TaskId');
            $Version = self::Text($Row, 'UpdateDate');
            if (!preg_match('/^[1-9]\d*$/D', $Id) || $Version === '' || isset($Expected[$Id])) throw new InvalidArgumentException('タスクの更新情報が不正です');
            $Expected[$Id] = $Version;
        }
        ksort($Actual); ksort($Expected);
        if ($Actual !== $Expected) throw new RuntimeException('他ユーザーからの更新があります。画面を開き直してください', 409);
    }

    private static function History(PDO $Pdo, string $WorkId, string $UserId, string $Operation, string $Detail): void
    {
        if (!HistoryDetail::HasChanges($Detail)) return;
        self::Query($Pdo, "INSERT INTO UpdateHistory (workId,functionName,operation,detail,registDate,updateDate,registUser,updateUser)
            VALUES (:workId,'WBS',:operation,:detail,CURRENT_TIMESTAMP(3),CURRENT_TIMESTAMP(3),:user,:user)",
            [':workId' => $WorkId, ':operation' => $Operation, ':detail' => $Detail, ':user' => $UserId]);
    }

    public static function Save(PDO $Pdo, string $WorkId, string $UserId, array $Input): array
    {
        if (!$Pdo->inTransaction()) throw new LogicException('一括保存にはトランザクションが必要です');
        self::Lock($Pdo, $WorkId);
        $Perm = self::Query($Pdo, 'SELECT isCreator FROM CreaterList WHERE workId = :workId AND userId = :user', [':workId' => $WorkId, ':user' => $UserId])->fetch();
        $Admin = self::Query($Pdo, 'SELECT userId FROM AdminInfo WHERE userId = :user', [':user' => $UserId])->fetch();
        $CanEdit = !empty($Perm['iscreator']) || (bool)$Admin;
        $Mode = $Input['Mode'] ?? '';
        if (!in_array($Mode, ['bundle', 'progress'], true)) throw new InvalidArgumentException('保存方法が不正です');
        if ($Mode === 'bundle' && !$CanEdit) throw new RuntimeException('WBSを編集する権限がありません', 403);
        $Id = self::Text($Input, 'WbsId');
        if ($Id !== '' && !preg_match('/^[1-9]\d*$/D', $Id)) throw new InvalidArgumentException('WBS IDが不正です');
        $Parent = false;
        $Existing = [];
        if ($Id !== '') {
            $Parent = self::Query($Pdo, 'SELECT * FROM WbsInfo WHERE wbsId = :id AND workId = :workId FOR UPDATE', [':id' => $Id, ':workId' => $WorkId])->fetch();
            if (!$Parent) throw new RuntimeException('WBSが見つかりません', 404);
            if (self::Text($Input, 'UpdateDate') === '' || (string)$Parent['updatedate'] !== self::Text($Input, 'UpdateDate')) throw new RuntimeException('他ユーザーからの更新があります。画面を開き直してください', 409);
            $Existing = self::Query($Pdo, 'SELECT *, to_char(startDate, \'YYYY-MM-DD\') AS startdate, to_char(endDate, \'YYYY-MM-DD\') AS enddate FROM WbsTaskInfo WHERE wbsId = :id AND workId = :workId ORDER BY taskId FOR UPDATE', [':id' => $Id, ':workId' => $WorkId])->fetchAll();
        } elseif ($Mode === 'progress') throw new InvalidArgumentException('WBSを指定してください');
        self::CheckSnapshot($Existing, $Input['TasksSnapshot'] ?? null);
        $Known = [];
        foreach ($Existing as $Task) $Known[(string)$Task['taskid']] = $Task;
        $Assignees = [];
        if ($Id !== '') {
            $Rows = self::Query($Pdo, 'SELECT a.taskId, a.userId FROM WbsTaskAssignee a JOIN WbsTaskInfo t ON t.taskId = a.taskId WHERE t.wbsId = :id AND t.workId = :workId ORDER BY a.userId FOR UPDATE OF a', [':id' => $Id, ':workId' => $WorkId])->fetchAll();
            foreach ($Rows as $Row) $Assignees[(string)$Row['taskid']][] = $Row['userid'];
        }
        if ($Mode === 'progress') {
            if (!isset($Input['Tasks']) || !is_array($Input['Tasks']) || !$Input['Tasks']) throw new InvalidArgumentException('更新するタスクを指定してください');
            $Seen = [];
            foreach ($Input['Tasks'] as $Task) {
                if (!is_array($Task)) throw new InvalidArgumentException('タスク情報が不正です');
                $TaskId = self::Text($Task, 'TaskId');
                $Old = $Known[$TaskId] ?? null;
                if (!$Old || isset($Seen[$TaskId]) || self::Text($Task, 'UpdateDate') !== (string)$Old['updatedate']) throw new RuntimeException('タスクの更新情報が一致しません', 409);
                if (!in_array($UserId, $Assignees[$TaskId] ?? [], true)) throw new RuntimeException('自身が担当するタスクの進捗率のみ更新できます', 403);
                $Seen[$TaskId] = true;
                $Progress = self::Progress($Task);
                self::Query($Pdo, 'UPDATE WbsTaskInfo SET progress = :progress, updateDate = CURRENT_TIMESTAMP(3), updateUser = :user WHERE taskId = :id AND workId = :workId', [':progress' => $Progress, ':user' => $UserId, ':id' => $TaskId, ':workId' => $WorkId]);
                self::History($Pdo, $WorkId, $UserId, '更新', HistoryDetail::Update($Old['taskname'], ['Progress' => $Old['progress']], ['Progress' => $Progress], ['Progress' => '進捗率']));
            }
            $Saved = self::Query($Pdo, 'UPDATE WbsInfo SET updateDate = CURRENT_TIMESTAMP(3), updateUser = :user WHERE wbsId = :id AND workId = :workId RETURNING wbsId, updateDate', [':user' => $UserId, ':id' => $Id, ':workId' => $WorkId])->fetch();
        } else {
            $Values = self::Normalize($Input);
            $Tasks = $Values['Tasks']; unset($Values['Tasks']);
            foreach ($Tasks as $TaskId => $Task) {
                if (str_starts_with((string)$TaskId, 'draft:')) continue;
                if (!isset($Known[$TaskId]) || $Task['UpdateDate'] !== (string)$Known[$TaskId]['updatedate']) throw new RuntimeException('タスクの更新情報が一致しません', 409);
            }
            // BAN済み・他作品の参加者を担当者として保存しない。
            foreach ($Tasks as $Task) foreach ($Task['AssigneeIds'] as $Assignee) {
                if ($Assignee === $UserId) continue;
                if (!self::Query($Pdo, 'SELECT userId FROM CreaterList WHERE workId = :workId AND userId = :user AND userLockFlg = FALSE FOR SHARE', [':workId' => $WorkId, ':user' => $Assignee])->fetch()) throw new InvalidArgumentException('担当者に指定されたユーザーはこの作品の参加者ではありません');
            }
            $Params = [':workId' => $WorkId, ':user' => $UserId];
            foreach ($Values as $Key => $Value) $Params[':' . $Key] = $Value;
            if ($Parent) {
                $Params[':id'] = $Id;
                $Saved = self::Query($Pdo, 'UPDATE WbsInfo SET wbsName = :WbsName, description = :Description, startDate = :StartDate, endDate = :EndDate, updateDate = CURRENT_TIMESTAMP(3), updateUser = :user WHERE wbsId = :id AND workId = :workId RETURNING wbsId, updateDate', $Params)->fetch();
            } else {
                $Saved = self::Query($Pdo, 'INSERT INTO WbsInfo (workId,wbsName,description,startDate,endDate,indexNum,registDate,updateDate,registUser,updateUser) SELECT :workId,:WbsName,:Description,CAST(:StartDate AS DATE),CAST(:EndDate AS DATE),COALESCE(MAX(indexNum),-1)+1,CURRENT_TIMESTAMP(3),CURRENT_TIMESTAMP(3),:user,:user FROM WbsInfo WHERE workId = :workId RETURNING wbsId,updateDate', $Params)->fetch();
                $Id = (string)$Saved['wbsid'];
            }
            $Labels = ['WbsName' => 'WBS名', 'Description' => '内容', 'StartDate' => '開始予定日', 'EndDate' => '終了予定日'];
            $OldValues = $Parent ? ['WbsName' => $Parent['wbsname'], 'Description' => $Parent['description'], 'StartDate' => $Parent['startdate'], 'EndDate' => $Parent['enddate']] : [];
            self::History($Pdo, $WorkId, $UserId, $Parent ? '更新' : '登録', $Parent ? HistoryDetail::Update($Values['WbsName'], $OldValues, $Values, $Labels) : HistoryDetail::Register($Values['WbsName'], $Values, $Labels));
            $Resolved = [];
            $Indexes = [];
            // 新規の親を先に採番し、クライアント仮IDを実IDへ置き換える。
            $Ordered = array_filter($Tasks, static fn($Task) => $Task['ParentTaskId'] === '') + array_filter($Tasks, static fn($Task) => $Task['ParentTaskId'] !== '');
            foreach ($Ordered as $TaskId => $Task) {
                $ParentKey = $Task['ParentTaskId'];
                $Index = $Indexes[$ParentKey] ?? 0; $Indexes[$ParentKey] = $Index + 1;
                $Params = [':workId' => $WorkId, ':wbsId' => $Id, ':user' => $UserId, ':parentId' => $ParentKey === '' ? null : $Resolved[$ParentKey], ':name' => $Task['TaskName'], ':description' => $Task['Description'], ':start' => $Task['StartDate'], ':end' => $Task['EndDate'], ':progress' => $Task['Progress'], ':index' => $Index];
                if (isset($Known[$TaskId])) {
                    $Params[':id'] = $TaskId;
                    $Result = self::Query($Pdo, 'UPDATE WbsTaskInfo SET parentTaskId = :parentId, taskName = :name, description = :description, startDate = :start, endDate = :end, progress = :progress, indexNum = :index, updateDate = CURRENT_TIMESTAMP(3), updateUser = :user WHERE taskId = :id AND wbsId = :wbsId AND workId = :workId RETURNING taskId', $Params)->fetch();
                } else {
                    $Result = self::Query($Pdo, 'INSERT INTO WbsTaskInfo (workId,wbsId,parentTaskId,taskName,description,startDate,endDate,progress,indexNum,registDate,updateDate,registUser,updateUser) VALUES (:workId,:wbsId,:parentId,:name,:description,:start,:end,:progress,:index,CURRENT_TIMESTAMP(3),CURRENT_TIMESTAMP(3),:user,:user) RETURNING taskId', $Params)->fetch();
                }
                $RealId = $Result['taskid']; $Resolved[(string)$TaskId] = $RealId;
                self::Query($Pdo, 'DELETE FROM WbsTaskAssignee WHERE taskId = :id', [':id' => $RealId]);
                foreach ($Task['AssigneeIds'] as $Assignee) self::Query($Pdo, 'INSERT INTO WbsTaskAssignee (taskId,userId,registDate,updateDate,registUser,updateUser) VALUES (:id,:assignee,CURRENT_TIMESTAMP(3),CURRENT_TIMESTAMP(3),:user,:user)', [':id' => $RealId, ':assignee' => $Assignee, ':user' => $UserId]);
                $Display = ['TaskName' => $Task['TaskName'], 'Description' => $Task['Description'], 'ParentTaskName' => $ParentKey === '' ? '' : $Tasks[$ParentKey]['TaskName'], 'StartDate' => $Task['StartDate'], 'EndDate' => $Task['EndDate'], 'Progress' => $Task['Progress'], 'Assignees' => implode('、', $Task['AssigneeIds'])];
                $Old = $Known[$TaskId] ?? null;
                $OldDisplay = $Old ? ['TaskName' => $Old['taskname'], 'Description' => $Old['description'], 'ParentTaskName' => empty($Old['parenttaskid']) ? '' : ($Known[(string)$Old['parenttaskid']]['taskname'] ?? ''), 'StartDate' => $Old['startdate'], 'EndDate' => $Old['enddate'], 'Progress' => $Old['progress'], 'Assignees' => implode('、', $Assignees[$TaskId] ?? [])] : [];
                $TaskLabels = ['TaskName' => 'タスク名', 'Description' => '内容', 'ParentTaskName' => '親タスク', 'StartDate' => '開始予定日', 'EndDate' => '終了予定日', 'Progress' => '進捗率', 'Assignees' => '担当者'];
                self::History($Pdo, $WorkId, $UserId, $Old ? '更新' : '登録', $Old ? HistoryDetail::Update($Task['TaskName'], $OldDisplay, $Display, $TaskLabels) : HistoryDetail::Register($Task['TaskName'], $Display, $TaskLabels));
            }
            // 保持する子の付け替え後に削除する。CASCADEで保持行を消さない。
            foreach ($Known as $TaskId => $Old) if (!isset($Tasks[$TaskId])) {
                self::Query($Pdo, 'DELETE FROM WbsTaskInfo WHERE taskId = :id AND wbsId = :wbsId', [':id' => $TaskId, ':wbsId' => $Id]);
                self::History($Pdo, $WorkId, $UserId, '削除', HistoryDetail::Delete($Old['taskname']));
            }
        }
        self::Query($Pdo, 'UPDATE WorkInfo SET updateDate = CURRENT_TIMESTAMP(3), updateUser = :user WHERE workId = :workId', [':user' => $UserId, ':workId' => $WorkId]);
        return ['WbsId' => (int)$Saved['wbsid'], 'UpdateDate' => $Saved['updatedate']];
    }
}
