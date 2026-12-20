<?php
require_once __DIR__ . '/ExportFileName.php';

/** 作品資料・ストーリー・プロットで共有するMarkdown出力処理。 */
final class MarkdownDocument
{
    /** 登録値をプレーンテキストとして表示し、表の区切りやHTMLとして解釈させない。 */
    private static function Text($Value, string $LineBreak = ' '): string
    {
        $Text = strtr((string) ($Value ?? ''), [
            '&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '\\' => '\\\\', '|' => '\\|',
            '*' => '\\*', '_' => '\\_', '~' => '\\~', '`' => '\\`', '[' => '\\[', ']' => '\\]', '#' => '\\#',
        ]);
        return str_replace(["\r\n", "\r", "\n"], $LineBreak, $Text);
    }

    public static function Heading(string $Title, int $Level = 1): string
    {
        return str_repeat('#', $Level) . ' ' . self::Text($Title) . "\n\n";
    }

    /** 複数行のセルには改行タグを使い、各データ行をMarkdown上の1行に収める。 */
    public static function Table(array $Headers, array $Rows, bool $NewLine): string
    {
        $Header = '| ' . implode(' | ', array_map([self::class, 'Text'], $Headers)) . ' |';
        $Separator = '| ' . implode(' | ', array_fill(0, count($Headers), '---')) . ' |';
        $Lines = [$Header, $Separator];
        foreach ($Rows as $Row) {
            $Cells = [];
            foreach ($Row as $Value) {
                $CellLines = is_array($Value) ? $Value : [$Value];
                if (!$CellLines || (!is_array($Value) && trim((string) $Value) === '')) {
                    $CellLines = ['未設定'];
                }
                $Cells[] = implode('<br>', array_map(
                    static fn($Line): string => self::Text($Line, $NewLine ? '<br>' : ' '),
                    $CellLines
                ));
            }
            $Lines[] = '| ' . implode(' | ', $Cells) . ' |';
        }
        return implode("\n", $Lines) . "\n\n";
    }

    public static function File(string $Markdown, string $FileName): array
    {
        return ['FileData' => base64_encode(rtrim($Markdown) . "\n"), 'FileName' => ExportFileName::Build($FileName, 'md'),
            'MimeType' => 'text/markdown; charset=UTF-8'];
    }

    public static function Narrative(string $WorkTitle, string $Name, string $Kind, array $Rows,
        bool $NewLine, bool $Cover): array
    {
        $Markdown = self::Heading($Cover ? $WorkTitle . ' ' . $Name : $Name);
        if ($Cover) {
            $Markdown .= $Kind . '資料' . "\n\n作成日 " . date('Y年m月d日') . "\n\n";
        }
        $Markdown .= $Rows
            ? self::Table(['行', '内容'], array_map(static fn(array $Row): array => [$Row['Heading'], $Row['Content']], $Rows), $NewLine)
            : "データがありません\n";
        return self::File($Markdown, $Name);
    }
}
