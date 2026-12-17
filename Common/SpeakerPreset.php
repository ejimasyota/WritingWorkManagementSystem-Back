<?php

/** 作品内で再利用する話者名。保存済みの本文は選択時の名前を保持する。 */
final class SpeakerPreset
{
    public static function Name($Value): string
    {
        $Name = is_string($Value) ? trim($Value) : '';
        if ($Name === '' || mb_strlen($Name) > 255 || preg_match('/[\x00-\x1F\x7F]/u', $Name)) {
            throw new InvalidArgumentException('汎用キャラ名は改行を含まない1～255文字で入力してください');
        }
        return $Name;
    }

    public static function Register(PDO $Pdo, string $WorkId, array $Names): void
    {
        if (!$Names) return;
        // 同じ作品の同名候補は再利用する。複数名を登録する場合はロック順を統一する。
        sort($Names, SORT_STRING);
        $Stmt = $Pdo->prepare('INSERT INTO SpeakerPresetInfo (workId, speakerName)
            VALUES (:workId, :speakerName) ON CONFLICT (workId, speakerName) DO NOTHING');
        foreach (array_unique($Names) as $Name) {
            $Stmt->execute([':workId' => $WorkId, ':speakerName' => $Name]);
        }
    }

    public static function Names(PDO $Pdo, string $WorkId): array
    {
        $Stmt = $Pdo->prepare('SELECT speakerName FROM SpeakerPresetInfo WHERE workId = :workId ORDER BY displayOrder NULLS LAST, speakerName');
        $Stmt->execute([':workId' => $WorkId]);
        return $Stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
