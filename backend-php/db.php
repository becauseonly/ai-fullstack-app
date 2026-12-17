<?php
function send_cors() {
    header("Access-Control-Allow-Origin: *");
    header("Content-Type: application/json; charset=UTF-8");
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization");
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

function json_out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body() {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

const SECRET_KEY = 'ai_kb_php_secret_2026';

function db_file() {
    $dir = __DIR__ . '/storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return $dir . '/db.json';
}

function db_default_data() {
    return [
        'nextIds' => ['user' => 2, 'doc' => 1, 'msg' => 1],
        'users' => [
            [
                'id' => 1,
                'username' => 'demo',
                'password_hash' => password_hash('123456', PASSWORD_DEFAULT),
                'created_at' => time()
            ]
        ],
        'sessions' => [],
        'messages' => [],
        'documents' => []
    ];
}

function db_init() {
    $file = db_file();
    if (file_exists($file)) {
        return;
    }

    // 用 x 模式原子创建，避免并发首次请求互相覆盖
    $fp = @fopen($file, 'x');
    if (!$fp) {
        return; // 其它请求已创建
    }

    flock($fp, LOCK_EX);
    fwrite($fp, json_encode(db_default_data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

function db_normalize(&$db) {
    if (!isset($db['nextIds']) || !is_array($db['nextIds'])) {
        $db['nextIds'] = ['user' => 2, 'doc' => 1, 'msg' => 1];
    }
    if (!isset($db['nextIds']['user'])) $db['nextIds']['user'] = 2;
    if (!isset($db['nextIds']['doc'])) $db['nextIds']['doc'] = 1;
    if (!isset($db['nextIds']['msg'])) $db['nextIds']['msg'] = 1;

    if (!isset($db['users']) || !is_array($db['users'])) $db['users'] = [];
    if (!isset($db['sessions']) || !is_array($db['sessions'])) $db['sessions'] = [];
    if (!isset($db['messages']) || !is_array($db['messages'])) $db['messages'] = [];
    if (!isset($db['documents']) || !is_array($db['documents'])) $db['documents'] = [];
}

function with_db(callable $fn) {
    db_init();
    $file = db_file();
    $fp = fopen($file, 'c+');
    if (!$fp) {
        json_out(['error' => '无法打开数据库文件'], 500);
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        json_out(['error' => '无法锁定数据库文件'], 500);
    }

    // 使用 fstat 而不是 filesize，避免 stat 缓存导致读到旧长度
    $stat = fstat($fp);
    $size = $stat ? (int)$stat['size'] : 0;
    rewind($fp);
    $raw = $size > 0 ? stream_get_contents($fp, $size) : '';
    if ($raw === false) {
        $raw = '';
    }

    $db = null;
    if (trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $db = $decoded;
        }
    }

    if (!is_array($db)) {
        if (trim($raw) !== '') {
            // 非空但无法解析：备份后报错，避免静默重置导致数据丢失
            flock($fp, LOCK_UN);
            fclose($fp);
            @copy($file, $file . '.corrupt.' . date('Ymd-His'));
            json_out(['error' => '数据库文件损坏，已备份并中止本次请求'], 500);
        }
        $db = db_default_data();
    }

    db_normalize($db);

    $result = $fn($db);

    $encoded = json_encode(
        $db,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($encoded === false) {
        flock($fp, LOCK_UN);
        fclose($fp);
        json_out(['error' => '数据库编码失败'], 500);
    }

    // 关键：只有内容真的发生变化时才落盘。
    // 这样 me / sessions / docs 等只读请求不会重写 db.json，
    // 避免 Live Server 监听 db.json 时出现「加载 -> 写文件 -> 自动刷新」的死循环。
    if ($encoded !== $raw) {
        if (!rewind($fp) || !ftruncate($fp, 0)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            json_out(['error' => '写入数据库失败'], 500);
        }

        $written = fwrite($fp, $encoded);
        fflush($fp);

        if ($written === false || $written !== strlen($encoded)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            json_out(['error' => '写入数据库失败'], 500);
        }
    }

    flock($fp, LOCK_UN);
    fclose($fp);

    return $result;
}

/* ============ JWT ============ */
function b64u_enc($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64u_dec($data) {
    $pad = strlen($data) % 4;
    if ($pad) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($data, '-_', '+/'));
}

function make_token($uid) {
    $header = b64u_enc(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $payload = b64u_enc(json_encode(['uid' => $uid, 'exp' => time() + 7 * 86400]));
    $sig = b64u_enc(hash_hmac('sha256', "$header.$payload", SECRET_KEY, true));
    return "$header.$payload.$sig";
}

function verify_token($token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;

    [$h, $p, $s] = $parts;
    $expected = b64u_enc(hash_hmac('sha256', "$h.$p", SECRET_KEY, true));
    if (!hash_equals($expected, $s)) return null;

    $payload = json_decode(b64u_dec($p), true);
    if (!is_array($payload)) return null;
    if (($payload['exp'] ?? 0) < time()) return null;

    return (int)($payload['uid'] ?? 0);
}

function require_auth() {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/Bearer\s+(\S+)/i', $header, $m)) {
        json_out(['error' => '未登录'], 401);
    }

    $uid = verify_token($m[1]);
    if (!$uid) {
        json_out(['error' => '登录已过期或令牌无效'], 401);
    }

    $user = with_db(function (&$db) use ($uid) {
        foreach ($db['users'] as $u) {
            if ((int)$u['id'] === $uid) {
                return [
                    'id' => (int)$u['id'],
                    'username' => $u['username']
                ];
            }
        }
        return null;
    });

    if (!$user) {
        json_out(['error' => '用户不存在'], 401);
    }

    return $user;
}
