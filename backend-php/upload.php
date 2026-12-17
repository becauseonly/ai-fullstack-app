<?php
require_once __DIR__ . '/db.php';
send_cors();

json_out([
    'status' => 'error',
    'message' => '请使用 /api.php?action=upload 上传文件'
], 400);