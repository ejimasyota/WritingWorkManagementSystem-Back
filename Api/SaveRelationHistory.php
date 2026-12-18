<?php
// 図全体の排他制御を迂回する旧クライアントからの書き込みを防ぐ。
require_once __DIR__ . '/../Common/Response.php';
Response::Error('相関図の保存方式が変更されました。画面を再読み込みしてください', 410);
