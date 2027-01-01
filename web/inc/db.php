<?php

date_default_timezone_set('Asia/Shanghai');
// 生产默认不向浏览器泄露错误/路径（安全报告 VULN-06）；本地调试可设环境变量 LW_DEBUG=1
if (PHP_SAPI !== 'cli' && getenv('LW_DEBUG') !== '1') {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
    @ini_set('log_errors', '1');
}
require_once __DIR__ . '/maintenance.php';

// 维护模式：更新期间拒绝普通读写请求；管理后台/状态/版本接口保持可用。
if (PHP_SAPI !== 'cli' && lwInMaintenance()) {
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (!in_array($script, ['admin.php', 'update_status.php', 'version.php'], true)) {
        http_response_code(503);
        header('Retry-After: 60');
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>系统维护中</title></head>'
            . '<body style="font-family:system-ui,sans-serif;background:#fdfbf7;color:#2d2d2d;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;">'
            . '<div style="text-align:center;padding:24px;"><h1 style="font-size:24px;">系统维护中</h1><p style="color:#666;">管理员正在更新系统，请稍后刷新页面。</p></div>'
            . '</body></html>';
        exit;
    }
}

// HTML/JSON 页面一律禁止浏览器缓存：定位/列表等数据是服务端渲染，
// 缓存会导致"新建任务后定位仍是旧位置"等不刷新问题（图片等静态资源在各自端点单独设长缓存）。
if (PHP_SAPI !== 'cli') {
    header('Cache-Control: no-store');
    // 公网部署的基础安全响应头（不启用严格 CSP，避免破坏现有内联脚本）
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}
require_once __DIR__ . '/input.php';
/**
 * ============================================================
 * 数据库访问层 (Database Access Layer)
 * ============================================================
 * 
 * 使用 JSON 文件存储数据，按班级隔离为独立子目录。
 * 数据目录: /data/
 * 
 * 目录结构:
 *   data/
 *   ├── classes.json              — 全局班级注册表
 *   ├── settings.json             — 全局设置 (键名: {功能}_{classId} 或全局键)
 *   ├── app_data.json             — APP 用户/token (全局)
 *   ├── app_versions.json         — APP 版本发布日志 (全局)
 *   ├── exports.json + exports/   — 临时导出文件与 token (全局)
 *   ├── ratelimit.json            — 限流计数 (全局)
 *   └── classes/
 *       └── {classId}/
 *           ├── words.json            — 单词数组
 *           ├── tasks.json            — 任务 (关联数组, key=taskId)
 *           ├── history.json          — 班级史记
 *           ├── gallery.json          — 图集元数据
 *           ├── personal_history_{uid}.json — 个人列传
 *           └── uploads/              — 上传图片
 * 
 * 写入采用原子操作 (临时文件 + rename)，防止并发写入导致数据损坏。
 * 班级数据通过 update() 在 .lock 文件锁内读取-修改-写回，避免并发覆盖。
 * 所有读取无锁；若文件不存在返回空数组，由调用方处理默认值。
 * 
 * 维护注意:
 *   - 班级相关数据用 classDataFile() / updateClassData() 等方法，自动归入子目录
 *   - 全局数据用 read() / write() / update()，留在 data/ 根
 *   - 不要直接操作文件路径，始终通过本类访问
 * ============================================================
 */
class Database {
    /** @var string 数据文件存放目录 (含末尾分隔符) */
    private static $dataPath = __DIR__ . '/../data/';

    /** 2.6.0：请求内读缓存（同一请求重复读取同一 JSON 不再反复解析；写入时同步失效/更新） */
    private static $readCache = [];

    /** @var string 班级数据子目录名 (data/classes/) */
    private static $classesDir = 'classes';

    /**
     * 获取全局数据文件的完整路径
     * @param string $filename 文件名 (如 'classes.json')
     * @return string 完整路径
     */
    public static function getFilePath($filename) {
        self::validateFilename($filename);
        return self::$dataPath . $filename;
    }

    /**
     * 获取班级子目录的完整路径
     * @param string $classId 班级ID
     * @return string 完整路径 (不含末尾分隔符)
     */
    public static function getClassDir($classId) {
        $classId = self::validateClassId($classId);
        return self::$dataPath . self::$classesDir . '/' . $classId;
    }

    /**
     * 构造班级数据文件名 (相对 data/ 的路径，供 read/write/update 使用)
     * @param string $classId 班级ID
     * @param string $key 数据键 (如 'words', 'tasks', 'history', 'gallery')
     * @return string 相对路径 (如 'classes/{classId}/words.json')
     */
    public static function classDataFile($classId, $key) {
        $classId = self::validateClassId($classId);
        $key = (string)$key;
        if (!preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/D', $key)) {
            throw new InvalidArgumentException('Invalid class data key');
        }
        return self::$classesDir . '/' . $classId . '/' . $key . '.json';
    }

    /** @throws InvalidArgumentException */
    private static function validateFilename($filename) {
        // 允许 data/ 根的全局文件，也允许 classes/{cid}/ 子目录路径
        if (!is_string($filename)) {
            throw new InvalidArgumentException('Invalid JSON filename');
        }
        // 形如 classes/{id}/key.json 的子目录路径
        if (preg_match('#\Aclasses/([A-Za-z0-9][A-Za-z0-9_-]*)/([A-Za-z0-9_][A-Za-z0-9_.-]*)\.json\z#D', $filename, $m)) {
            return;
        }
        // 形如 name.json 的根文件
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\.json\z/D', $filename) || basename($filename) !== $filename) {
            throw new InvalidArgumentException('Invalid JSON filename');
        }
    }

    /** @throws InvalidArgumentException */
    private static function validateId($id, $type) {
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D', $id)) {
            throw new InvalidArgumentException('Invalid ' . $type . ' ID');
        }
        return $id;
    }

    /** @return string */
    public static function validateClassId($classId) { return self::validateId($classId, 'class'); }
    /** @return string */
    public static function validateUserId($userId) { return self::validateId($userId, 'user'); }

    /**
     * 读取 JSON 数据文件
     * 文件不存在时返回空数组；读取失败或 JSON 损坏时抛出异常。
     * @param string $filename 文件名
     * @return array 解析后的数据
     */
    public static function read($filename) {
        if (array_key_exists($filename, self::$readCache)) return self::$readCache[$filename];
        $file = self::getFilePath($filename);
        if (!file_exists($file)) {
            return self::$readCache[$filename] = [];
        }
        $content = file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException('Unable to read JSON file: ' . $filename);
        }
        $data = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            throw new RuntimeException('Invalid JSON file: ' . $filename);
        }
        return self::$readCache[$filename] = $data;
    }

    /**
     * 原子写入 JSON 数据文件
     * 先写入临时文件 (带排他锁)，再 rename 覆盖目标文件。
     * 保证写入过程中不会出现数据损坏或并发覆盖。
     * @param string $filename 文件名
     * @param array  $data     待写入的数据
     * @return bool 写入是否成功
     */
    public static function write($filename, $data) {
        $file = self::getFilePath($filename);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($json === false) return false;
        // 原子写入: 临时文件 + 排他锁 + rename
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        // 临时文件名唯一，写入无需文件锁；部分文件系统（Android FUSE / 网络盘）不支持 LOCK_EX
        if (@file_put_contents($tmp, $json) === false) { @unlink($tmp); return false; }
        if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
        self::$readCache[$filename] = $data;
        return true;
    }

    /**
     * 在文件锁内读取、修改并写回，避免并发请求互相覆盖。
     * 回调返回更新后的数组；返回 null 表示不写入。
     */
    public static function update($filename, callable $callback) {
        $file = self::getFilePath($filename);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $lock = @fopen($file . '.lock', 'c');
        $locked = false;
        if ($lock !== false) $locked = @flock($lock, LOCK_EX);
        // flock 在 Android FUSE / 部分网络盘上不可用：降级为无锁读改写
        // （write() 仍是唯一临时文件 + rename 原子替换，不会出现半写 JSON）
        try {
            // 锁内必须重新读盘，避免使用请求内缓存覆盖其它并发写入
            unset(self::$readCache[$filename]);
            $data = self::read($filename);
            $updated = $callback($data);
            if ($updated === null) return $data;
            if (!is_array($updated)) {
                throw new RuntimeException('Update callback must return an array or null');
            }
            if (!self::write($filename, $updated)) {
                throw new RuntimeException('Unable to write JSON file: ' . $filename);
            }
            return $updated;
        } finally {
            if ($lock !== false) {
                if ($locked) @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /** 删除数据文件；不存在时同样视为成功。 */
    public static function delete($filename) {
        unset(self::$readCache[$filename]);
        $file = self::getFilePath($filename);
        return !file_exists($file) || unlink($file);
    }

    /**
     * 获取上传文件目录路径
     * @param string|null $classId 班级ID（传入则返回 data/classes/{classId}/uploads/）
     * @return string 目录绝对路径
     */
    public static function getUploadsDirectory($classId = null) {
        if ($classId === null) {
            return self::$dataPath . 'uploads';
        }
        return self::getClassDir($classId) . '/uploads';
    }

    /**
     * 获取导出文件目录路径
     * @return string 目录绝对路径
     */
    public static function getExportsDirectory() {
        return self::$dataPath . 'exports';
    }

    // ==================== 班级数据通用方法 (classes/{classId}/) ====================
    /**
     * 读取班级数据文件
     * @param string $classId 班级ID
     * @param string $key 数据键 (words / tasks / history / gallery / personal_history_{uid} 等)
     * @return array
     */
    public static function getClassData($classId, $key) {
        return self::read(self::classDataFile($classId, $key));
    }

    /**
     * 原子写入班级数据文件
     * @param string $classId 班级ID
     * @param string $key 数据键
     * @param array $data 待写入数据
     * @return bool
     */
    public static function saveClassData($classId, $key, $data) {
        return self::write(self::classDataFile($classId, $key), $data);
    }

    /**
     * 在文件锁内读取-修改-写回班级数据
     * @param string $classId 班级ID
     * @param string $key 数据键
     * @param callable $callback 回调返回更新后数组；返回 null 表示不写入
     * @return array|false 更新后的数据，或 false 表示加锁失败
     */
    public static function updateClassData($classId, $key, callable $callback) {
        return self::update(self::classDataFile($classId, $key), $callback);
    }

    /** 删除班级数据文件；不存在时同样视为成功。 */
    public static function deleteClassData($classId, $key) {
        return self::delete(self::classDataFile($classId, $key));
    }

    // ==================== 班级注册表 (Classes) ====================
    /** @return array 班级列表，key=classId, value={id,name,created_at,password_hash,auth_version} */
    public static function getClasses() { return self::read('classes.json'); }
    /** @param array $classes 班级列表 */
    public static function saveClasses($classes) { return self::write('classes.json', $classes); }

    // ==================== 单词库 (Words) ====================
    /** @param string $classId 班级ID */
    /** @return array 单词数组 [{id,word,meaning,pos,created_at}, ...] */
    public static function getWords($classId) { return self::getClassData($classId, 'words'); }
    /** @param string $classId 班级ID */
    /** @param array $words 单词数组 */
    public static function saveWords($classId, $words) { return self::saveClassData($classId, 'words', $words); }

    // ==================== 任务 (Tasks) ====================
    /** @param string $classId 班级ID */
    /** @return array 任务关联数组，key=taskId, value={id,date,label,word_ids,status,created_at} */
    public static function getTasks($classId) { return self::getClassData($classId, 'tasks'); }
    /** @param string $classId 班级ID */
    /** @param array $tasks 任务关联数组 */
    public static function saveTasks($classId, $tasks) { return self::saveClassData($classId, 'tasks', $tasks); }

    /**
     * 任务最后操作信息（统一兼容旧数据）。
     *
     * 旧版本任务没有 completed_at / cancelled_at；且旧版自动取消没有单独标记。
     * 规则：
     *   - completed：有 completed_at 且含时分才算已知时间；否则分组按任务日期，时间显示未知
     *   - cancelled：
     *       1) cancel_reason=expired / auto_cancelled 标记 → 自动取消
     *       2) cancelled_at 恰好等于任务日期 23:59:59（2.4.0 自动取消写法）→ 自动取消
     *       3) 没有取消时间且任务日期早于今天（旧数据）→ 按自动取消处理（旧手动取消基本发生在当天）
     *   - 归属日期 op_date：有精确时间取操作日期，否则回退任务日期 / 创建日期
     *
     * @return array{status:string,is_completed:bool,is_auto_cancelled:bool,time_known:bool,op_at:string,op_date:string}
     */
    public static function taskOpMeta(array $task): array {
        $status = (string)($task['status'] ?? '');
        $date = (string)($task['date'] ?? '');
        $isCompleted = $status === 'completed';
        $raw = $isCompleted ? (string)($task['completed_at'] ?? '') : (string)($task['cancelled_at'] ?? '');
        $timeKnown = (bool)preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $raw);
        $auto = false;
        if ($status === 'cancelled') {
            $reason = strtolower(trim((string)($task['cancel_reason'] ?? '')));
            if (in_array($reason, ['expired', 'auto', 'auto_cancelled', 'auto-cancel', 'timeout'], true) || !empty($task['auto_cancelled'])) {
                $auto = true;
            } elseif ($timeKnown && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)
                && substr($raw, 0, 10) === $date && substr($raw, 11, 8) === '23:59:59') {
                $auto = true;
            } elseif (!$timeKnown && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) && $date < date('Y-m-d')) {
                $auto = true;
            }
        }
        $opDate = '';
        if (preg_match('/\A\d{4}-\d{2}-\d{2}/', $raw)) {
            $opDate = substr($raw, 0, 10);
        } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)) {
            $opDate = $date;
        } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}/', (string)($task['created_at'] ?? ''))) {
            $opDate = substr((string)$task['created_at'], 0, 10);
        }
        return [
            'status' => $status,
            'is_completed' => $isCompleted,
            'is_auto_cancelled' => $auto,
            'time_known' => $timeKnown,
            'op_at' => $timeKnown ? $raw : '',
            'op_date' => $opDate,
        ];
    }

    /** 任务状态展示文案（含旧数据自动取消识别）。 */
    public static function taskStatusLabel(array $task): string {
        $m = self::taskOpMeta($task);
        if ($m['is_completed']) return '已完成';
        if ($m['status'] === 'cancelled') return $m['is_auto_cancelled'] ? '到日期自动取消' : '已取消';
        if ($m['status'] === 'pending') return '进行中';
        return $m['status'] !== '' ? $m['status'] : '未知';
    }

    // ==================== 用户数据存储 (Users) ====================
    /**
     * 获取用户数据目录
     * @return string 目录绝对路径
     */
    public static function getUsersDir() {
        $dir = self::$dataPath . 'users';
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        return $dir;
    }

    /**
     * 读取单个用户数据
     * @param string $uid 用户ID
     * @return array|null 用户数据数组，不存在返回 null
     */
    public static function getUser($uid) {
        self::validateUserId($uid);
        $file = self::getUsersDir() . '/' . $uid . '.json';
        if (!file_exists($file)) return null;
        $content = @file_get_contents($file);
        if ($content === false) return null;
        $data = json_decode($content, true);
        return is_array($data) ? $data : null;
    }

    /**
     * 写入单个用户数据（原子写入）
     * @param string $uid 用户ID
     * @param array $data 用户数据
     * @return bool 是否成功
     */
    public static function saveUser($uid, $data) {
        self::validateUserId($uid);
        $file = self::getUsersDir() . '/' . $uid . '.json';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        if (@file_put_contents($tmp, $json) === false) { @unlink($tmp); return false; }
        if (!rename($tmp, $file)) { @unlink($tmp); return false; }
        return true;
    }

    /**
     * 在文件锁内读取-修改-写回用户数据
     * @param string $uid 用户ID
     * @param callable $callback 回调返回更新后数组；返回 null 表示不写入
     * @return array|false 更新后的数据，或 false 表示加锁失败
     */
    public static function updateUser($uid, callable $callback) {
        $file = self::getUsersDir() . '/' . self::validateUserId($uid) . '.json';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $lock = @fopen($file . '.lock', 'c');
        $locked = false;
        if ($lock !== false) $locked = @flock($lock, LOCK_EX);
        try {
            $data = self::getUser($uid) ?: [];
            $updated = $callback($data);
            if ($updated === null) return $data;
            if (!is_array($updated)) throw new RuntimeException('Update callback must return an array or null');
            if (!self::saveUser($uid, $updated)) throw new RuntimeException('Unable to write user file');
            return $updated;
        } finally {
            if ($lock !== false) {
                if ($locked) @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /**
     * 删除用户数据文件
     * @param string $uid 用户ID
     * @return bool 是否成功
     */
    public static function deleteUser($uid) {
        $file = self::getUsersDir() . '/' . self::validateUserId($uid) . '.json';
        return !file_exists($file) || unlink($file);
    }

    /**
     * 获取所有用户ID列表
     * @return array 用户ID数组
     */
    public static function getAllUserIds() {
        $dir = self::getUsersDir();
        $ids = [];
        $items = @scandir($dir);
        if ($items === false) return $ids;
        foreach ($items as $item) {
            if (preg_match('/\A([A-Za-z0-9][A-Za-z0-9_-]*)\.json\z/D', $item, $m)) {
                $ids[] = $m[1];
            }
        }
        return $ids;
    }

    /**
     * 获取所有用户数据（key=uid, value=user data）
     * @return array 用户数据数组
     */
    public static function getAllUsers() {
        $users = [];
        foreach (self::getAllUserIds() as $uid) {
            $user = self::getUser($uid);
            if ($user !== null) $users[$uid] = $user;
        }
        return $users;
    }

    /**
     * 读取令牌数据
     * @return array ['tokens' => [...], 'next_uid' => int]
     */
    public static function getTokens() {
        $file = self::getUsersDir() . '/tokens.json';
        if (!file_exists($file)) return ['tokens' => [], 'next_uid' => 1];
        $content = @file_get_contents($file);
        if ($content === false) return ['tokens' => [], 'next_uid' => 1];
        $data = json_decode($content, true);
        return is_array($data) ? $data : ['tokens' => [], 'next_uid' => 1];
    }

    /**
     * 写入令牌数据（原子写入）
     * @param array $data 令牌数据
     * @return bool 是否成功
     */
    public static function saveTokens($data) {
        $file = self::getUsersDir() . '/tokens.json';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        if (@file_put_contents($tmp, $json) === false) { @unlink($tmp); return false; }
        if (!rename($tmp, $file)) { @unlink($tmp); return false; }
        return true;
    }

    /**
     * 在文件锁内读取-修改-写回令牌数据
     * @param callable $callback 回调返回更新后数组；返回 null 表示不写入
     * @return array|false 更新后的数据，或 false 表示加锁失败
     */
    public static function updateTokens(callable $callback) {
        $file = self::getUsersDir() . '/tokens.json';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $lock = @fopen($file . '.lock', 'c');
        $locked = false;
        if ($lock !== false) $locked = @flock($lock, LOCK_EX);
        try {
            $data = self::getTokens();
            $updated = $callback($data);
            if ($updated === null) return $data;
            if (!is_array($updated)) throw new RuntimeException('Update callback must return an array or null');
            if (!self::saveTokens($updated)) throw new RuntimeException('Unable to write tokens file');
            return $updated;
        } finally {
            if ($lock !== false) {
                if ($locked) @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /**
     * 从旧版 app_data.json 迁移到新版 users/ 目录结构
     * 迁移后重命名旧文件为 app_data.json.bak
     */
    public static function migrateAppData() {
        $oldFile = self::$dataPath . 'app_data.json';
        if (!file_exists($oldFile)) return;
        $content = @file_get_contents($oldFile);
        if ($content === false) return;
        $data = json_decode($content, true);
        if (!is_array($data)) return;
        $usersDir = self::getUsersDir();
        $changed = false;
        if (isset($data['users']) && is_array($data['users'])) {
            foreach ($data['users'] as $uid => $userData) {
                $userFile = $usersDir . '/' . $uid . '.json';
                if (!file_exists($userFile)) {
                    @file_put_contents($userFile, json_encode($userData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                    $changed = true;
                }
            }
        }
        $tokensFile = $usersDir . '/tokens.json';
        if (!file_exists($tokensFile)) {
            $tokensData = [];
            if (isset($data['tokens'])) $tokensData['tokens'] = $data['tokens'];
            if (isset($data['next_uid'])) $tokensData['next_uid'] = $data['next_uid'];
            @file_put_contents($tokensFile, json_encode($tokensData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $changed = true;
        }
        if ($changed) {
            @rename($oldFile, $oldFile . '.bak');
        }
    }

    // ==================== 全局设置 (Settings) ====================
    /** @return array 设置数组，包含 last_task_id_{classId}, default_volume, default_interval, default_repeat, weekend_lottery_{classId}, weekend_week_{classId} */
    public static function getSettings() { return self::read('settings.json'); }
    /** @param array $settings 设置数组 */
    public static function saveSettings($settings) { return self::write('settings.json', $settings); }

    // ==================== 公告 (Announcements) ====================
    public static function getAnnouncements() {
        $data = self::read('announcements.json');
        return $data['announcements'] ?? [];
    }
    public static function saveAnnouncements($announcements) {
        return self::write('announcements.json', ['announcements' => $announcements]);
    }

    // ==================== 班级级联删除 ====================
    /**
     * 删除班级的整个数据目录 (含所有 json、uploads 子目录)。
     * 仅清空班级数据，不修改 classes.json 注册表（由调用方处理）。
     * @param string $classId 班级ID
     */
    public static function deleteClassDataDir($classId) {
        $dir = self::getClassDir($classId);
        if (!is_dir($dir)) return;
        $items = @scandir($dir);
        if ($items === false) return;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                foreach (scandir($path) ?: [] as $sub) {
                    if ($sub === '.' || $sub === '..') continue;
                    @unlink($path . DIRECTORY_SEPARATOR . $sub);
                }
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    // ==================== 上传图片管理 ====================
    /** @var int 单张图片最大字节数 (12MB，史记/通用上传) */
    const UPLOAD_MAX_BYTES = 12582912;
    /** @var int 班级图集图片硬上限 (100MB；建议 15MB，前端压缩后通常远小于此值) */
    const GALLERY_IMAGE_MAX_BYTES = 104857600;
    /** @var int 班级图集图片建议大小 (15MB；超过则提示压缩，不强制) */
    const GALLERY_IMAGE_RECOMMEND_BYTES = 5242880; // 2.2：建议值 15MB → 5MB（超过即询问是否压缩）
    /** @var int 图片最大像素数 (2500 万) */
    const UPLOAD_MAX_PIXELS = 25000000;
    /** @var int 缩放后最长边像素 */
    const UPLOAD_MAX_EDGE = 1600;
    /** @var int GIF 单文件最大字节数 (16MB) */
    const GIF_MAX_BYTES = 16777216;
    /** @var int GIF 最大帧数 */
    const GIF_MAX_FRAMES = 300;
    /** @var int GIF 累计单帧像素 × 帧数 上限 (8000 万，逐帧累加) */
    const GIF_MAX_PIXEL_FRAMES = 80000000;
    /** @var int GIF 单帧像素上限 (2500 万，与静态图片一致) */
    const GIF_MAX_FRAME_PIXELS = 25000000;
    /** @var int GIF 单边最大像素（逻辑屏/帧，防超大单帧） */
    const GIF_MAX_EDGE = 8000;
    /** @var int MP4 单文件最大字节数 (1GB；大文件由前端分片上传，单片 8MB) */
    const MP4_MAX_BYTES = 1073741824;
    /** @var int MP4 最大时长（秒）；0 = 不限制（按需求文档取消时长限制） */
    const MP4_MAX_SECONDS = 0;

    /**
     * 安全保存上传图片：校验 → GD 解码 → 等比缩放 → 保存 → 落盘校验。
     * 所有图片上传入口 (upload.php / gallery.php / app_api.php) 统一调用此方法，
     * 避免逻辑重复导致路径/处理不一致。
     *
     * @param string $classId 班级ID
     * @param string $tmpPath 临时文件路径 ($_FILES['x']['tmp_name'])
     * @return string 生成的文件名 (32位hex + 扩展名)
     * @throws RuntimeException 校验或保存失败时抛出 (含可读消息)
     */
    public static function saveUploadedImage($classId, $tmpPath) {
        $classId = self::validateClassId($classId);

        // MP4 视频：先于 getimagesize 判断（MP4 不是图像，getimagesize 会失败）
        if (self::isMp4File($tmpPath)) {
            return self::saveMp4Image($classId, $tmpPath);
        }

        $info = @getimagesize($tmpPath);
        if (!$info) {
            throw new RuntimeException('无法识别该文件：仅支持 JPEG、PNG、WebP、GIF 图片或 MP4 视频');
        }

        // GIF 动图：走独立校验 + 原样存储分支（GD 只读首帧会丢动画）
        if ($info[2] === IMAGETYPE_GIF) {
            return self::saveGifImage($classId, $tmpPath);
        }

        if (!extension_loaded('gd') || !function_exists('imagecreatetruecolor')) {
            throw new RuntimeException('服务器未启用 GD，无法处理图片');
        }
        $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if (!isset($allowed[$info[2]])) {
            throw new RuntimeException('仅支持 JPEG、PNG、WebP 或 GIF 图片');
        }
        $width = (int)$info[0];
        $height = (int)$info[1];
        if ($width < 1 || $height < 1 || $width > intdiv(self::UPLOAD_MAX_PIXELS, $height)) {
            throw new RuntimeException('图片像素过大，最多 2500 万像素');
        }

        $loaders = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'];
        if (!function_exists($loaders[$info[2]])) {
            throw new RuntimeException('服务器 GD 不支持该图片格式');
        }
        $source = @$loaders[$info[2]]($tmpPath);
        if (!$source) throw new RuntimeException('图片内容损坏或无法解码');

        $scale = min(1, self::UPLOAD_MAX_EDGE / max($width, $height));
        $tw = max(1, (int)round($width * $scale));
        $th = max(1, (int)round($height * $scale));
        $target = imagecreatetruecolor($tw, $th);
        if (!$target) { imagedestroy($source); throw new RuntimeException('图片处理失败'); }
        if ($info[2] !== IMAGETYPE_JPEG) {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        }
        if (!imagecopyresampled($target, $source, 0, 0, 0, 0, $tw, $th, $width, $height)) {
            imagedestroy($source); imagedestroy($target);
            throw new RuntimeException('图片缩放失败');
        }

        $dir = self::getUploadsDirectory($classId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            imagedestroy($source); imagedestroy($target);
            throw new RuntimeException('上传目录不可用');
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$info[2]];
        $path = $dir . DIRECTORY_SEPARATOR . $filename;

        $writers = [
            IMAGETYPE_JPEG => function($img, $p) { return imagejpeg($img, $p, 82); },
            IMAGETYPE_PNG  => function($img, $p) { return imagepng($img, $p, 7); },
            IMAGETYPE_WEBP => function($img, $p) { return imagewebp($img, $p, 82); },
        ];
        $saved = $writers[$info[2]]($target, $path);
        imagedestroy($source);
        imagedestroy($target);
        if (!$saved) { @unlink($path); throw new RuntimeException('图片保存失败'); }
        @chmod($path, 0640);

        // 落盘校验：确认文件真实存在且可读，避免「保存成功」但实际丢失
        if (!is_file($path) || !is_readable($path) || filesize($path) === 0) {
            @unlink($path);
            throw new RuntimeException('图片落盘校验失败');
        }
        return $filename;
    }

    /**
     * 安全保存 GIF 动图：GIF 炸弹校验 → 原样复制 → 落盘校验。
     * GIF 走独立路径（不经 GD 重采样），以保证多帧动画完整保留。
     *
     * @param string $classId 班级ID
     * @param string $tmpPath 临时文件路径
     * @return string 生成的文件名 (32位hex.gif)
     * @throws RuntimeException 校验或保存失败时抛出 (含可读消息)
     */
    public static function saveGifImage($classId, $tmpPath) {
        $classId = self::validateClassId($classId);

        // 文件大小限制
        $size = @filesize($tmpPath);
        if ($size === false || $size <= 0) throw new RuntimeException('无法读取上传文件');
        if ($size > self::GIF_MAX_BYTES) throw new RuntimeException('GIF 动图最大 16MB');

        // GIF 炸弹校验（帧数 / 单帧像素 / 逐帧累计像素 / 结构合法性）
        require_once __DIR__ . '/gif_guard.php';
        $guard = GifGuard::validate($tmpPath, self::GIF_MAX_FRAMES, self::GIF_MAX_PIXEL_FRAMES, self::GIF_MAX_FRAME_PIXELS);

        $dir = self::getUploadsDirectory($classId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('上传目录不可用');
        }
        $filename = bin2hex(random_bytes(16)) . '.gif';
        $path = $dir . DIRECTORY_SEPARATOR . $filename;

        if (!@copy($tmpPath, $path)) {
            @unlink($path);
            throw new RuntimeException('GIF 保存失败');
        }
        @chmod($path, 0640);

        // 落盘校验
        if (!is_file($path) || !is_readable($path) || filesize($path) === 0) {
            @unlink($path);
            throw new RuntimeException('GIF 落盘校验失败');
        }
        return $filename;
    }

    /**
     * 判断文件是否为 MP4（读前 12 字节：box size + 'ftyp'）。
     * 独立于 getimagesize（MP4 不是图像，getimagesize 会失败）。
     */
    public static function isMp4File($tmpPath) {
        $fh = @fopen($tmpPath, 'rb');
        if (!$fh) return false;
        $head = fread($fh, 12);
        fclose($fh);
        if (strlen($head) < 12) return false;
        $boxType = substr($head, 4, 4);
        return $boxType === 'ftyp';
    }

    /**
     * 安全保存 MP4 视频：mp4_guard 校验（时长/大小/结构）→ 原样复制 → 落盘校验。
     * 服务器无 ffmpeg，不转码，压缩由用户端导出时完成。
     *
     * @param string $classId 班级ID
     * @param string $tmpPath 临时文件路径
     * @return string 生成的文件名 (32位hex.mp4)
     * @throws RuntimeException 校验或保存失败时抛出 (含可读消息)
     */
    public static function saveMp4Image($classId, $tmpPath) {
        $classId = self::validateClassId($classId);

        require_once __DIR__ . '/mp4_guard.php';
        $guard = Mp4Guard::validate($tmpPath, self::MP4_MAX_SECONDS, self::MP4_MAX_BYTES);

        $dir = self::getUploadsDirectory($classId);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('上传目录不可用');
        }
        $filename = bin2hex(random_bytes(16)) . '.mp4';
        $path = $dir . DIRECTORY_SEPARATOR . $filename;

        // 同盘优先 rename（大视频省去一次整文件复制，Windows 同盘时显著减少上传后等待）；跨盘失败再 copy
        if (!@rename($tmpPath, $path)) {
            if (!@copy($tmpPath, $path)) {
                @unlink($path);
                throw new RuntimeException('视频保存失败');
            }
        }
        @chmod($path, 0640);

        // 落盘校验
        if (!is_file($path) || !is_readable($path) || filesize($path) === 0) {
            @unlink($path);
            throw new RuntimeException('视频落盘校验失败');
        }
        return $filename;
    }

    /**
     * 获取班级上传图片的绝对路径 (带文件名校验，防路径穿越)。
     * @param string $classId 班级ID
     * @param string $filename 文件名 (32位hex + 扩展名)
     * @return string|null 绝对路径；文件名非法或文件不存在返回 null
     */
    public static function getUploadedImagePath($classId, $filename) {
        if (!preg_match('/\A[a-f0-9]{32}\.(jpg|png|webp|gif|mp4)\z/D', $filename)) return null;
        $path = self::getUploadsDirectory($classId) . DIRECTORY_SEPARATOR . $filename;
        return is_file($path) ? $path : null;
    }

    /**
     * 静态图片列表缩略图路径（2.4.3）：
     * 列表/搜索只加载 480px 缩略图，点开大图再加载原图，帮用户省流量。
     * 文件名为 {32位hex}_s.jpg（与视频首帧缩略图 {hex}.jpg 区分）。
     *
     * @param string $filename 原图文件名 (32位hex + 扩展名)
     * @param bool $forWrite 为 true 时返回待生成路径（不要求文件已存在）
     * @return string|null
     */
    public static function getImageThumbPath($classId, $filename, $forWrite = false) {
        if (!preg_match('/\A([a-f0-9]{32})\.(jpg|png|webp)\z/D', $filename, $m)) return null;
        $path = self::getThumbsDirectory($classId) . DIRECTORY_SEPARATOR . $m[1] . '_s.jpg';
        if ($forWrite) return $path;
        return is_file($path) ? $path : null;
    }

    /**
     * 删除班级上传图片 (带文件名校验)，同时顺带清理它的列表缩略图。
     * @param string $classId 班级ID
     * @param string $filename 文件名
     * @return bool 是否删除成功 (文件不存在也返回 true)
     */
    public static function deleteUploadedImage($classId, $filename) {
        $thumb = self::getImageThumbPath($classId, $filename);
        if ($thumb !== null) @unlink($thumb);
        $path = self::getUploadedImagePath($classId, $filename);
        if ($path === null) return true;
        return @unlink($path);
    }

    // ==================== 视频首帧缩略图 (ffmpeg) ====================
    /**
     * 获取班级缩略图目录绝对路径。
     * @param string $classId 班级ID
     * @return string 目录绝对路径
     */
    public static function getThumbsDirectory($classId) {
        return self::getClassDir($classId) . '/thumbs';
    }

    /**
     * 获取 MP4 首帧缩略图文件路径 (带文件名校验)。
     * @param string $classId 班级ID
     * @param string $filename MP4 文件名 (32位hex.mp4)
     * @return string|null 缩略图存在返回绝对路径，否则返回 null
     */
    public static function getVideoThumbPath($classId, $filename) {
        if (!preg_match('/\A([a-f0-9]{32})\.mp4\z/D', $filename, $m)) return null;
        $path = self::getThumbsDirectory($classId) . DIRECTORY_SEPARATOR . $m[1] . '.jpg';
        return is_file($path) ? $path : null;
    }

    /**
     * 对外暴露 ffmpeg 路径（图集压缩队列复用同一套运行时查找逻辑）。
     */
    public static function ffmpegBinary() {
        return self::resolveFfmpegBinary();
    }

    /**
     * 解析 ffmpeg 可执行文件路径（跨平台，无 Composer 依赖）。
     * 查找顺序：inc/config.php 的 ffmpeg_path > 环境变量 LISTENWRITE_FFMPEG
     *          > runtime/ffmpeg/bin > web/bin > PATH。
     *
     * runtime/ 在 web/ 之外，一键更新不会覆盖，推荐把静态 ffmpeg 放这里：
     *   runtime/ffmpeg/bin/ffmpeg
     *
     * 每个候选都会跑一次 `-version` 实测（不只是 is_file），因为：
     *   - zip 解压后 bin/ffmpeg 可能是 644，is_executable 直接判死；
     *   - web/bin/ffmpeg 只是转发壳，系统没装时 is_executable 为真但运行失败。
     * 结果用 static 缓存，单次请求最多探测一轮。
     *
     * @return string|null 可用时返回绝对/相对路径，否则 null
     */
    private static function resolveFfmpegBinary() {
        static $resolved = false;
        static $binary = null;
        if ($resolved) return $binary;
        $resolved = true;

        $isWin   = (DIRECTORY_SEPARATOR === '\\');
        $binName = $isWin ? 'ffmpeg.exe' : 'ffmpeg';
        $root    = dirname(__DIR__, 2); // 项目根目录
        $candidates = [];

        // 1) 显式配置优先：便于把静态 ffmpeg 放在任意位置
        try {
            $cfgFile = __DIR__ . '/config.php';
            if (is_file($cfgFile)) {
                $cfg = require $cfgFile;
                if (is_array($cfg)) {
                    $p = trim((string)($cfg['ffmpeg_path'] ?? ''));
                    if ($p !== '') $candidates[] = $p;
                }
            }
        } catch (Throwable $e) {
            // 配置读取失败不影响后续探测
        }

        $env = getenv('LISTENWRITE_FFMPEG');
        if ($env !== false && $env !== '') $candidates[] = $env;
        $candidates[] = $root . '/runtime/ffmpeg/bin/' . $binName;
        $candidates[] = $root . '/web/bin/' . $binName;
        $path = getenv('PATH');
        if ($path !== false && $path !== '') {
            foreach (explode(PATH_SEPARATOR, $path) as $p) {
                if ($p !== '') $candidates[] = rtrim($p, '/\\') . DIRECTORY_SEPARATOR . $binName;
            }
        }

        foreach ($candidates as $c) {
            if ($c === '' || !@is_file($c)) continue;
            // 自愈：旧版一键更新会把 bin/ffmpeg 压成 0640（copy 后统一 chmod），
            // 这里补回执行位。更新器本身在 2.2.3 已修，但老版本升上来时
            // 执行的仍是旧更新器，所以这层兜底不能省。
            if (DIRECTORY_SEPARATOR !== '\\' && !@is_executable($c)) {
                @chmod($c, 0755);
            }
            if (self::ffmpegRunnable($c)) return $binary = $c;
        }
        return $binary = null;
    }

    /**
     * 实测候选 ffmpeg 能否运行（`-version` 返回 0 且输出含 ffmpeg version）。
     * proc_open 被禁（PHP-FPM）时退回文件权限检查——此时压缩由 CLI worker 执行，
     * 这条路径只用于「能不能找到」，不影响实际转码。
     */
    private static function ffmpegRunnable(string $path): bool {
        if (!function_exists('proc_open')) {
            // Windows 下 is_executable 不可靠，.exe 只要存在就当作可用
            if (DIRECTORY_SEPARATOR === '\\') return true;
            return @is_executable($path);
        }
        $cmd = escapeshellarg($path) . ' -version 2>&1';
        $desc = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $desc, $pipes);
        if (!is_resource($proc)) return false;
        $out = (string)@stream_get_contents($pipes[1]);
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $code = @proc_close($proc);
        return $code === 0 && stripos($out, 'ffmpeg version') !== false;
    }

    /**
     * 生成 MP4 首帧缩略图（best-effort，失败返回 false 不影响视频本身）。
     * 直接调用 ffmpeg（proc_open），兼容 Windows 与 Linux，无 Composer 依赖。
     * 首帧取 0.1s（部分手机视频第 0 帧为黑场），缩放至最长边 480px。
     *
     * @param string $classId 班级ID
     * @param string $filename MP4 文件名 (32位hex.mp4)
     * @return bool 是否生成成功
     */
    public static function generateVideoThumb($classId, $filename) {
        $videoPath = self::getUploadedImagePath($classId, $filename);
        if ($videoPath === null || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'mp4') return false;
        $dir = self::getThumbsDirectory($classId);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
        @chmod($dir, 0755);
        $stem = substr($filename, 0, -4);
        $out = $dir . DIRECTORY_SEPARATOR . $stem . '.jpg';
        if (is_file($out)) return true; // 已生成过

        $ffmpeg = self::resolveFfmpegBinary();
        if ($ffmpeg === null) return false;

        $tmp = $dir . DIRECTORY_SEPARATOR . $stem . '.tmp.jpg';
        // -ss 放在 -i 前为快速定位；image2 单帧输出到临时文件后原子重命名
        $cmd = escapeshellarg($ffmpeg)
             . ' -hide_banner -loglevel error -y'
             . ' -ss 0.1 -i ' . escapeshellarg($videoPath)
             . ' -frames:v 1 -vf ' . escapeshellarg('scale=480:-2')
             . ' -f image2 ' . escapeshellarg($tmp);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $descriptors, $pipes, null, null);
        if (!is_resource($proc)) { @unlink($tmp); return false; }
        fclose($pipes[0]);
        if (isset($pipes[1])) { @stream_get_contents($pipes[1]); fclose($pipes[1]); }
        if (isset($pipes[2])) { @stream_get_contents($pipes[2]); fclose($pipes[2]); }
        $code = @proc_close($proc);
        if ($code !== 0 || !is_file($tmp) || filesize($tmp) === 0) { @unlink($tmp); return false; }
        if (!@rename($tmp, $out)) { @unlink($tmp); return false; }
        // 0644：缩略图可能由 CLI 计划任务生成，需让 Web 进程可读
        @chmod($out, 0644);
        return true;
    }

    /**
     * 删除 MP4 首帧缩略图。
     * @param string $classId 班级ID
     * @param string $filename MP4 文件名
     * @return bool
     */
    public static function deleteVideoThumb($classId, $filename) {
        $path = self::getVideoThumbPath($classId, $filename);
        if ($path === null) return true;
        return @unlink($path);
    }

    // ==================== 工具方法 ====================
    /**
     * 自动取消过期任务
     * 将 date < 今天的 pending 任务标记为 cancelled，有变更时自动保存。
     * @param string $classId 班级ID
     * @return array 更新后的任务数组
     */
    public static function autoCancelExpiredTasks($classId) {
        self::validateClassId($classId);
        $today = date('Y-m-d');
        $currentWeek = date('o-W');
        $tasks = self::getTasks($classId);
        $changed = false;
        foreach ($tasks as $tid => $task) {
            $taskDate = $task['date'] ?? '';
            $taskTimestamp = strtotime($taskDate . ' 12:00:00');
            $isCurrentWeekend = $taskTimestamp !== false
                && date('o-W', $taskTimestamp) === $currentWeek
                && (int)date('N', $taskTimestamp) >= 6;
            $isCurrentWeekendTask = ($task['weekend_week'] ?? '') === $currentWeek
                || (($task['label'] ?? '') === '周末大礼包' && $isCurrentWeekend);
            if (($task['status'] ?? '') === 'pending' && $taskDate < $today && !$isCurrentWeekendTask) {
                $tasks[$tid]['status'] = 'cancelled';
                $tasks[$tid]['cancel_reason'] = 'expired';
                // 自动取消：最后操作时间记为任务当日结束
                $tasks[$tid]['cancelled_at'] = $taskDate . ' 23:59:59';
                $changed = true;
            } elseif (($task['status'] ?? '') === 'cancelled') {
                // 2.4.0 老数据自动取消没有 cancel_reason，这里顺手补齐标记
                $reason = (string)($tasks[$tid]['cancel_reason'] ?? '');
                $cat = (string)($tasks[$tid]['cancelled_at'] ?? '');
                if ($reason === '' && $taskDate !== '' && $cat === $taskDate . ' 23:59:59') {
                    $tasks[$tid]['cancel_reason'] = 'expired';
                    $changed = true;
                }
            }
        }
        if ($changed) {
            self::saveTasks($classId, $tasks);
        }
        return $tasks;
    }
}
