<?php

/** 出力時点のUnix時刻をミリ秒単位で付ける。 */
final class ExportFileName
{
    public static function Build(string $Title, string $Extension): string
    {
        $Title = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|'], '_', $Title);
        return $Title . '_' . (new DateTimeImmutable())->format('Uv') . '.' . $Extension;
    }
}
