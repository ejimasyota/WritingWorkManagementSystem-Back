<?php

/**
 * 一覧の名前検索用に、入力文字をそのまま部分一致で検索するパターンを返す。
 * SQL側では ILIKE と ESCAPE '/' を指定する。
 */
function listNameSearchPattern($value): ?string
{
    if (!is_string($value) || trim($value) === '') {
        return null;
    }

    return '%' . strtr(trim($value), ['/' => '//', '%' => '/%', '_' => '/_']) . '%';
}
