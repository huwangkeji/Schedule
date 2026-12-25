<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;

/**
 * 备份与恢复。
 *
 * 导出带格式版本的业务数据，排除密码与会话；
 * 恢复前先校验格式、外键与重复时刻，再备份当前数据，最后在事务内整体写入，失败即回滚。
 */
final class BackupService
{
    public const FORMAT = 'paiqiben-backup';
    public const FORMAT_VERSION = 1;

    /** 内容库与内容槽：004 迁移之后才有，表存在才纳入备份，老备份没有这两段也照样能恢复。 */
    private const CONTENT_TABLES = ['content_library', 'slot_contents'];

    /**
     * 可选段（006 / 007 / 009 迁移之后才有）：
     * 备份里有就整段替换，没有就保留现状、只清掉指向已删账号的行。
     */
    private const OPTIONAL_COLUMNS = [
        'tags' => 'id, name, sort_no, created_at, updated_at',
        'account_tags' => 'account_id, tag_id, created_at',
        'calendar_overrides' => 'id, account_id, `date`, type, config_json, note, created_at, updated_at',
        'rule_templates' => 'id, name, config_json, note, created_at, updated_at',
        'goals' => 'id, scope, period_start, account_id, target_count, note, created_at, updated_at',
    ];

    private const OPTIONAL_ORDER = [
        'tags' => 'id',
        'account_tags' => 'account_id, tag_id',
        'calendar_overrides' => 'id',
        'rule_templates' => 'id',
        'goals' => 'id',
    ];

    /**
     * 永远不进备份的表：用户与权限、凭据（API Key / Webhook 密钥 / iCal 令牌）、日志。
     * 备份文件里一旦出现这些段，直接判非法——凭据流到文件里比丢数据更麻烦。
     */
    private const NEVER_EXPORTED = [
        'users', 'api_keys', 'webhooks', 'webhook_deliveries', 'ical_tokens',
        'audit_logs', 'operations', 'slot_publish',
    ];

    /** 本实例内缓存表 / 列是否存在（一次请求只查一次 information_schema）。 */
    private array $tableCache = [];
    private array $columnCache = [];

    public function export(): array
    {
        $pdo = Db::pdo();
        $data = [
            'platforms' => $pdo->query(
                'SELECT id, name, sort_no, created_at, updated_at'
                . ($this->hasColumn('platforms', 'backend_url') ? ', backend_url' : '')
                . ' FROM platforms ORDER BY id'
            )->fetchAll(),
            'accounts' => $pdo->query('SELECT id, platform_id, name, status, sort_no, memo, created_at, updated_at FROM accounts ORDER BY id')->fetchAll(),
            'rules' => $pdo->query('SELECT id, account_id, valid_from, valid_to, mode, config_json, created_at, updated_at FROM rules ORDER BY id')->fetchAll(),
            'day_plans' => $pdo->query('SELECT id, account_id, plan_date, rule_id, day_type, version, created_at, updated_at FROM day_plans ORDER BY id')->fetchAll(),
            'slots' => $pdo->query('SELECT id, plan_id, minute_of_day, checked_at, created_at, updated_at FROM slots ORDER BY id')->fetchAll(),
            'notes' => $pdo->query('SELECT id, body, pinned, version, created_at, updated_at FROM notes ORDER BY id')->fetchAll(),
        ];
        if ($this->contentTablesReady()) {
            $data['content_library'] = $pdo->query(
                'SELECT id, account_id, title, body, cover_url, tags, created_at, updated_at
                 FROM content_library ORDER BY id'
            )->fetchAll();
            $data['slot_contents'] = $pdo->query(
                'SELECT id, slot_id, title, body, cover_url, note, source, library_id, created_at, updated_at
                 FROM slot_contents ORDER BY id'
            )->fetchAll();
        }

        // 可选段：表建好了才导出，老版本导出的文件没有这些段也照样能恢复
        foreach ($this->existingTables(array_keys(self::OPTIONAL_COLUMNS)) as $table) {
            $data[$table] = $pdo->query(
                'SELECT ' . self::OPTIONAL_COLUMNS[$table] . " FROM `{$table}` ORDER BY " . self::OPTIONAL_ORDER[$table]
            )->fetchAll();
        }

        $prefs = null;
        $userId = \App\Core\Auth::userId();
        if ($userId !== null) {
            $stmt = $pdo->prepare('SELECT preferences_json FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $prefs = Repo::decodeJson($stmt->fetchColumn() ?: null);
        }

        return [
            'format' => self::FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'exported_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'timezone' => (string) Config::get('timezone', 'Asia/Shanghai'),
            'preferences' => $prefs,
            'data' => $data,
        ];
    }

    /**
     * 校验备份文件：格式版本、外键、重复时刻。
     */
    public function validate(array $file): array
    {
        $errors = [];

        if (($file['format'] ?? null) !== self::FORMAT) {
            $errors[] = '不是排期本的备份文件（format 字段不正确）';
        }
        $version = $file['format_version'] ?? null;
        if (!is_numeric($version) || (int) $version !== self::FORMAT_VERSION) {
            $errors[] = '备份格式版本不受支持（当前支持版本 ' . self::FORMAT_VERSION . '）';
        }
        $data = $file['data'] ?? null;
        if (!is_array($data)) {
            $errors[] = '备份文件缺少 data 数据段';
            return ['ok' => false, 'errors' => $errors];
        }

        foreach (self::NEVER_EXPORTED as $table) {
            if (isset($data[$table])) {
                $errors[] = "备份文件包含不应导出的 {$table} 数据（用户、凭据与日志不进备份），请重新导出";
            }
        }

        $tables = ['platforms', 'accounts', 'rules', 'day_plans', 'slots', 'notes'];
        foreach ($tables as $table) {
            if (!isset($data[$table]) || !is_array($data[$table])) {
                $errors[] = "备份文件缺少 {$table} 数据";
            }
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $platformIds = $this->indexById($data['platforms'], 'platforms', $errors);
        $accountIds = $this->indexById($data['accounts'], 'accounts', $errors);
        $ruleIds = $this->indexById($data['rules'], 'rules', $errors);
        $planIds = $this->indexById($data['day_plans'], 'day_plans', $errors);
        $noteIds = $this->indexById($data['notes'], 'notes', $errors);
        $this->indexById($data['slots'], 'slots', $errors);

        $platformNames = [];
        foreach ($data['platforms'] as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $errors[] = '平台名称不能为空';
                continue;
            }
            if (isset($platformNames[$name])) {
                $errors[] = "平台名称重复：{$name}";
            }
            $platformNames[$name] = true;
        }

        $accountNames = [];
        foreach ($data['accounts'] as $row) {
            $id = (int) ($row['id'] ?? 0);
            $platformId = (int) ($row['platform_id'] ?? 0);
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $errors[] = "账号 #{$id} 名称为空";
            }
            if (!isset($platformIds[$platformId])) {
                $errors[] = "账号「{$name}」引用了不存在的平台 #{$platformId}";
            }
            if (!in_array($row['status'] ?? '', ['active', 'paused', 'archived'], true)) {
                $errors[] = "账号「{$name}」的状态不正确";
            }
            $key = $platformId . '|' . $name;
            if (isset($accountNames[$key])) {
                $errors[] = "同一平台下账号名称重复：{$name}";
            }
            $accountNames[$key] = true;
        }

        foreach ($data['rules'] as $row) {
            $id = (int) ($row['id'] ?? 0);
            $accountId = (int) ($row['account_id'] ?? 0);
            if (!isset($accountIds[$accountId])) {
                $errors[] = "规则 #{$id} 引用了不存在的账号 #{$accountId}";
            }
            if (!Clock::isValidDate((string) ($row['valid_from'] ?? '')) || !Clock::isValidDate((string) ($row['valid_to'] ?? ''))) {
                $errors[] = "规则 #{$id} 的生效日期不正确";
            }
            if (!in_array($row['mode'] ?? '', ['even', 'fixed', 'random', 'manual'], true)) {
                $errors[] = "规则 #{$id} 的方式不正确";
            }
            $config = $row['config_json'] ?? null;
            if (is_string($config)) {
                $decoded = json_decode($config, true);
                if (!is_array($decoded)) {
                    $errors[] = "规则 #{$id} 的配置不是合法 JSON";
                }
            } elseif (!is_array($config)) {
                $errors[] = "规则 #{$id} 缺少配置";
            }
        }

        $planKeys = [];
        foreach ($data['day_plans'] as $row) {
            $id = (int) ($row['id'] ?? 0);
            $accountId = (int) ($row['account_id'] ?? 0);
            $date = (string) ($row['plan_date'] ?? '');
            if (!isset($accountIds[$accountId])) {
                $errors[] = "日计划 #{$id} 引用了不存在的账号 #{$accountId}";
            }
            if (!Clock::isValidDate($date)) {
                $errors[] = "日计划 #{$id} 的日期不正确";
            }
            $key = $accountId . '|' . $date;
            if (isset($planKeys[$key])) {
                $errors[] = "账号 #{$accountId} 在 {$date} 存在重复的日计划";
            }
            $planKeys[$key] = true;
            $ruleId = $row['rule_id'] ?? null;
            if ($ruleId !== null && !isset($ruleIds[(int) $ruleId])) {
                $errors[] = "日计划 #{$id} 引用了不存在的规则 #{$ruleId}";
            }
            if (!in_array($row['day_type'] ?? '', ['normal', 'rest'], true)) {
                $errors[] = "日计划 #{$id} 的类型不正确";
            }
            if ((int) ($row['version'] ?? 0) < 1) {
                $errors[] = "日计划 #{$id} 的版本号不正确";
            }
        }

        $slotKeys = [];
        foreach ($data['slots'] as $row) {
            $id = (int) ($row['id'] ?? 0);
            $planId = (int) ($row['plan_id'] ?? 0);
            $minute = $row['minute_of_day'] ?? null;
            if (!isset($planIds[$planId])) {
                $errors[] = "时间格 #{$id} 引用了不存在的日计划 #{$planId}";
            }
            if (!is_numeric($minute) || (int) $minute < 0 || (int) $minute > 1439) {
                $errors[] = "时间格 #{$id} 的分钟数超出 0 至 1439";
                continue;
            }
            $key = $planId . '|' . (int) $minute;
            if (isset($slotKeys[$key])) {
                $errors[] = "日计划 #{$planId} 存在重复时刻 " . Clock::minuteToTime((int) $minute);
            }
            $slotKeys[$key] = true;
            $checkedAt = $row['checked_at'] ?? null;
            if ($checkedAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $checkedAt)) {
                $errors[] = "时间格 #{$id} 的勾选时间格式不正确";
            }
        }

        foreach ($data['notes'] as $row) {
            if (!isset($row['body']) || !is_string($row['body'])) {
                $errors[] = '便签内容缺失';
            }
        }

        // 内容库与内容槽：老备份没有这两段也算合法；表存在时才校验引用关系
        $contentData = [];
        if ($this->contentTablesReady()) {
            foreach (self::CONTENT_TABLES as $table) {
                $rows = $data[$table] ?? [];
                if (!is_array($rows)) {
                    $errors[] = "备份文件的 {$table} 数据格式不正确";
                    $rows = [];
                }
                $contentData[$table] = $rows;
            }

            $slotIds = [];
            foreach ($data['slots'] as $row) {
                if (isset($row['id']) && is_numeric($row['id'])) {
                    $slotIds[(int) $row['id']] = true;
                }
            }
            $libraryIds = $this->indexById($contentData['content_library'], 'content_library', $errors);

            foreach ($contentData['content_library'] as $row) {
                $id = (int) ($row['id'] ?? 0);
                $accountId = $row['account_id'] ?? null;
                if ($accountId !== null && !isset($accountIds[(int) $accountId])) {
                    $errors[] = "内容库条目 #{$id} 引用了不存在的账号 #{$accountId}";
                }
                if (mb_strlen((string) ($row['title'] ?? '')) > 200) {
                    $errors[] = "内容库条目 #{$id} 的标题超过 200 个字符";
                }
            }

            $contentSlotKeys = [];
            foreach ($contentData['slot_contents'] as $row) {
                $id = (int) ($row['id'] ?? 0);
                $slotId = (int) ($row['slot_id'] ?? 0);
                if (!isset($slotIds[$slotId])) {
                    $errors[] = "时间格内容 #{$id} 引用了不存在的时间格 #{$slotId}";
                }
                if (isset($contentSlotKeys[$slotId])) {
                    $errors[] = "时间格 #{$slotId} 挂了两份内容";
                }
                $contentSlotKeys[$slotId] = true;
                $libraryId = $row['library_id'] ?? null;
                if ($libraryId !== null && !isset($libraryIds[(int) $libraryId])) {
                    $errors[] = "时间格内容 #{$id} 引用了不存在的内容库条目 #{$libraryId}";
                }
                if (mb_strlen((string) ($row['title'] ?? '')) > 200) {
                    $errors[] = "时间格内容 #{$id} 的标题超过 200 个字符";
                }
            }
        }

        // 可选段：备份里有、当前库也有表才校验；当前库没这张表就明确报错，别悄悄丢数据
        $optionalRaw = [];
        foreach (self::OPTIONAL_COLUMNS as $table => $columns) {
            if (!array_key_exists($table, $data)) {
                continue;
            }
            if (!is_array($data[$table])) {
                $errors[] = "备份文件的 {$table} 数据格式不正确";
                continue;
            }
            if (!in_array($table, $this->existingTables([$table]), true)) {
                $errors[] = "备份文件包含 {$table} 数据，但当前数据库还没有这张表，请先执行对应的升级 SQL";
                continue;
            }
            $optionalRaw[$table] = $data[$table];
        }

        // 结构性问题（缺 id、id 重复、名称重复、日期或类型非法）报错；
        // 引用对不上的行（指向备份里不存在的账号 / 标签）只跳过并提示——
        // 老库里常有这种残留，不能因为它让人家恢复不了自己的备份。
        $prepared = $this->prepareOptional($optionalRaw, $accountIds);
        $errors = array_merge($errors, $prepared['errors']);
        $optionalData = $prepared['rows'];
        $dropped = $prepared['dropped'];
        $optionalWarnings = $prepared['warnings'];

        $errors = array_slice(array_values(array_unique($errors)), 0, 60);

        $summary = [];
        foreach ($tables as $table) {
            $summary[$table] = count($data[$table]);
        }
        foreach ($contentData as $table => $rows) {
            $summary[$table] = count($rows);
        }
        foreach ($optionalData as $table => $rows) {
            $summary[$table] = count($rows);
        }

        $pdo = Db::pdo();
        $current = [];
        foreach ($tables as $table) {
            $current[$table] = (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        }
        foreach ($contentData as $table => $rows) {
            $current[$table] = (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        }
        // 可选段：备份里没有的段不参与覆盖，当前条数照样列出来，方便判断「保留现状」还是「被替换」
        $optionalCurrent = [];
        foreach ($this->existingTables(array_keys(self::OPTIONAL_COLUMNS)) as $table) {
            $optionalCurrent[$table] = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        }

        // 恢复会整库覆盖：内容库、内容槽和可选段也要在预览里露出来，别让人家悄悄丢了内容
        $overwrite = [];
        foreach (array_merge($tables, array_keys($contentData), array_keys($optionalData)) as $table) {
            $overwrite[$table] = [
                'current' => $current[$table] ?? ($optionalCurrent[$table] ?? 0),
                'incoming' => $summary[$table],
            ];
        }

        $warnings = array_merge([
            '恢复会整库覆盖：账号、规则、排期、时间格、便签、内容库都会被备份里的数据替换。',
            '系统里其他成员录入的数据也会一并被覆盖；用户账号与权限不在备份内，不受影响。',
        ], $optionalWarnings);
        foreach ($optionalCurrent as $table => $count) {
            if ($count > 0 && !isset($optionalData[$table])) {
                $warnings[] = "备份里没有 {$table} 数据：现有 {$count} 条会保留，只清掉指向已删账号的行。";
            }
        }
        if (isset($optionalData['tags']) && !isset($optionalData['account_tags'])) {
            $warnings[] = '备份里有标签但没有绑定关系：现有账号的标签绑定会被清空。';
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'format_version' => $version,
            'exported_at' => $file['exported_at'] ?? null,
            'summary' => $summary,
            'overwrite' => $overwrite,
            'optional_current' => $optionalCurrent,
            'dropped' => $dropped,
            'preferences_included' => isset($file['preferences']) && is_array($file['preferences']),
        ];
    }

    /**
     * 恢复：先校验、再备份当前数据，最后整体写入。失败回滚，原数据保持不变。
     */
    public function restore(array $file, string $requestId): array
    {
        $check = $this->validate($file);
        if (!$check['ok']) {
            throw ApiException::unprocessable('备份文件校验未通过，未改动任何数据', ['errors' => $check['errors']]);
        }

        $markerDir = $this->storageDir();
        $marker = $markerDir . '/restore-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $requestId) . '.json';
        if (is_file($marker)) {
            $stored = Repo::decodeJson((string) file_get_contents($marker));
            if (is_array($stored)) {
                $stored['replayed'] = true;
                return $stored;
            }
        }

        $backupPath = $this->writePreRestoreBackup();
        $data = $file['data'];
        $hasContent = $this->contentTablesReady();
        $available = $this->existingTables(array_keys(self::OPTIONAL_COLUMNS));
        $withBackendUrl = $this->hasColumn('platforms', 'backend_url');

        // 可选段先清洗一遍：引用对不上的行跳过（validate 已经拦下结构性问题）
        $optionalRaw = [];
        foreach ($available as $table) {
            if (array_key_exists($table, $data) && is_array($data[$table])) {
                $optionalRaw[$table] = $data[$table];
            }
        }
        $accountIdMap = [];
        foreach ($data['accounts'] as $row) {
            if (isset($row['id']) && is_numeric($row['id'])) {
                $accountIdMap[(int) $row['id']] = true;
            }
        }
        $prepared = $this->prepareOptional($optionalRaw, $accountIdMap);
        if ($prepared['errors'] !== []) {
            throw ApiException::unprocessable('备份文件校验未通过，未改动任何数据', ['errors' => $prepared['errors']]);
        }
        $optionalRows = $prepared['rows'];
        $dropped = $prepared['dropped'];

        $result = Db::tx(function () use ($data, $file, $backupPath, $hasContent, $available, $withBackendUrl, $optionalRows, $dropped): array {
            $pdo = Db::pdo();

            // 平台后台地址：备份里没有这一列时保留现有值（平台是整表重写的，不兜住就丢了）
            $backendUrls = [];
            if ($withBackendUrl) {
                foreach ($pdo->query('SELECT id, backend_url FROM platforms')->fetchAll() as $row) {
                    $backendUrls[(int) $row['id']] = $row['backend_url'];
                }
            }

            // 可选段：备份里有就整段替换。标签是主表，必须先把绑定关系清掉再删标签（外键不允许悬空）
            if (array_key_exists('tags', $optionalRows)) {
                if (in_array('account_tags', $available, true)) {
                    $pdo->exec('DELETE FROM account_tags');
                }
                $pdo->exec('DELETE FROM tags');
            }
            foreach (['account_tags', 'calendar_overrides', 'rule_templates', 'goals'] as $table) {
                if (array_key_exists($table, $optionalRows)) {
                    $pdo->exec("DELETE FROM `{$table}`");
                }
            }

            if ($hasContent) {
                $pdo->exec('DELETE FROM slot_contents');
                $pdo->exec('DELETE FROM content_library');
            }
            $pdo->exec('DELETE FROM slots');
            $pdo->exec('DELETE FROM day_plans');
            $pdo->exec('DELETE FROM rules');
            $pdo->exec('DELETE FROM accounts');
            $pdo->exec('DELETE FROM platforms');
            $pdo->exec('DELETE FROM notes');
            $pdo->exec('DELETE FROM operations');

            if ($withBackendUrl) {
                $insPlatform = $pdo->prepare(
                    'INSERT INTO platforms (id, name, sort_no, backend_url, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
                );
                foreach ($data['platforms'] as $row) {
                    $id = (int) $row['id'];
                    $url = array_key_exists('backend_url', $row) ? $row['backend_url'] : ($backendUrls[$id] ?? null);
                    $insPlatform->execute([
                        $id,
                        $row['name'],
                        (int) ($row['sort_no'] ?? 0),
                        $url === '' ? null : $url,
                        $row['created_at'],
                        $row['updated_at'],
                    ]);
                }
            } else {
                $insPlatform = $pdo->prepare(
                    'INSERT INTO platforms (id, name, sort_no, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
                );
                foreach ($data['platforms'] as $row) {
                    $insPlatform->execute([
                        (int) $row['id'],
                        $row['name'],
                        (int) ($row['sort_no'] ?? 0),
                        $row['created_at'],
                        $row['updated_at'],
                    ]);
                }
            }
            foreach ($data['accounts'] as $row) {
                $pdo->prepare(
                    'INSERT INTO accounts (id, platform_id, name, status, sort_no, memo, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int) $row['id'],
                    (int) $row['platform_id'],
                    $row['name'],
                    $row['status'],
                    (int) ($row['sort_no'] ?? 0),
                    $row['memo'] ?? null,
                    $row['created_at'],
                    $row['updated_at'],
                ]);
            }
            foreach ($data['rules'] as $row) {
                $config = $row['config_json'];
                if (is_array($config)) {
                    $config = Repo::encodeJson($config);
                }
                $pdo->prepare(
                    'INSERT INTO rules (id, account_id, valid_from, valid_to, mode, config_json, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int) $row['id'],
                    (int) $row['account_id'],
                    $row['valid_from'],
                    $row['valid_to'],
                    $row['mode'],
                    (string) $config,
                    $row['created_at'],
                    $row['updated_at'],
                ]);
            }
            foreach ($data['day_plans'] as $row) {
                $pdo->prepare(
                    'INSERT INTO day_plans (id, account_id, plan_date, rule_id, day_type, version, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int) $row['id'],
                    (int) $row['account_id'],
                    $row['plan_date'],
                    $row['rule_id'] === null ? null : (int) $row['rule_id'],
                    $row['day_type'],
                    (int) $row['version'],
                    $row['created_at'],
                    $row['updated_at'],
                ]);
            }
            foreach ($data['slots'] as $row) {
                $pdo->prepare(
                    'INSERT INTO slots (id, plan_id, minute_of_day, checked_at, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int) $row['id'],
                    (int) $row['plan_id'],
                    (int) $row['minute_of_day'],
                    $row['checked_at'] ?? null,
                    $row['created_at'],
                    $row['updated_at'],
                ]);
            }
            foreach ($data['notes'] as $row) {
                $pdo->prepare(
                    'INSERT INTO notes (id, body, pinned, version, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int) $row['id'],
                    (string) $row['body'],
                    (int) ($row['pinned'] ?? 0) ? 1 : 0,
                    (int) ($row['version'] ?? 1),
                    $row['created_at'],
                    $row['updated_at'],
                ]);
            }

            if ($hasContent) {
                foreach ($data['content_library'] ?? [] as $row) {
                    $pdo->prepare(
                        'INSERT INTO content_library (id, account_id, title, body, cover_url, tags, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        (int) $row['id'],
                        $row['account_id'] === null ? null : (int) $row['account_id'],
                        (string) ($row['title'] ?? ''),
                        $row['body'] ?? null,
                        $row['cover_url'] ?? null,
                        $row['tags'] ?? null,
                        $row['created_at'],
                        $row['updated_at'],
                    ]);
                }
                foreach ($data['slot_contents'] ?? [] as $row) {
                    $pdo->prepare(
                        'INSERT INTO slot_contents (id, slot_id, title, body, cover_url, note, source, library_id, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        (int) $row['id'],
                        (int) $row['slot_id'],
                        (string) ($row['title'] ?? ''),
                        $row['body'] ?? null,
                        $row['cover_url'] ?? null,
                        $row['note'] ?? null,
                        (string) ($row['source'] ?? 'manual'),
                        $row['library_id'] === null ? null : (int) $row['library_id'],
                        $row['created_at'],
                        $row['updated_at'],
                    ]);
                }
            }

            // 可选段写入（时间戳缺失时用当前时间兜底，别因为少一个字段就整份恢复失败）
            $now = Clock::utcNow();
            if (array_key_exists('tags', $optionalRows)) {
                $ins = $pdo->prepare('INSERT INTO tags (id, name, sort_no, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
                foreach ($optionalRows['tags'] as $row) {
                    $ins->execute([
                        (int) $row['id'],
                        (string) $row['name'],
                        (int) ($row['sort_no'] ?? 0),
                        $row['created_at'] ?? $now,
                        $row['updated_at'] ?? $now,
                    ]);
                }
            }
            if (array_key_exists('account_tags', $optionalRows)) {
                $ins = $pdo->prepare('INSERT INTO account_tags (account_id, tag_id, created_at) VALUES (?, ?, ?)');
                foreach ($optionalRows['account_tags'] as $row) {
                    $ins->execute([(int) $row['account_id'], (int) $row['tag_id'], $row['created_at'] ?? $now]);
                }
            }
            if (array_key_exists('calendar_overrides', $optionalRows)) {
                $ins = $pdo->prepare(
                    'INSERT INTO calendar_overrides (id, account_id, `date`, type, config_json, note, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($optionalRows['calendar_overrides'] as $row) {
                    $config = $row['config_json'] ?? null;
                    if (is_array($config)) {
                        $config = $config === [] ? null : Repo::encodeJson($config);
                    }
                    $ins->execute([
                        (int) $row['id'],
                        (int) $row['account_id'],
                        (string) $row['date'],
                        (string) $row['type'],
                        $config === null ? null : (string) $config,
                        (string) ($row['note'] ?? ''),
                        $row['created_at'] ?? $now,
                        $row['updated_at'] ?? $now,
                    ]);
                }
            }
            if (array_key_exists('rule_templates', $optionalRows)) {
                $ins = $pdo->prepare(
                    'INSERT INTO rule_templates (id, name, config_json, note, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
                );
                foreach ($optionalRows['rule_templates'] as $row) {
                    $config = $row['config_json'];
                    if (is_array($config)) {
                        $config = Repo::encodeJson($config);
                    }
                    $ins->execute([
                        (int) $row['id'],
                        (string) $row['name'],
                        (string) $config,
                        (string) ($row['note'] ?? ''),
                        $row['created_at'] ?? $now,
                        $row['updated_at'] ?? $now,
                    ]);
                }
            }
            if (array_key_exists('goals', $optionalRows)) {
                $ins = $pdo->prepare(
                    'INSERT INTO goals (id, scope, period_start, account_id, target_count, note, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($optionalRows['goals'] as $row) {
                    $ins->execute([
                        (int) $row['id'],
                        (string) $row['scope'],
                        (string) $row['period_start'],
                        (int) $row['account_id'],
                        (int) $row['target_count'],
                        (string) ($row['note'] ?? ''),
                        $row['created_at'] ?? $now,
                        $row['updated_at'] ?? $now,
                    ]);
                }
            }

            // 备份里没有的可选段：保留现状，只清掉指向已删账号的行（否则界面上会出现「幽灵账号」的标签和目标）
            $cleaned = [];
            if (in_array('account_tags', $available, true) && !array_key_exists('account_tags', $optionalRows)) {
                $cleaned['account_tags'] = (int) $pdo->exec('DELETE FROM account_tags WHERE account_id NOT IN (SELECT id FROM accounts)');
            }
            if (in_array('calendar_overrides', $available, true) && !array_key_exists('calendar_overrides', $optionalRows)) {
                $cleaned['calendar_overrides'] = (int) $pdo->exec(
                    'DELETE FROM calendar_overrides WHERE account_id <> 0 AND account_id NOT IN (SELECT id FROM accounts)'
                );
            }
            if (in_array('goals', $available, true) && !array_key_exists('goals', $optionalRows)) {
                $cleaned['goals'] = (int) $pdo->exec(
                    'DELETE FROM goals WHERE account_id <> 0 AND account_id NOT IN (SELECT id FROM accounts)'
                );
            }

            $userId = \App\Core\Auth::userId();
            if ($userId !== null && isset($file['preferences']) && is_array($file['preferences'])) {
                $pdo->prepare('UPDATE users SET preferences_json = ?, updated_at = ? WHERE id = ?')
                    ->execute([Repo::encodeJson($file['preferences']), Clock::utcNow(), $userId]);
            }

            $summary = [
                'platforms' => count($data['platforms']),
                'accounts' => count($data['accounts']),
                'rules' => count($data['rules']),
                'day_plans' => count($data['day_plans']),
                'slots' => count($data['slots']),
                'notes' => count($data['notes']),
            ];
            if ($hasContent) {
                $summary['content_library'] = count($data['content_library'] ?? []);
                $summary['slot_contents'] = count($data['slot_contents'] ?? []);
            }
            foreach (self::OPTIONAL_COLUMNS as $table => $columns) {
                if (array_key_exists($table, $optionalRows)) {
                    $summary[$table] = count($optionalRows[$table]);
                }
            }

            // 恢复和日志放同一个事务：恢复成功才留痕，回滚了就不该有「已恢复」的记录
            AuditService::log(
                'backup.restore',
                'backup',
                '',
                '从备份恢复数据：' . self::describeSummary($summary),
                null,
                [
                    'exported_at' => $file['exported_at'] ?? null,
                    'summary' => $summary,
                    'cleaned' => $cleaned,
                    'dropped' => $dropped,
                    'pre_restore_backup' => $backupPath,
                ]
            );

            return [
                'restored' => true,
                'summary' => $summary,
                'cleaned' => $cleaned,
                'dropped' => $dropped,
                'pre_restore_backup' => $backupPath,
            ];
        });

        $result['pre_restore_backup'] = $backupPath;
        @file_put_contents($marker, Repo::encodeJson($result));
        return $result;
    }

    private function storageDir(): string
    {
        $dir = (string) Config::get('storage_dir', APP_ROOT . '/storage/backups');
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }

    /** 恢复前把当前数据另存一份，失败时可用它手工还原。 */
    private function writePreRestoreBackup(): string
    {
        $dir = $this->storageDir();
        $name = 'pre-restore-' . (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Ymd-His') . '.json';
        $path = $dir . '/' . $name;
        $export = $this->export();
        @file_put_contents($path, (string) json_encode($export, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 'storage/backups/' . $name;
    }

    /**
     * 清洗可选段。
     *
     * 结构性问题一律报错（缺 id、id 重复、名称重复、日期或类型非法、配置不是合法 JSON）——
     * 这些行写进去会直接炸库。
     * 引用对不上的行只跳过并提示（指向备份里不存在的账号或标签、重复绑定）：
     * 老库里残留这种行很常见，不能因为它让人家恢复不了自己的备份。
     *
     * @param array<string, array> $optional   备份里出现的可选段（表名 => 行数组）
     * @param array<int, true>    $accountIds 备份里存在的账号 ID
     * @return array{rows: array<string, array>, dropped: array<string, int>, errors: string[], warnings: string[]}
     */
    private function prepareOptional(array $optional, array $accountIds): array
    {
        $rows = [];
        $dropped = [];
        $errors = [];
        $warnings = [];

        // ---- 标签 ----
        $tagIds = [];
        if (isset($optional['tags'])) {
            $names = [];
            $keep = [];
            foreach ($optional['tags'] as $row) {
                if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int) $row['id'] <= 0) {
                    $errors[] = 'tags 中存在缺少 id 的记录';
                    continue;
                }
                $id = (int) $row['id'];
                if (isset($tagIds[$id])) {
                    $errors[] = "tags 中 id #{$id} 重复";
                    continue;
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    $errors[] = '标签名称不能为空';
                    continue;
                }
                if (isset($names[$name])) {
                    $errors[] = "标签名称重复：{$name}";
                    continue;
                }
                $tagIds[$id] = true;
                $names[$name] = true;
                $keep[] = $row;
            }
            $rows['tags'] = $keep;
        }

        // ---- 账号与标签的绑定 ----
        if (isset($optional['account_tags'])) {
            if (!isset($optional['tags'])) {
                $errors[] = '备份文件有 account_tags 却没有 tags 数据';
            } else {
                $pairs = [];
                $keep = [];
                $drop = 0;
                foreach ($optional['account_tags'] as $row) {
                    $accountId = (int) ($row['account_id'] ?? 0);
                    $tagId = (int) ($row['tag_id'] ?? 0);
                    if (!isset($accountIds[$accountId]) || !isset($tagIds[$tagId])) {
                        $drop++;
                        continue;
                    }
                    $key = $accountId . '|' . $tagId;
                    if (isset($pairs[$key])) {
                        $drop++;
                        continue;
                    }
                    $pairs[$key] = true;
                    $keep[] = $row;
                }
                if ($drop > 0) {
                    $dropped['account_tags'] = $drop;
                    $warnings[] = "账号标签里有 {$drop} 条指向备份中不存在的账号或标签（或重复绑定），恢复时会跳过。";
                }
                $rows['account_tags'] = $keep;
            }
        }

        // ---- 特殊日历 ----
        if (isset($optional['calendar_overrides'])) {
            $ids = [];
            $seen = [];
            $keep = [];
            $drop = 0;
            foreach ($optional['calendar_overrides'] as $row) {
                if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int) $row['id'] <= 0) {
                    $errors[] = 'calendar_overrides 中存在缺少 id 的记录';
                    continue;
                }
                $id = (int) $row['id'];
                if (isset($ids[$id])) {
                    $errors[] = "calendar_overrides 中 id #{$id} 重复";
                    continue;
                }
                $ids[$id] = true;
                $accountId = (int) ($row['account_id'] ?? -1);
                $date = (string) ($row['date'] ?? '');
                if ($accountId < 0) {
                    $errors[] = "特殊日历 #{$id} 的账号编号不正确";
                    continue;
                }
                if (!Clock::isValidDate($date)) {
                    $errors[] = "特殊日历 #{$id} 的日期不正确：{$date}";
                    continue;
                }
                if (!in_array((string) ($row['type'] ?? ''), CalendarService::TYPES, true)) {
                    $errors[] = "特殊日历 #{$id} 的类型不正确";
                    continue;
                }
                $key = $accountId . '|' . $date;
                if (isset($seen[$key])) {
                    $errors[] = "特殊日历重复：账号 #{$accountId} 的 {$date}";
                    continue;
                }
                if ($accountId > 0 && !isset($accountIds[$accountId])) {
                    $drop++;
                    continue;
                }
                $seen[$key] = true;
                $keep[] = $row;
            }
            if ($drop > 0) {
                $dropped['calendar_overrides'] = $drop;
                $warnings[] = "特殊日历里有 {$drop} 条属于备份中不存在的账号，恢复时会跳过。";
            }
            $rows['calendar_overrides'] = $keep;
        }

        // ---- 规则模板 ----
        if (isset($optional['rule_templates'])) {
            $ids = [];
            $names = [];
            $keep = [];
            foreach ($optional['rule_templates'] as $row) {
                if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int) $row['id'] <= 0) {
                    $errors[] = 'rule_templates 中存在缺少 id 的记录';
                    continue;
                }
                $id = (int) $row['id'];
                if (isset($ids[$id])) {
                    $errors[] = "rule_templates 中 id #{$id} 重复";
                    continue;
                }
                $ids[$id] = true;
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    $errors[] = '规则模板名称不能为空';
                    continue;
                }
                if (isset($names[$name])) {
                    $errors[] = "规则模板名称重复：{$name}";
                    continue;
                }
                $names[$name] = true;
                $config = $row['config_json'] ?? null;
                if (is_string($config)) {
                    if (!is_array(json_decode($config, true))) {
                        $errors[] = "规则模板「{$name}」的配置不是合法 JSON";
                        continue;
                    }
                } elseif (!is_array($config)) {
                    $errors[] = "规则模板「{$name}」缺少配置";
                    continue;
                }
                $keep[] = $row;
            }
            $rows['rule_templates'] = $keep;
        }

        // ---- 目标 ----
        if (isset($optional['goals'])) {
            $ids = [];
            $seen = [];
            $keep = [];
            $drop = 0;
            foreach ($optional['goals'] as $row) {
                if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int) $row['id'] <= 0) {
                    $errors[] = 'goals 中存在缺少 id 的记录';
                    continue;
                }
                $id = (int) $row['id'];
                if (isset($ids[$id])) {
                    $errors[] = "goals 中 id #{$id} 重复";
                    continue;
                }
                $ids[$id] = true;
                $accountId = (int) ($row['account_id'] ?? -1);
                $scope = (string) ($row['scope'] ?? '');
                $period = (string) ($row['period_start'] ?? '');
                if (!in_array($scope, ['week', 'month'], true)) {
                    $errors[] = "目标 #{$id} 的周期类型不正确";
                    continue;
                }
                if (!Clock::isValidDate($period)) {
                    $errors[] = "目标 #{$id} 的周期起始日不正确：{$period}";
                    continue;
                }
                if ($accountId < 0) {
                    $errors[] = "目标 #{$id} 的账号编号不正确";
                    continue;
                }
                if ((int) ($row['target_count'] ?? -1) < 0) {
                    $errors[] = "目标 #{$id} 的条数不能为负";
                    continue;
                }
                $key = $scope . '|' . $period . '|' . $accountId;
                if (isset($seen[$key])) {
                    $errors[] = "目标重复：{$scope} {$period} 账号 #{$accountId}";
                    continue;
                }
                if ($accountId > 0 && !isset($accountIds[$accountId])) {
                    $drop++;
                    continue;
                }
                $seen[$key] = true;
                $keep[] = $row;
            }
            if ($drop > 0) {
                $dropped['goals'] = $drop;
                $warnings[] = "目标里有 {$drop} 条属于备份中不存在的账号，恢复时会跳过。";
            }
            $rows['goals'] = $keep;
        }

        return [
            'rows' => $rows,
            'dropped' => $dropped,
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /** 内容库与内容槽两张表是否都已建好（没跑 004 迁移时返回 false）。 */
    private function contentTablesReady(): bool
    {
        return count($this->existingTables(self::CONTENT_TABLES)) === count(self::CONTENT_TABLES);
    }

    /**
     * 传入的表里，当前库确实存在的那些。
     *
     * @param string[] $tables
     * @return string[]
     */
    private function existingTables(array $tables): array
    {
        $missing = [];
        foreach ($tables as $table) {
            if (!array_key_exists($table, $this->tableCache)) {
                $missing[] = $table;
            }
        }
        if ($missing !== []) {
            $placeholders = implode(', ', array_fill(0, count($missing), '?'));
            $stmt = Db::pdo()->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
            );
            $stmt->execute($missing);
            $found = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $name) {
                $found[(string) $name] = true;
            }
            foreach ($missing as $table) {
                $this->tableCache[$table] = isset($found[$table]);
            }
        }

        $out = [];
        foreach ($tables as $table) {
            if ($this->tableCache[$table] === true) {
                $out[] = $table;
            }
        }
        return $out;
    }

    private function hasColumn(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $this->columnCache)) {
            $stmt = Db::pdo()->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute([$table, $column]);
            $this->columnCache[$key] = (int) $stmt->fetchColumn() > 0;
        }
        return $this->columnCache[$key];
    }

    /** 把恢复的条数说成人话，用在操作日志里。 */
    private static function describeSummary(array $summary): string
    {
        $labels = [
            'platforms' => '平台', 'accounts' => '账号', 'rules' => '规则', 'day_plans' => '排期',
            'slots' => '时间格', 'notes' => '便签', 'content_library' => '内容库', 'slot_contents' => '内容槽',
            'tags' => '标签', 'account_tags' => '标签绑定', 'calendar_overrides' => '特殊日历',
            'rule_templates' => '规则模板', 'goals' => '目标',
        ];
        $parts = [];
        foreach ($summary as $table => $count) {
            $parts[] = ($labels[$table] ?? $table) . ' ' . $count;
        }
        return implode('、', $parts);
    }

    private function indexById(array $rows, string $table, array &$errors): array
    {
        $map = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id'])) {
                $errors[] = "{$table} 中存在缺少 id 的记录";
                continue;
            }
            $id = (int) $row['id'];
            if ($id <= 0) {
                $errors[] = "{$table} 中存在非法的 id";
                continue;
            }
            if (isset($map[$id])) {
                $errors[] = "{$table} 中 id #{$id} 重复";
            }
            $map[$id] = true;
        }
        return $map;
    }
}
