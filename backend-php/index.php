<?php
require_once __DIR__ . '/db.php';
send_cors();

json_out([
    'status' => 'success',
    'service' => 'PHP Backend Service',
    'message' => 'PHP 服务已启动',
    'timestamp' => date('Y-m-d H:i:s')
]);