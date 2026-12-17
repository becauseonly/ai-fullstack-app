<?php
require_once __DIR__ . '/db.php';
send_cors();

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ============ 健康检查 ============ */
if ($action === 'ping') {
    json_out(['status' => 'success', 'time' => date('Y-m-d H:i:s')]);
}

/* ============ 注册 ============ */
if ($action === 'register' && $method === 'POST') {
    $body = read_json_body();
    $username = trim($body['username'] ?? '');
    $password = $body['password'] ?? '';

    if (strlen($username) < 3 || strlen($username) > 24) {
        json_out(['error' => '用户名长度需 3-24 位'], 400);
    }
    if (strlen($password) < 6) {
        json_out(['error' => '密码至少 6 位'], 400);
    }

    $res = with_db(function (&$db) use ($username, $password) {
        foreach ($db['users'] as $u) {
            if ($u['username'] === $username) {
                return ['error' => '用户名已被占用'];
            }
        }

        $id = $db['nextIds']['user']++;
        $db['users'][] = [
            'id' => $id,
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => time()
        ];

        return ['user' => ['id' => $id, 'username' => $username]];
    });

    if (isset($res['error'])) {
        json_out(['error' => $res['error']], 409);
    }

    json_out([
        'token' => make_token($res['user']['id']),
        'user' => $res['user']
    ], 201);
}

/* ============ 登录 ============ */
if ($action === 'login' && $method === 'POST') {
    $body = read_json_body();
    $username = trim($body['username'] ?? '');
    $password = $body['password'] ?? '';

    $user = with_db(function (&$db) use ($username, $password) {
        foreach ($db['users'] as $u) {
            if ($u['username'] === $username) {
                if (password_verify($password, $u['password_hash'])) {
                    return ['id' => (int)$u['id'], 'username' => $u['username']];
                }
                return null;
            }
        }
        return null;
    });

    if (!$user) {
        json_out(['error' => '用户名或密码错误'], 401);
    }

    json_out([
        'token' => make_token($user['id']),
        'user' => $user
    ]);
}

/* ============ 当前用户 ============ */
if ($action === 'me' && $method === 'GET') {
    $user = require_auth();
    json_out($user);
}

/* ============ 获取会话与消息 ============ */
if ($action === 'sessions' && $method === 'GET') {
    $user = require_auth();
    $uid = (int)$user['id'];

    $sessions = with_db(function (&$db) use ($uid) {
        $out = [];

        foreach ($db['sessions'] as $s) {
            if ((int)$s['user_id'] !== $uid) continue;

            $msgs = [];
            foreach ($db['messages'] as $m) {
                if ($m['session_id'] === $s['id']) {
                    $msgs[] = [
                        'id' => (int)$m['id'],
                        'role' => $m['role'],
                        'content' => $m['content']
                    ];
                }
            }

            usort($msgs, fn($a, $b) => $a['id'] <=> $b['id']);

            $out[] = [
                'id' => $s['id'],
                'title' => $s['title'],
                'pinned' => (bool)$s['pinned'],
                'updatedAt' => (int)$s['updated_at'],
                'messages' => $msgs
            ];
        }

        usort($out, fn($a, $b) => $b['updatedAt'] <=> $a['updatedAt']);
        return $out;
    });

    json_out(['sessions' => $sessions]);
}

/* ============ 新建会话 ============ */
if ($action === 'session_create' && $method === 'POST') {
    $user = require_auth();
    $uid = (int)$user['id'];
    $body = read_json_body();
    $title = trim($body['title'] ?? '新会话');
    if ($title === '') $title = '新会话';

    $session = with_db(function (&$db) use ($uid, $title) {
        $id = 'sess_' . bin2hex(random_bytes(6));

        $s = [
            'id' => $id,
            'user_id' => $uid,
            'title' => $title,
            'pinned' => 0,
            'updated_at' => time()
        ];
        $db['sessions'][] = $s;

        $mid = $db['nextIds']['msg']++;
        $welcome = [
            'id' => $mid,
            'session_id' => $id,
            'user_id' => $uid,
            'role' => 'ai',
            'content' => '你好！我是企业级 AI 知识库助手。点击左侧上传 PDF/TXT 文档后即可基于文档提问。',
            'created_at' => time()
        ];
        $db['messages'][] = $welcome;

        return [
            'id' => $id,
            'title' => $title,
            'pinned' => false,
            'updatedAt' => $s['updated_at'],
            'messages' => [[
                'id' => (int)$welcome['id'],
                'role' => 'ai',
                'content' => $welcome['content']
            ]]
        ];
    });

    json_out(['session' => $session], 201);
}

/* ============ 更新会话 ============ */
if ($action === 'session_update' && $method === 'POST') {
    $user = require_auth();
    $uid = (int)$user['id'];
    $body = read_json_body();
    $id = $body['id'] ?? '';

    if (!$id) {
        json_out(['error' => '缺少会话 ID'], 400);
    }

    $ok = with_db(function (&$db) use ($uid, $id, $body) {
        foreach ($db['sessions'] as &$s) {
            if ($s['id'] === $id && (int)$s['user_id'] === $uid) {
                if (isset($body['title'])) {
                    $title = trim((string)$body['title']);
                    if ($title !== '') {
                        $s['title'] = function_exists('mb_substr')
                            ? mb_substr($title, 0, 40)
                            : substr($title, 0, 40);
                    }
                }

                if (isset($body['pinned'])) {
                    $s['pinned'] = $body['pinned'] ? 1 : 0;
                }

                $s['updated_at'] = time();
                return true;
            }
        }
        return false;
    });

    if (!$ok) {
        json_out(['error' => '会话不存在'], 404);
    }

    json_out(['status' => 'success']);
}

/* ============ 删除会话 ============ */
if ($action === 'session_delete' && $method === 'POST') {
    $user = require_auth();
    $uid = (int)$user['id'];
    $body = read_json_body();
    $ids = $body['ids'] ?? [];

    if (!is_array($ids) || count($ids) === 0) {
        json_out(['error' => '缺少 ids'], 400);
    }

    with_db(function (&$db) use ($uid, $ids) {
        $db['sessions'] = array_values(array_filter($db['sessions'], function ($s) use ($uid, $ids) {
            return !((int)$s['user_id'] === $uid && in_array($s['id'], $ids, true));
        }));

        $db['messages'] = array_values(array_filter($db['messages'], function ($m) use ($uid, $ids) {
            return !((int)$m['user_id'] === $uid && in_array($m['session_id'], $ids, true));
        }));
    });

    json_out(['status' => 'success']);
}

/* ============ 添加消息 ============ */
if ($action === 'message_add' && $method === 'POST') {
    $user = require_auth();
    $uid = (int)$user['id'];
    $body = read_json_body();

    $sessionId = $body['session_id'] ?? '';
    $role = $body['role'] ?? '';
    $content = (string)($body['content'] ?? '');

    if (!$sessionId || !in_array($role, ['user', 'ai'], true)) {
        json_out(['error' => '参数错误'], 400);
    }

    $msg = with_db(function (&$db) use ($uid, $sessionId, $role, $content) {
        $found = false;

        foreach ($db['sessions'] as &$s) {
            if ($s['id'] === $sessionId && (int)$s['user_id'] === $uid) {
                $s['updated_at'] = time();
                $found = true;
                break;
            }
        }

        if (!$found) return null;

        $mid = $db['nextIds']['msg']++;
        $m = [
            'id' => $mid,
            'session_id' => $sessionId,
            'user_id' => $uid,
            'role' => $role,
            'content' => $content,
            'created_at' => time()
        ];

        $db['messages'][] = $m;

        return [
            'id' => $mid,
            'role' => $role,
            'content' => $content
        ];
    });

    if (!$msg) {
        json_out(['error' => '会话不存在'], 404);
    }

    json_out(['message' => $msg], 201);
}

/* ============ 修改用户消息并截断后续消息 ============ */
if ($action === 'message_truncate' && $method === 'POST') {
    $user = require_auth();
    $uid = (int)$user['id'];
    $body = read_json_body();

    $sessionId = $body['session_id'] ?? '';
    $keepCountRaw = $body['keep_count'] ?? null;
    $hasContent = array_key_exists('content', $body);
    $content = null;

    if (!$sessionId || $keepCountRaw === null || !is_numeric($keepCountRaw)) {
        json_out(['error' => '参数错误'], 400);
    }

    $keepCount = (int)$keepCountRaw;
    if ($keepCount < 0) {
        json_out(['error' => 'keep_count 不能小于 0'], 400);
    }

    if ($hasContent) {
        if (!is_string($body['content'])) {
            json_out(['error' => 'content 必须是字符串'], 400);
        }
        $content = trim($body['content']);
        if ($content === '') {
            json_out(['error' => '消息内容不能为空'], 400);
        }
    }

    $result = with_db(function (&$db) use ($uid, $sessionId, $keepCount, $hasContent, $content) {
        $sessionIndex = null;
        foreach ($db['sessions'] as $i => $s) {
            if ($s['id'] === $sessionId && (int)$s['user_id'] === $uid) {
                $sessionIndex = $i;
                break;
            }
        }

        if ($sessionIndex === null) {
            return ['error' => '会话不存在', 'code' => 404];
        }

        // 该会话的消息按 id 升序排列（即对话顺序）
        $msgs = [];
        foreach ($db['messages'] as $m) {
            if ($m['session_id'] === $sessionId && (int)$m['user_id'] === $uid) {
                $msgs[] = $m;
            }
        }
        usort($msgs, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);

        $total = count($msgs);
        if ($keepCount > $total) {
            return ['error' => 'keep_count 超出消息数量', 'code' => 400];
        }

        $kept = array_slice($msgs, 0, $keepCount);
        $targetId = null;

        if ($hasContent) {
            if ($keepCount === 0) {
                return ['error' => '没有可更新的消息', 'code' => 400];
            }

            $lastKept = $kept[$keepCount - 1];
            if ($lastKept['role'] !== 'user') {
                return ['error' => '只能修改用户消息', 'code' => 400];
            }
            $targetId = (int)$lastKept['id'];
        }

        $keepIds = [];
        foreach ($kept as $m) {
            $keepIds[(int)$m['id']] = true;
        }

        $newMessages = [];
        foreach ($db['messages'] as $m) {
            if ($m['session_id'] === $sessionId && (int)$m['user_id'] === $uid) {
                if (!isset($keepIds[(int)$m['id']])) {
                    continue;
                }
                if ($targetId !== null && (int)$m['id'] === $targetId) {
                    $m['content'] = $content;
                }
            }
            $newMessages[] = $m;
        }

        $db['messages'] = $newMessages;
        $db['sessions'][$sessionIndex]['updated_at'] = time();

        return [
            'status' => 'success',
            'kept' => $keepCount,
            'removed' => $total - $keepCount,
            'content_updated' => $hasContent,
        ];
    });

    if (isset($result['error'])) {
        json_out(['error' => $result['error']], $result['code'] ?? 400);
    }

    json_out($result);
}

/* ============ 文档列表 ============ */
if ($action === 'docs' && $method === 'GET') {
    $user = require_auth();
    $uid = (int)$user['id'];

    $docs = with_db(function (&$db) use ($uid) {
        $out = [];

        foreach ($db['documents'] as $d) {
            if ((int)$d['user_id'] === $uid) {
                $out[] = [
                    'id' => (int)$d['id'],
                    'filename' => $d['filename'],
                    'original_name' => $d['original_name'],
                    'size' => (int)$d['size'],
                    'uploaded_at' => (int)$d['uploaded_at']
                ];
            }
        }

        usort($out, fn($a, $b) => $b['uploaded_at'] <=> $a['uploaded_at']);
        return $out;
    });

    json_out(['docs' => $docs]);
}

/* ============ 上传文档 ============ */
if ($action === 'upload' && $method === 'POST') {
    $user = require_auth();
    $uid = (int)$user['id'];

    if (!isset($_FILES['document'])) {
        json_out(['error' => '未接收到文件'], 400);
    }

    $file = $_FILES['document'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_out(['error' => '文件上传出错'], 400);
    }
    if ($file['size'] > 15 * 1024 * 1024) {
        json_out(['error' => '文件不能超过 15MB'], 400);
    }

    $orig = basename($file['name']);
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));

    if (!in_array($ext, ['txt', 'pdf'], true)) {
        json_out(['error' => '仅支持 .txt / .pdf 文件'], 400);
    }

    $uploadDir = __DIR__ . '/uploads/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $orig);
    if ($safe === '') $safe = 'file.' . $ext;

    $uniqueName = 'u' . $uid . '_' . uniqid('doc_', true) . '_' . $safe;
    $dest = $uploadDir . $uniqueName;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        json_out(['error' => '保存文件失败'], 500);
    }

    $doc = with_db(function (&$db) use ($uid, $uniqueName, $orig, $file) {
        $id = $db['nextIds']['doc']++;

        $item = [
            'id' => $id,
            'user_id' => $uid,
            'filename' => $uniqueName,
            'original_name' => $orig,
            'size' => (int)$file['size'],
            'uploaded_at' => time()
        ];

        $db['documents'][] = $item;
        return $item;
    });

    json_out(['status' => 'success', 'doc' => $doc], 201);
}

/* ============ 删除文档 ============ */
if ($action === 'delete_doc' && $method === 'POST') {
    $user = require_auth();
    $uid = (int)$user['id'];
    $body = read_json_body();
    $id = (int)($body['id'] ?? 0);

    if ($id <= 0) {
        json_out(['error' => '缺少文档 ID'], 400);
    }

    $removed = with_db(function (&$db) use ($uid, $id) {
        $target = null;
        $newDocs = [];

        foreach ($db['documents'] as $d) {
            if ((int)$d['id'] === $id && (int)$d['user_id'] === $uid) {
                $target = $d;
            } else {
                $newDocs[] = $d;
            }
        }

        $db['documents'] = $newDocs;
        return $target;
    });

    if (!$removed) {
        json_out(['error' => '文档不存在'], 404);
    }

    $path = __DIR__ . '/uploads/' . $removed['filename'];
    if (file_exists($path)) {
        @unlink($path);
    }

    json_out(['status' => 'success', 'removed' => $removed]);
}

json_out(['error' => '未知接口: ' . $action], 404);
