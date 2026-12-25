<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Support\Secret;
use App\Support\UrlGuard;

/**
 * Webhook：排期变更、勾选变更时主动推给外部系统。
 *
 * - 事件在事务提交之后才发（见 PlanService），失败绝不影响主流程；
 * - 签名：X-Paiqiben-Signature: sha256=<HMAC-SHA256(请求体, 密钥)>，密钥加密存储；
 * - 失败进重试队列：1 / 5 / 30 分钟 / 2 小时 / 6 小时，最多 5 次；
 * - 每次投递都有记录（webhook_deliveries），页面能看状态和报错。
 */
final class WebhookService
{
    public const EVENTS = ['plan.changed', 'slot.checked'];

    public const EVENT_LABELS = [
        'plan.changed' => '排期变更',
        'slot.checked' => '勾选变更',
    ];

    public const EVENT_TEST = 'webhook.test';

    private const MAX_ATTEMPTS = 5;

    /** 第 n 次失败后隔多少分钟再试。 */
    private const BACKOFF_MINUTES = [1, 5, 30, 120, 360];

    private const HTTP_TIMEOUT = 8;

    private ?bool $ready = null;

    public function ready(): bool
    {
        if ($this->ready === null) {
            try {
                Db::pdo()->query('SELECT 1 FROM webhooks LIMIT 1');
                $this->ready = true;
            } catch (\PDOException $e) {
                $this->ready = false;
            }
        }
        return $this->ready;
    }

    private function requireReady(): void
    {
        if (!$this->ready()) {
            throw ApiException::unprocessable('数据库里还没有 Webhook 表：请先在 phpMyAdmin 执行升级 SQL（010_open）');
        }
    }

    // ------------------------------------------------------------ 管理

    public function listHooks(): array
    {
        $this->requireReady();
        $rows = Db::pdo()->query(
            'SELECT w.id, w.name, w.url, w.secret, w.events, w.enabled,
                    w.last_delivery_at, w.last_status, w.last_error, w.created_at, w.updated_at,
                    (SELECT COUNT(*) FROM webhook_deliveries d WHERE d.webhook_id = w.id AND d.status = \'pending\') AS pending_count
             FROM webhooks w ORDER BY w.id ASC'
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->present($row);
        }
        return $out;
    }

    private function present(array $row): array
    {
        $events = $this->parseEvents((string) $row['events']);
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'url' => (string) $row['url'],
            // 密钥只说「有没有」，不回显
            'has_secret' => trim((string) ($row['secret'] ?? '')) !== '',
            'events' => $events,
            'event_labels' => array_map(
                static fn (string $event): string => self::EVENT_LABELS[$event] ?? $event,
                $events
            ),
            'enabled' => (int) $row['enabled'] === 1,
            'pending_count' => (int) ($row['pending_count'] ?? 0),
            'last_delivery_at' => Clock::toBeijing($row['last_delivery_at']),
            'last_status' => $row['last_status'],
            'last_error' => $row['last_error'],
            'created_at' => Clock::toBeijing($row['created_at']),
        ];
    }

    /** @return array<int, string> */
    private function parseEvents(string $events): array
    {
        $out = [];
        foreach (explode(',', $events) as $event) {
            $event = trim($event);
            if (in_array($event, self::EVENTS, true) && !in_array($event, $out, true)) {
                $out[] = $event;
            }
        }
        return $out;
    }

    /** @param mixed $raw */
    private function normalizeEvents($raw): array
    {
        if ($raw === null) {
            return self::EVENTS;
        }
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            throw ApiException::unprocessable('events 必须是数组或用逗号分隔的文字');
        }
        $out = [];
        foreach ($raw as $event) {
            if (!is_string($event)) {
                throw ApiException::unprocessable('events 里只能有文字');
            }
            $event = trim($event);
            if ($event === '') {
                continue;
            }
            if (!in_array($event, self::EVENTS, true)) {
                throw ApiException::unprocessable('不支持的事件：' . $event . '（可用：' . implode('、', self::EVENTS) . '）');
            }
            if (!in_array($event, $out, true)) {
                $out[] = $event;
            }
        }
        if ($out === []) {
            throw ApiException::unprocessable('至少要订阅一个事件');
        }
        return $out;
    }

    /** 保存时只查形态：必须是 https，不能带账号密码，不能指向本机或内网。域名等真发请求时再解析。 */
    private function normalizeUrl($value): string
    {
        if (!is_string($value)) {
            throw ApiException::unprocessable('请填写 Webhook 地址');
        }
        $url = trim($value);
        if ($url === '') {
            throw ApiException::unprocessable('请填写 Webhook 地址');
        }
        UrlGuard::assertShape($url);
        return $url;
    }

    private function normalizeSecret($value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return bin2hex(random_bytes(20));
        }
        $secret = trim($value);
        if (mb_strlen($secret) < 8 || mb_strlen($secret) > 200) {
            throw ApiException::unprocessable('签名密钥要在 8 到 200 个字符之间');
        }
        return $secret;
    }

    public function createHook(array $payload): array
    {
        $this->requireReady();

        $name = isset($payload['name']) ? trim((string) $payload['name']) : '';
        if ($name === '') {
            throw ApiException::unprocessable('给这个 Webhook 起个名字');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('名称不能超过 64 个字符');
        }
        $url = $this->normalizeUrl($payload['url'] ?? null);
        $events = $this->normalizeEvents($payload['events'] ?? null);
        $enabled = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : true;
        $secret = $this->normalizeSecret($payload['secret'] ?? null);

        $now = Clock::utcNow();
        $pdo = Db::pdo();
        $pdo->prepare(
            'INSERT INTO webhooks (name, url, secret, events, enabled, last_delivery_at, last_status, last_error, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, NULL, NULL, NULL, ?, ?)'
        )->execute([$name, $url, Secret::encrypt($secret), implode(',', $events), $enabled ? 1 : 0, $now, $now]);
        $id = (int) $pdo->lastInsertId();

        AuditService::log(
            'webhook.create',
            'webhook',
            (string) $id,
            '新增 Webhook「' . $name . '」',
            null,
            ['name' => $name, 'url' => $url, 'events' => $events, 'enabled' => $enabled]
        );

        $row = $this->requireHook($id);
        $out = $this->present($row);
        // 签名密钥只此一次
        $out['secret'] = $secret;
        return $out;
    }

    public function updateHook(int $id, array $payload): array
    {
        $this->requireReady();
        if ($id <= 0) {
            throw ApiException::unprocessable('Webhook 编号不正确');
        }
        $row = $this->requireHook($id);

        $name = array_key_exists('name', $payload) ? trim((string) $payload['name']) : (string) $row['name'];
        if ($name === '') {
            throw ApiException::unprocessable('名称不能为空');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('名称不能超过 64 个字符');
        }
        $url = array_key_exists('url', $payload) ? $this->normalizeUrl($payload['url']) : (string) $row['url'];
        $events = array_key_exists('events', $payload) ? $this->normalizeEvents($payload['events']) : $this->parseEvents((string) $row['events']);
        $enabled = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : (int) $row['enabled'] === 1;

        $secretSql = '';
        $params = [$name, $url, implode(',', $events), $enabled ? 1 : 0, Clock::utcNow()];
        $newSecret = null;
        if (array_key_exists('secret', $payload) && is_string($payload['secret']) && trim($payload['secret']) !== '') {
            $newSecret = $this->normalizeSecret($payload['secret']);
            $secretSql = ', secret = ?';
            $params[] = Secret::encrypt($newSecret);
        }
        $params[] = $id;

        Db::pdo()->prepare(
            "UPDATE webhooks SET name = ?, url = ?, events = ?, enabled = ?, updated_at = ?$secretSql WHERE id = ?"
        )->execute($params);

        AuditService::log(
            'webhook.update',
            'webhook',
            (string) $id,
            '修改 Webhook「' . $name . '」',
            ['name' => $row['name'], 'url' => $row['url'], 'events' => $this->parseEvents((string) $row['events']), 'enabled' => (int) $row['enabled'] === 1],
            ['name' => $name, 'url' => $url, 'events' => $events, 'enabled' => $enabled, 'secret_changed' => $newSecret !== null]
        );

        $out = $this->present($this->requireHook($id));
        if ($newSecret !== null) {
            $out['secret'] = $newSecret;
        }
        return $out;
    }

    public function deleteHook(int $id): array
    {
        $this->requireReady();
        if ($id <= 0) {
            throw ApiException::unprocessable('Webhook 编号不正确');
        }
        $row = $this->requireHook($id);

        return Db::tx(function () use ($id, $row): array {
            Db::pdo()->prepare('DELETE FROM webhooks WHERE id = ?')->execute([$id]);
            AuditService::log(
                'webhook.delete',
                'webhook',
                (string) $id,
                '删除 Webhook「' . $row['name'] . '」',
                ['name' => $row['name'], 'url' => $row['url']],
                null
            );
            return ['deleted' => true, 'id' => $id];
        });
    }

    private function requireHook(int $id): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT id, name, url, secret, events, enabled, last_delivery_at, last_status, last_error, created_at, updated_at
             FROM webhooks WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('这个 Webhook 不存在');
        }
        return $row;
    }

    // ------------------------------------------------------------ 投递

    /** 手动测试：发一条 webhook.test 事件，不进重试队列。 */
    public function testHook(int $id): array
    {
        $this->requireReady();
        $row = $this->requireHook($id);
        $payload = [
            'event' => self::EVENT_TEST,
            'occurred_at' => Clock::toBeijing(Clock::utcNow()),
            'data' => [
                'message' => '这是一条测试推送，收到就说明地址和签名都对',
                'webhook_id' => $id,
                'webhook_name' => (string) $row['name'],
            ],
        ];
        $deliveryId = $this->enqueue($id, self::EVENT_TEST, $payload);
        return $this->deliver($deliveryId);
    }

    /**
     * 事件入口：给所有订阅了这个事件的启用中的 Webhook 排一条投递并立刻发一次。
     * 任何异常都吞掉并记日志——Webhook 出问题绝不能把排期保存搞失败。
     *
     * @return array{queued:int, sent:int, failed:int}
     */
    public function emit(string $event, array $data): array
    {
        $out = ['queued' => 0, 'sent' => 0, 'failed' => 0];
        try {
            if (!$this->ready() || !in_array($event, self::EVENTS, true)) {
                return $out;
            }
            $hooks = Db::pdo()->query('SELECT id, events FROM webhooks WHERE enabled = 1 ORDER BY id ASC')->fetchAll();
            if ($hooks === []) {
                return $out;
            }

            $payload = [
                'event' => $event,
                'occurred_at' => Clock::toBeijing(Clock::utcNow()),
                'data' => $data,
            ];

            foreach ($hooks as $hook) {
                if (!in_array($event, $this->parseEvents((string) $hook['events']), true)) {
                    continue;
                }
                $deliveryId = $this->enqueue((int) $hook['id'], $event, $payload);
                $out['queued']++;
                $result = $this->deliver($deliveryId);
                if ($result['ok']) {
                    $out['sent']++;
                } else {
                    $out['failed']++;
                }
            }
        } catch (\Throwable $e) {
            $this->log('Webhook 事件 ' . $event . ' 处理失败：' . $e->getMessage());
        }
        return $out;
    }

    private function enqueue(int $hookId, string $event, array $payload): int
    {
        $now = Clock::utcNow();
        $pdo = Db::pdo();
        $pdo->prepare(
            'INSERT INTO webhook_deliveries (webhook_id, event, payload_json, status, attempts, last_error, next_retry_at, created_at, sent_at)
             VALUES (?, ?, ?, ?, 0, NULL, ?, ?, NULL)'
        )->execute([
            $hookId,
            $event,
            Repo::encodeJson($payload),
            'pending',
            $now,
            $now,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /** 发一条投递；失败按退避表排下一次重试。 */
    public function deliver(int $deliveryId): array
    {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            'SELECT d.id, d.webhook_id, d.event, d.payload_json, d.status, d.attempts,
                    w.url, w.secret, w.name AS webhook_name
             FROM webhook_deliveries d
             JOIN webhooks w ON w.id = d.webhook_id
             WHERE d.id = ?'
        );
        $stmt->execute([$deliveryId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return ['ok' => false, 'message' => '投递记录不存在', 'status' => 'failed', 'attempts' => 0];
        }

        $attempts = (int) $row['attempts'] + 1;
        $now = Clock::utcNow();

        // 事件体重新编码一次：签名要对着实际发出去的字节算
        $payload = Repo::decodeJson((string) $row['payload_json']) ?? [];
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = [
            'Content-Type: application/json',
            'User-Agent: paiqiben-webhook/1.0',
            'X-Paiqiben-Event: ' . (string) $row['event'],
            'X-Paiqiben-Delivery: ' . (int) $row['id'],
        ];
        $secret = Secret::decrypt($row['secret'] ?? null);
        if ($secret !== '') {
            $headers[] = 'X-Paiqiben-Signature: sha256=' . hash_hmac('sha256', $json, $secret);
        }

        $result = $this->post((string) $row['url'], $json, $headers);

        if ($result['ok']) {
            $pdo->prepare(
                'UPDATE webhook_deliveries SET status = ?, attempts = ?, last_error = NULL, next_retry_at = NULL, sent_at = ?
                 WHERE id = ?'
            )->execute(['sent', $attempts, $now, $deliveryId]);
            $pdo->prepare('UPDATE webhooks SET last_delivery_at = ?, last_status = ?, last_error = NULL, updated_at = ? WHERE id = ?')
                ->execute([$now, 'sent', $now, (int) $row['webhook_id']]);

            return [
                'ok' => true,
                'message' => '对方已收到（HTTP ' . $result['status'] . '）',
                'status' => 'sent',
                'attempts' => $attempts,
                'delivery_id' => $deliveryId,
            ];
        }

        $message = mb_substr((string) $result['message'], 0, 490);
        $giveUp = $attempts >= self::MAX_ATTEMPTS;
        $nextRetry = null;
        if (!$giveUp) {
            $minutes = self::BACKOFF_MINUTES[min($attempts - 1, count(self::BACKOFF_MINUTES) - 1)];
            $nextRetry = (new \DateTimeImmutable($now, new \DateTimeZone('UTC')))
                ->modify('+' . $minutes . ' minutes')
                ->format('Y-m-d H:i:s');
        }

        $pdo->prepare(
            'UPDATE webhook_deliveries SET status = ?, attempts = ?, last_error = ?, next_retry_at = ? WHERE id = ?'
        )->execute([$giveUp ? 'failed' : 'pending', $attempts, $message, $nextRetry, $deliveryId]);
        $pdo->prepare('UPDATE webhooks SET last_delivery_at = ?, last_status = ?, last_error = ?, updated_at = ? WHERE id = ?')
            ->execute([$now, $giveUp ? 'failed' : 'pending', $message, $now, (int) $row['webhook_id']]);

        return [
            'ok' => false,
            'message' => $message,
            'status' => $giveUp ? 'failed' : 'pending',
            'attempts' => $attempts,
            'next_retry_at' => $nextRetry === null ? null : Clock::toBeijing($nextRetry),
            'delivery_id' => $deliveryId,
        ];
    }

    /** 重试到期的投递（计划任务 bin/webhooks.php 调）。 */
    public function retryDue(int $limit = 50): array
    {
        $summary = ['checked' => 0, 'sent' => 0, 'failed' => 0];
        if (!$this->ready()) {
            return $summary;
        }

        $limit = max(1, min(200, $limit));
        $stmt = Db::pdo()->prepare(
            "SELECT id FROM webhook_deliveries
             WHERE status = 'pending' AND attempts < ? AND (next_retry_at IS NULL OR next_retry_at <= ?)
             ORDER BY id ASC LIMIT ?"
        );
        $stmt->bindValue(1, self::MAX_ATTEMPTS, \PDO::PARAM_INT);
        $stmt->bindValue(2, Clock::utcNow());
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        foreach ($stmt->fetchAll() as $row) {
            $summary['checked']++;
            $result = $this->deliver((int) $row['id']);
            if ($result['ok']) {
                $summary['sent']++;
            } else {
                $summary['failed']++;
            }
        }
        return $summary;
    }

    public function listDeliveries(array $query = []): array
    {
        $this->requireReady();

        $limit = isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50;
        $limit = max(1, min(200, $limit));

        $where = [];
        $params = [];
        if (isset($query['webhook_id']) && is_numeric($query['webhook_id']) && (int) $query['webhook_id'] > 0) {
            $where[] = 'd.webhook_id = ?';
            $params[] = (int) $query['webhook_id'];
        }
        if (isset($query['status']) && in_array((string) $query['status'], ['pending', 'sent', 'failed'], true)) {
            $where[] = 'd.status = ?';
            $params[] = (string) $query['status'];
        }

        $sql = 'SELECT d.id, d.webhook_id, d.event, d.payload_json, d.status, d.attempts, d.last_error,
                       d.next_retry_at, d.created_at, d.sent_at, w.name AS webhook_name, w.url
                FROM webhook_deliveries d
                JOIN webhooks w ON w.id = d.webhook_id';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY d.id DESC LIMIT ?';

        $stmt = Db::pdo()->prepare($sql);
        $i = 1;
        foreach ($params as $param) {
            $stmt->bindValue($i++, $param);
        }
        $stmt->bindValue($i, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'webhook_id' => (int) $row['webhook_id'],
                'webhook_name' => (string) $row['webhook_name'],
                'url' => (string) $row['url'],
                'event' => (string) $row['event'],
                'event_label' => self::EVENT_LABELS[(string) $row['event']] ?? '测试推送',
                'payload' => Repo::decodeJson((string) $row['payload_json']),
                'status' => (string) $row['status'],
                'attempts' => (int) $row['attempts'],
                'last_error' => $row['last_error'],
                'next_retry_at' => Clock::toBeijing($row['next_retry_at']),
                'created_at' => Clock::toBeijing($row['created_at']),
                'sent_at' => Clock::toBeijing($row['sent_at']),
            ];
        }

        return [
            'deliveries' => $out,
            'pending_count' => (int) Db::pdo()->query(
                "SELECT COUNT(*) FROM webhook_deliveries WHERE status = 'pending'"
            )->fetchColumn(),
            'max_attempts' => self::MAX_ATTEMPTS,
        ];
    }

    /** @return array{ok:bool, status:int, message:string} */
    private function post(string $url, string $json, array $headers): array
    {
        // 真发请求前再守一遍：库里的地址可能是升级前存进来的，域名也可能中途解析到内网
        try {
            $checked = UrlGuard::assert($url);
        } catch (ApiException $e) {
            return ['ok' => false, 'status' => 0, 'message' => '请求失败：' . $e->getMessage()];
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::HTTP_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => false,
                // 连接钉在已经校验过的 IP 上，防 DNS 重绑定
                CURLOPT_RESOLVE => UrlGuard::resolveEntries($checked),
            ]);
            $body = curl_exec($ch);
            $error = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($body === false) {
                // curl 的原文会带 IP、端口、内网主机名，只留人话
                return ['ok' => false, 'status' => 0, 'message' => '请求失败：' . self::friendlyError($error)];
            }
            if ($status < 200 || $status >= 300) {
                return [
                    'ok' => false,
                    'status' => $status,
                    'message' => '对方返回 HTTP ' . $status . '：' . mb_substr(trim((string) $body), 0, 200),
                ];
            }
            return ['ok' => true, 'status' => $status, 'message' => 'ok'];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $json,
                'timeout' => self::HTTP_TIMEOUT,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'message' => '请求失败：网络错误'];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        if ($status !== 0 && ($status < 200 || $status >= 300)) {
            return ['ok' => false, 'status' => $status, 'message' => '对方返回 HTTP ' . $status];
        }
        return ['ok' => true, 'status' => $status, 'message' => 'ok'];
    }

    private static function friendlyError(string $raw): string
    {
        $low = strtolower($raw);
        if (str_contains($low, 'timed out') || str_contains($low, 'timeout')) {
            return '对方长时间没有响应';
        }
        if (str_contains($low, 'resolve host') || str_contains($low, 'could not resolve')) {
            return '域名解析不出来';
        }
        if (str_contains($low, 'certificate') || str_contains($low, 'ssl')) {
            return '对方的 https 证书有问题';
        }
        return '连不上对方服务器';
    }

    private function log(string $message): void
    {
        $dir = (string) Config::get('log_dir', APP_ROOT . '/storage/logs');
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents($dir . '/app.log', '[' . Clock::utcNow() . '] ' . $message . "\n", FILE_APPEND);
    }
}
