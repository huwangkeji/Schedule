<?php
declare(strict_types=1);

/**
 * 排期本 · 验收测试（对应开发文档第 8 节 12 条用例）
 *
 * 用法：
 *   php tests/acceptance.php [接口地址] [登录名] [密码]
 *   默认 http://127.0.0.1:8899 admin admin12345
 *
 * 前置条件：
 *   1. 服务端以 APP_ENV=testing、APP_CLOCK_OVERRIDE="2026-12-23 14:00:00" 运行
 *      （固定测试日期与"现在"，用例 06 才能复现文档中的 14:00 重排）；
 *   2. 使用测试库（库名包含 test）或 APP_ENV=testing，否则拒绝重置数据；
 *   3. 需要 PHP curl 扩展。
 *
 * 每个用例执行前都会重置并重建示例数据（头条 A、头条 B、公众号 C）。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Db;

$baseUrl = rtrim($argv[1] ?? 'http://127.0.0.1:8899', '/');
$login = $argv[2] ?? 'admin';
$password = $argv[3] ?? 'admin12345';

$dbName = (string) Config::get('db.name');
if (!str_contains($dbName, 'test') && Config::get('env') !== 'testing') {
    fwrite(STDERR, "拒绝执行：仅允许在测试库（库名含 test）或 APP_ENV=testing 下重置数据。\n");
    exit(1);
}

const TODAY = '2026-12-23';
const TOMORROW = '2026-12-24';
const YESTERDAY = '2026-12-22';
const DAY_AFTER = '2026-12-25';

// ---------------------------------------------------------------- 客户端

final class Client
{
    private string $base;
    private string $cookieFile;
    private ?string $csrf = null;
    public int $lastStatus = 0;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'pqb-cookie-');
    }

    public function __destruct()
    {
        @unlink($this->cookieFile);
    }

    public function csrf(): ?string
    {
        return $this->csrf;
    }

    public function setCsrf(?string $token): void
    {
        $this->csrf = $token;
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $path, $body);
    }

    public function patch(string $path, array $body = []): array
    {
        return $this->request('PATCH', $path, $body);
    }

    public function delete(string $path, array $body = []): array
    {
        return $this->request('DELETE', $path, $body);
    }

    public function request(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['Accept: application/json'];
        if ($this->csrf !== null) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("请求失败 {$method} {$path}：{$error}");
        }
        $this->lastStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : ['raw' => $raw];
    }
}

// ---------------------------------------------------------------- 断言与记录

final class Runner
{
    public array $results = [];
    private ?string $current = null;
    private array $currentNotes = [];
    private bool $currentOk = true;

    public function start(string $code, string $title): void
    {
        $this->current = $code;
        $this->currentNotes = [];
        $this->currentOk = true;
        $this->currentTitle = $title;
    }

    private string $currentTitle = '';

    public function check(bool $condition, string $note): void
    {
        $this->currentNotes[] = ($condition ? '✓ ' : '✗ ') . $note;
        if (!$condition) {
            $this->currentOk = false;
        }
    }

    public function equals($expected, $actual, string $note): void
    {
        $ok = $expected === $actual;
        if (!$ok) {
            $note .= sprintf('（期望 %s，实际 %s）', json_encode($expected, JSON_UNESCAPED_UNICODE), json_encode($actual, JSON_UNESCAPED_UNICODE));
        }
        $this->check($ok, $note);
    }

    public function finish(): void
    {
        $this->results[] = [
            'code' => $this->current,
            'title' => $this->currentTitle,
            'ok' => $this->currentOk,
            'notes' => $this->currentNotes,
        ];
        $status = $this->currentOk ? '通过' : '未通过';
        echo "[{$this->current}] {$this->currentTitle} —— {$status}\n";
        foreach ($this->currentNotes as $note) {
            echo "    {$note}\n";
        }
    }

    public function summary(): int
    {
        $failed = 0;
        foreach ($this->results as $result) {
            if (!$result['ok']) {
                $failed++;
            }
        }
        echo "\n共 " . count($this->results) . " 条用例，通过 " . (count($this->results) - $failed) . " 条，未通过 {$failed} 条。\n";
        return $failed === 0 ? 0 : 1;
    }
}

$runner = new Runner();
$client = new Client($baseUrl);

// ---------------------------------------------------------------- 工具

function resetData(): void
{
    $pdo = Db::pdo();
    $pdo->exec('DELETE FROM slots');
    $pdo->exec('DELETE FROM day_plans');
    $pdo->exec('DELETE FROM rules');
    $pdo->exec('DELETE FROM accounts');
    $pdo->exec('DELETE FROM operations');
    $pdo->exec('DELETE FROM notes');
    $pdo->exec("DELETE FROM platforms WHERE name NOT IN ('今日头条','微信公众号')");
}

function requestId(string $prefix = 't'): string
{
    return $prefix . '-' . bin2hex(random_bytes(8));
}

function login(Client $client, string $login, string $password): void
{
    $state = $client->get('/api/session');
    $client->setCsrf($state['csrf_token'] ?? null);
    $res = $client->post('/api/session', ['login' => $login, 'password' => $password]);
    if (($res['authenticated'] ?? false) !== true) {
        throw new RuntimeException('登录失败：' . json_encode($res, JSON_UNESCAPED_UNICODE));
    }
    $client->setCsrf($res['csrf_token'] ?? null);
}

/** 查找账号在指定日期的整行数据。 */
function row(Client $client, string $date, string $accountName): array
{
    $day = $client->get('/api/day?date=' . $date);
    foreach ($day['groups'] ?? [] as $group) {
        foreach ($group['accounts'] as $account) {
            if ($account['name'] === $accountName) {
                return $account;
            }
        }
    }
    throw new RuntimeException("在 {$date} 找不到账号 {$accountName}");
}

function slotByTime(array $accountRow, string $time): array
{
    foreach ($accountRow['slots'] as $slot) {
        if ($slot['time'] === $time) {
            return $slot;
        }
    }
    throw new RuntimeException("账号 {$accountRow['name']} 没有 {$time} 的时间格");
}

function timesOf(array $accountRow): array
{
    return array_map(static fn (array $s): string => $s['time'], $accountRow['slots']);
}

function toggle(Client $client, array $slot, bool $checked, int $version, ?string $requestId = null): array
{
    return $client->patch('/api/slots/' . $slot['id'], [
        'checked' => $checked,
        'version' => $version,
        'request_id' => $requestId ?? requestId('slot'),
    ]);
}

/** 创建账号：先预览再按预览值保存。 */
function createAccount(Client $client, array $payload): array
{
    $preview = $client->post('/api/plans/preview', [
        'operation' => 'rule',
        'date' => $payload['effective_date'],
        'accounts' => [['account_id' => null, 'config' => $payload['config']]],
    ]);
    if (!($preview['ok'] ?? false)) {
        throw new RuntimeException('预览失败：' . json_encode($preview, JSON_UNESCAPED_UNICODE));
    }
    $minutes = $preview['items'][0]['proposed']['minutes'] ?? [];
    $payload['initial_minutes'] = $minutes;
    $res = $client->post('/api/accounts', $payload);
    if ($client->lastStatus !== 200) {
        throw new RuntimeException('创建账号失败：' . json_encode($res, JSON_UNESCAPED_UNICODE));
    }
    $res['preview_minutes'] = $minutes;
    return $res;
}

/** 重建文档第 1 节的示例数据：头条 A、头条 B、公众号 C，23 日与 24 日都有排期。 */
function buildBase(Client $client): array
{
    resetData();

    $a = createAccount($client, [
        'platform_name' => '今日头条',
        'name' => '头条 A',
        'effective_date' => TODAY,
        'config' => [
            'mode' => 'manual',
            'times' => ['08:00', '13:00', '20:00'],
            'stagger_enabled' => true,
            'stagger_offset' => 10,
            'daily_repeat' => true,
        ],
    ]);
    $b = createAccount($client, [
        'platform_name' => '今日头条',
        'name' => '头条 B',
        'effective_date' => TODAY,
        'config' => [
            'mode' => 'manual',
            'times' => ['08:00', '13:00', '20:00'],
            'stagger_enabled' => true,
            'stagger_offset' => 10,
            'daily_repeat' => true,
        ],
    ]);
    $c = createAccount($client, [
        'platform_name' => '微信公众号',
        'name' => '公众号 C',
        'effective_date' => TODAY,
        'config' => [
            'mode' => 'manual',
            'times' => ['09:00', '18:00'],
            'daily_repeat' => true,
        ],
    ]);

    $client->post('/api/plans/ensure', ['from' => TODAY, 'to' => TOMORROW]);

    return ['A' => $a, 'B' => $b, 'C' => $c];
}

/** 把 24 日勾成文档第 1 页示例：5/8 已完成。 */
function applyExampleChecks(Client $client): void
{
    foreach (['头条 A' => ['08:00', '13:00', '20:00'], '头条 B' => ['08:10'], '公众号 C' => ['09:00']] as $name => $times) {
        $accountRow = row($client, TOMORROW, $name);
        $version = (int) $accountRow['version'];
        foreach ($times as $time) {
            $slot = slotByTime($accountRow, $time);
            $res = toggle($client, $slot, true, $version);
            if ($client->lastStatus !== 200) {
                throw new RuntimeException('勾选失败：' . json_encode($res, JSON_UNESCAPED_UNICODE));
            }
            $version = (int) $res['version'];
        }
    }
}

function dayStats(Client $client, string $date): array
{
    return $client->get('/api/day?date=' . $date)['stats'];
}

// ---------------------------------------------------------------- 开始

echo "接口地址：{$baseUrl}\n";
login($client, $login, $password);

$probe = $client->get('/api/day');
$runner->start('00', '测试环境自检');
$runner->equals(TODAY, $probe['date'] ?? null, '服务器"今天"为 2026-12-23');
$runner->equals('14:00', $probe['now_time'] ?? null, '服务器当前时间为 14:00（需设置 APP_CLOCK_OVERRIDE）');
$runner->finish();

// ---- 01
$runner->start('01', '建立头条 A、头条 B 和公众号 C，按第 1 页排出 24 日的时间格');
buildBase($client);
$day = $client->get('/api/day?date=' . TOMORROW);
$runner->equals(3, count($day['groups'][0]['accounts']) + count($day['groups'][1]['accounts'] ?? []), '共 3 个账号');
$runner->equals(8, (int) $day['stats']['total'], '共 8 个时间格');
$runner->equals(['08:00', '13:00', '20:00'], timesOf(row($client, TOMORROW, '头条 A')), '头条 A 为 08:00、13:00、20:00');
$runner->equals(['08:10', '13:10', '20:10'], timesOf(row($client, TOMORROW, '头条 B')), '头条 B 错峰 10 分钟');
$runner->equals(['09:00', '18:00'], timesOf(row($client, TOMORROW, '公众号 C')), '公众号 C 为 09:00、18:00');
$runner->equals('0', $day['stats']['rate'], '初始完成率 0%');
$runner->finish();

// ---- 02
$runner->start('02', '在第 1 页示例上，勾选头条 B 的 13:10，刷新并重新登录');
buildBase($client);
applyExampleChecks($client);
$before = dayStats($client, TOMORROW);
$runner->equals('62.5', $before['rate'], '示例状态完成率 62.5%');
$day23Before = $client->get('/api/day?date=' . TODAY);

$bRow = row($client, TOMORROW, '头条 B');
$slot = slotByTime($bRow, '13:10');
$res = toggle($client, $slot, true, (int) $bRow['version']);
$runner->equals(200, $client->lastStatus, '勾选请求成功');
$runner->equals(2, (int) $res['done'], '接口返回头条 B 已完成 2 格');
$runner->equals(3, (int) $res['total'], '接口返回头条 B 共 3 格');

login($client, $login, $password); // 重新登录
$bRow = row($client, TOMORROW, '头条 B');
$runner->equals('2/3', $bRow['done'] . '/' . $bRow['total'], '重新登录后头条 B 为 2/3');
$stats = dayStats($client, TOMORROW);
$runner->equals(6, (int) $stats['done'], '全天已完成 6 格');
$runner->equals(8, (int) $stats['total'], '全天共 8 格');
$runner->equals('75', $stats['rate'], '完成率 75%');
$day23After = $client->get('/api/day?date=' . TODAY);
$runner->equals(
    json_encode($day23Before['groups'], JSON_UNESCAPED_UNICODE),
    json_encode($day23After['groups'], JSON_UNESCAPED_UNICODE),
    '23 日数据保持原样'
);
$runner->finish();

// ---- 03
$runner->start('03', '头条 B 有 1 格已勾，点整行完成，再点撤销');
buildBase($client);
$bRow = row($client, TOMORROW, '头条 B');
$slot = slotByTime($bRow, '08:10');
$res = toggle($client, $slot, true, (int) $bRow['version']);
$originalCheckedAt = $res['checked_at'] ?? null;
$version = (int) $res['version'];

$complete = $client->post('/api/plans/' . $bRow['plan_id'] . '/complete', [
    'version' => $version,
    'request_id' => requestId('complete'),
]);
$runner->equals(200, $client->lastStatus, '整行完成请求成功');
$runner->equals(2, (int) $complete['changed'], '本次补勾 2 格');
$runner->equals('3/3', $complete['done'] . '/' . $complete['total'], '头条 B 变为 3/3');

$undo = $client->post('/api/operations/' . $complete['operation_id'] . '/undo', [
    'request_id' => requestId('undo'),
]);
$runner->equals(200, $client->lastStatus, '撤销请求成功');
$bRow = row($client, TOMORROW, '头条 B');
$runner->equals('1/3', $bRow['done'] . '/' . $bRow['total'], '撤销后恢复 1/3');
$kept = slotByTime($bRow, '08:10');
$runner->equals($originalCheckedAt, $kept['checked_at'], '原先那格的勾选时间保留');
$runner->finish();

// ---- 04
$runner->start('04', '23 日提前勾完 24 日，跨过零点并重复执行补齐任务两次');
buildBase($client);
applyExampleChecks($client);
foreach (['头条 A' => ['08:00', '13:00', '20:00'], '头条 B' => ['13:10', '20:10'], '公众号 C' => ['18:00']] as $name => $times) {
    $accountRow = row($client, TOMORROW, $name);
    $version = (int) $accountRow['version'];
    foreach ($times as $time) {
        $res = toggle($client, slotByTime($accountRow, $time), true, $version);
        $version = (int) $res['version'];
    }
}
$before24 = $client->get('/api/day?date=' . TOMORROW);

for ($i = 0; $i < 2; $i++) {
    $client->post('/api/plans/ensure', ['from' => TOMORROW, 'to' => DAY_AFTER]);
    exec(escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/ensure-plans.php') . ' ' . TOMORROW . ' ' . DAY_AFTER . ' 2>&1', $out, $code);
    $out = [];
}

$after24 = $client->get('/api/day?date=' . TOMORROW);
$runner->equals(8, (int) $after24['stats']['done'], '24 日 8 格全部完成，进度不丢失');
$runner->equals(8, (int) $after24['stats']['total'], '24 日仍为 8 格，没有重复生成');
$runner->equals(
    json_encode($before24['groups'], JSON_UNESCAPED_UNICODE),
    json_encode($after24['groups'], JSON_UNESCAPED_UNICODE),
    '重复补齐后 24 日数据完全一致'
);
$day23 = $client->get('/api/day?date=' . TODAY);
$runner->equals(8, (int) $day23['stats']['total'], '23 日记录可查');
$runner->equals(0, (int) $day23['stats']['done'], '23 日勾选数保持 0');
$day25 = $client->get('/api/day?date=' . DAY_AFTER);
$runner->equals(0, (int) $day25['stats']['done'], '25 日不继承对勾');
$runner->equals(8, (int) $day25['stats']['total'], '25 日按规则生成 8 格');
$runner->finish();

// ---- 05
$runner->start('05', '08:00 至 20:00 分别均分 1 条、5 条');
buildBase($client);
$p1 = $client->post('/api/plans/preview', [
    'operation' => 'rule',
    'date' => TOMORROW,
    'accounts' => [['account_id' => null, 'config' => ['mode' => 'even', 'count' => 1, 'start' => '08:00', 'end' => '20:00']]],
]);
$runner->equals(['08:00'], $p1['items'][0]['proposed']['times'], '1 条取 08:00');
$p5 = $client->post('/api/plans/preview', [
    'operation' => 'rule',
    'date' => TOMORROW,
    'accounts' => [['account_id' => null, 'config' => ['mode' => 'even', 'count' => 5, 'start' => '08:00', 'end' => '20:00']]],
]);
$runner->equals(['08:00', '11:00', '14:00', '17:00', '20:00'], $p5['items'][0]['proposed']['times'], '5 条依次为 08:00、11:00、14:00、17:00、20:00');
$pfixed = $client->post('/api/plans/preview', [
    'operation' => 'rule',
    'date' => TOMORROW,
    'accounts' => [['account_id' => null, 'config' => ['mode' => 'fixed', 'count' => 3, 'start' => '08:00', 'end' => '20:00', 'interval' => 90]]],
]);
$runner->equals(['08:00', '09:30', '11:00'], $pfixed['items'][0]['proposed']['times'], '固定间隔 90 分钟得到 08:00、09:30、11:00');
$runner->finish();

// ---- 06
$runner->start('06', '14:00 重算至 22:00，原有 2 格已勾，3 格待处理');
buildBase($client);
$created = createAccount($client, [
    'platform_name' => '今日头条',
    'name' => '重排测试号',
    'effective_date' => TODAY,
    'config' => [
        'mode' => 'manual',
        'times' => ['08:00', '11:00', '14:00', '17:00', '20:00'],
        'start' => '08:00',
        'end' => '22:00',
        'daily_repeat' => true,
    ],
]);
$dRow = row($client, TODAY, '重排测试号');
$version = (int) $dRow['version'];
$ids = [];
foreach (['08:00', '11:00'] as $time) {
    $slot = slotByTime($dRow, $time);
    $ids[$time] = $slot['id'];
    $res = toggle($client, $slot, true, $version);
    $version = (int) $res['version'];
}
$dRow = row($client, TODAY, '重排测试号');
$originalCheckedAt = [];
foreach ($dRow['slots'] as $slot) {
    if ($slot['checked']) {
        $originalCheckedAt[$slot['time']] = $slot['checked_at'];
    }
}

$preview = $client->post('/api/plans/preview', [
    'operation' => 'recompute',
    'date' => TODAY,
    'accounts' => [['account_id' => $dRow['account_id']]],
]);
$runner->check((bool) $preview['ok'], '重排预览成功');
$runner->equals(['14:00', '18:00', '22:00'], array_values(array_diff($preview['items'][0]['proposed']['times'], ['08:00', '11:00'])), '未勾格重排为 14:00、18:00、22:00');

$apply = $client->post('/api/plans/apply', [
    'request_id' => requestId('recompute'),
    'operation' => 'recompute',
    'date' => TODAY,
    'items' => [[
        'account_id' => $dRow['account_id'],
        'version' => (int) $dRow['version'],
        'minutes' => $preview['items'][0]['proposed']['minutes'],
        'day_type' => 'normal',
    ]],
]);
$runner->equals(200, $client->lastStatus, '重排保存成功');
$dRow = row($client, TODAY, '重排测试号');
$runner->equals(['08:00', '11:00', '14:00', '18:00', '22:00'], timesOf($dRow), '保存后共 5 格');
$runner->equals(2, (int) $dRow['done'], '原有 2 格仍为已勾');
$keptOk = true;
foreach ($dRow['slots'] as $slot) {
    if (in_array($slot['time'], ['08:00', '11:00'], true)) {
        if ($slot['id'] !== $ids[$slot['time']] || $slot['checked_at'] !== $originalCheckedAt[$slot['time']]) {
            $keptOk = false;
        }
    }
}
$runner->check($keptOk, '已勾格的 ID 与勾选时间保持不变');
$runner->finish();

// ---- 07
$runner->start('07', '分别尝试 3 分钟排 5 条、手动重复时间、错峰超出最晚限制');
buildBase($client);
$before = $client->get('/api/day?date=' . TOMORROW);

$cap = $client->post('/api/plans/preview', [
    'operation' => 'rule',
    'date' => TOMORROW,
    'accounts' => [['account_id' => null, 'config' => ['mode' => 'even', 'count' => 5, 'start' => '21:58', 'end' => '22:00']]],
]);
$runner->check(!($cap['ok'] ?? true), '3 分钟排 5 条被阻止');
$runner->check(
    str_contains($cap['items'][0]['errors'][0]['message'] ?? '', '最多可排 3 条，请减少 2 条或延长结束时间'),
    '提示"最多可排 3 条，请减少 2 条或延长结束时间"'
);

$dup = $client->post('/api/plans/preview', [
    'operation' => 'rule',
    'date' => TOMORROW,
    'accounts' => [['account_id' => null, 'config' => ['mode' => 'manual', 'times' => ['08:00', '13:00', '08:00']]]],
]);
$runner->check(!($dup['ok'] ?? true), '手动重复时间被阻止');
$runner->check(
    str_contains($dup['items'][0]['errors'][0]['message'] ?? '', '第 3 个输入框'),
    '提示定位到重复的输入框'
);

$latest = $client->post('/api/plans/preview', [
    'operation' => 'rule',
    'date' => TOMORROW,
    'accounts' => [[
        'account_id' => null,
        'config' => [
            'mode' => 'manual',
            'times' => ['23:30', '23:50'],
            'stagger_enabled' => true,
            'stagger_offset' => 10,
        ],
    ]],
]);
$runner->check(!($latest['ok'] ?? true), '错峰超出最晚限制被阻止');
$runner->check(
    str_contains($latest['items'][0]['errors'][0]['message'] ?? '', '超出最晚允许时间'),
    '提示超出最晚允许时间'
);

$aRow = row($client, TOMORROW, '头条 A');
$slot = slotByTime($aRow, '08:00');
toggle($client, $slot, true, (int) $aRow['version']);
$aRow = row($client, TOMORROW, '头条 A');
$bad = $client->post('/api/plans/apply', [
    'request_id' => requestId('bad'),
    'operation' => 'apply',
    'date' => TOMORROW,
    'items' => [[
        'account_id' => $aRow['account_id'],
        'version' => (int) $aRow['version'],
        'minutes' => [600, 700],
        'day_type' => 'normal',
    ]],
]);
$runner->equals(422, $client->lastStatus, '覆盖已勾格的保存被拒绝');
$after = $client->get('/api/day?date=' . TOMORROW);
$runner->equals(1, (int) $after['stats']['done'], '原有数据未被改动');
$runner->finish();

// ---- 08
$runner->start('08', '随机生成并保存，刷新页面；次日使用"复制昨日"');
buildBase($client);
$random = createAccount($client, [
    'platform_name' => '今日头条',
    'name' => '随机测试号',
    'effective_date' => TODAY,
    'config' => [
        'mode' => 'random',
        'count' => 4,
        'start' => '08:00',
        'end' => '20:00',
        'rand_min' => 60,
        'rand_max' => 90,
        'daily_repeat' => true,
    ],
]);
$previewMinutes = $random['preview_minutes'];
$rRow = row($client, TODAY, '随机测试号');
$runner->equals(4, count($previewMinutes), '预览生成 4 条');
$runner->equals($previewMinutes, array_map(static fn (array $s): int => $s['minute'], $rRow['slots']), '保存后与预览一致');
$again = row($client, TODAY, '随机测试号');
$runner->equals(
    array_map(static fn (array $s): int => $s['minute'], $rRow['slots']),
    array_map(static fn (array $s): int => $s['minute'], $again['slots']),
    '刷新后时间不变（不重新随机）'
);

// 次日（24 日）按规则生成后，用"复制昨日"把 24 日的时间复制到空白的 25 日
$client->post('/api/plans/ensure', ['from' => TODAY, 'to' => TOMORROW]);
$sourceRow = row($client, TOMORROW, '随机测试号');
$runner->equals(4, count($sourceRow['slots']), '次日按规则生成 4 条');

$copy = $client->post('/api/plans/preview', [
    'operation' => 'copy_yesterday',
    'date' => DAY_AFTER,
    'accounts' => [['account_id' => $rRow['account_id']]],
]);
$runner->check((bool) $copy['ok'], '复制昨日预览成功');
$applyCopy = $client->post('/api/plans/apply', [
    'request_id' => requestId('copy'),
    'operation' => 'copy_yesterday',
    'date' => DAY_AFTER,
    'items' => [[
        'account_id' => $rRow['account_id'],
        'version' => null,
        'minutes' => $copy['items'][0]['proposed']['minutes'],
        'day_type' => 'normal',
    ]],
]);
$runner->equals(200, $client->lastStatus, '复制昨日保存成功');
$target = row($client, DAY_AFTER, '随机测试号');
$runner->equals(timesOf($sourceRow), timesOf($target), '目标日时间与昨日相同');
$runner->equals(0, (int) $target['done'], '空白目标日的勾选数为零');
$runner->finish();

// ---- 09
$runner->start('09', '设一天休息，另一日留 1 格未勾，跨天查看周表');
buildBase($client);
$aRow = row($client, TOMORROW, '头条 A');
$restPreview = $client->post('/api/plans/preview', [
    'operation' => 'rest',
    'date' => TOMORROW,
    'accounts' => [['account_id' => $aRow['account_id']]],
]);
$runner->check((bool) $restPreview['ok'], '休息预览成功');
$restApply = $client->post('/api/plans/apply', [
    'request_id' => requestId('rest'),
    'operation' => 'rest',
    'date' => TOMORROW,
    'items' => [[
        'account_id' => $aRow['account_id'],
        'version' => (int) $aRow['version'],
        'minutes' => [],
        'day_type' => 'rest',
    ]],
]);
$runner->equals(200, $client->lastStatus, '设为休息成功');
$aRow = row($client, TOMORROW, '头条 A');
$runner->check((bool) $aRow['rest'], '头条 A 在 24 日标记为休息');
$runner->equals(0, count($aRow['slots']), '休息日没有时间格');
$client->post('/api/plans/ensure', ['from' => TOMORROW, 'to' => TOMORROW]);
$aRow = row($client, TOMORROW, '头条 A');
$runner->check((bool) $aRow['rest'], '再次补齐后休息日不被重建');

// 昨天留 1 格未勾
$pastApply = $client->post('/api/plans/apply', [
    'request_id' => requestId('past'),
    'operation' => 'apply',
    'date' => YESTERDAY,
    'items' => [[
        'account_id' => $aRow['account_id'],
        'version' => null,
        'minutes' => [480, 780],
        'day_type' => 'normal',
    ]],
]);
$runner->equals(200, $client->lastStatus, '为昨天补建排期成功');
$pastRow = row($client, YESTERDAY, '头条 A');
toggle($client, slotByTime($pastRow, '08:00'), true, (int) $pastRow['version']);

$week = $client->get('/api/week?start=' . YESTERDAY);
$cell = null;
foreach ($week['accounts'] as $account) {
    if ($account['name'] === '头条 A') {
        foreach ($account['days'] as $day) {
            if ($day['date'] === YESTERDAY) {
                $cell = $day;
            }
        }
    }
}
$runner->check($cell !== null && $cell['overdue'] === true, '周表中漏勾日标记逾期');
$runner->equals('1/2', $cell['done'] . '/' . $cell['total'], '逾期日保留原分数 1/2');
$pastRow = row($client, YESTERDAY, '头条 A');
$runner->check((bool) $pastRow['overdue'], '日清单中该行标记逾期');
$res = toggle($client, slotByTime($pastRow, '13:00'), true, (int) $pastRow['version']);
$runner->equals(200, $client->lastStatus, '逾期格可以补勾');
$runner->finish();

// ---- 10
$runner->start('10', '电脑与手机同时修改同一旧版本；模拟保存超时后重试');
buildBase($client);
$bRow = row($client, TOMORROW, '头条 B');
$slot = slotByTime($bRow, '13:10');
$staleVersion = (int) $bRow['version'];

$first = toggle($client, $slot, true, $staleVersion, requestId('deviceA'));
$runner->equals(200, $client->lastStatus, '设备 A 保存成功');

$second = toggle($client, $slot, false, $staleVersion, requestId('deviceB'));
$runner->equals(409, $client->lastStatus, '设备 B 使用旧版本收到冲突提示');
$runner->check(isset($second['error']['details']['version']), '冲突响应带回最新版本');
$afterConflict = row($client, TOMORROW, '头条 B');
$runner->check((bool) slotByTime($afterConflict, '13:10')['checked'], '旧版本没有覆盖新值');

// 超时重试：同一请求标识重复提交
$retryId = requestId('retry');
$before = row($client, TOMORROW, '头条 B');
$slot2 = slotByTime($before, '20:10');
$v2 = (int) $before['version'];
$one = toggle($client, $slot2, true, $v2, $retryId);
$two = toggle($client, $slot2, true, $v2, $retryId);
$runner->equals(200, $client->lastStatus, '同一请求重试返回成功');
$runner->check(($two['replayed'] ?? false) === true, '重试返回原结果');
$runner->equals($one['version'], $two['version'], '重试不产生新的版本');
$afterRetry = row($client, TOMORROW, '头条 B');
$runner->equals((int) $before['version'] + 1, (int) $afterRetry['version'], '版本只递增一次');
$runner->equals(2, (int) $afterRetry['done'], '勾选数没有重复累加');

$conflict = toggle($client, $slot2, false, (int) $afterRetry['version'], $retryId);
$runner->equals(409, $client->lastStatus, '同一标识携带不同参数被拒绝');
$runner->finish();

// ---- 11
$runner->start('11', '手机窄屏选择未完成筛选，点完最后一格，再撤销（接口部分）');
buildBase($client);
$cRow = row($client, TOMORROW, '公众号 C');
$version = (int) $cRow['version'];
$res = toggle($client, slotByTime($cRow, '09:00'), true, $version);
$version = (int) $res['version'];
$last = toggle($client, slotByTime($cRow, '18:00'), true, $version);
$runner->equals(200, $client->lastStatus, '勾完最后一格成功');
$cRow = row($client, TOMORROW, '公众号 C');
$runner->check((bool) $cRow['row_done'], '账号整行完成（可移出未完成筛选）');
$undo = $client->post('/api/operations/' . $last['operation_id'] . '/undo', ['request_id' => requestId('undo11')]);
$runner->equals(200, $client->lastStatus, '撤销成功');
$cRow = row($client, TOMORROW, '公众号 C');
$runner->check(!$cRow['row_done'], '撤销后重新出现在未完成结果中');
$runner->equals('1/2', $cRow['done'] . '/' . $cRow['total'], '恢复为 1/2');
$runner->finish();

// ---- 12
$runner->start('12', '新增置顶便签，备份后修改数据，再恢复备份');
buildBase($client);
applyExampleChecks($client);
$note = $client->post('/api/notes', ['body' => '12 月 24 日记得检查头条 B 的 13:10']);
$noteId = (int) $note['id'];
$client->patch('/api/notes/' . $noteId, ['pinned' => true, 'version' => (int) $note['version']]);

$backup = $client->get('/api/backup/export');
$runner->equals('paiqiben-backup', $backup['format'] ?? null, '备份带格式标识');
$runner->check(!isset($backup['data']['users']), '备份不含账号密码与会话');
$snapshot = $client->get('/api/day?date=' . TOMORROW);

// 修改数据
$client->post('/api/accounts', [
    'platform_name' => '今日头条',
    'name' => '临时账号',
    'effective_date' => TODAY,
    'config' => ['mode' => 'even', 'count' => 2, 'start' => '09:00', 'end' => '18:00'],
]);
$client->post('/api/notes', ['body' => '备份之后新增的便签']);
$aRow = row($client, TOMORROW, '头条 A');
toggle($client, slotByTime($aRow, '08:00'), false, (int) $aRow['version']);

$previewRestore = $client->post('/api/backup/restore/preview', ['file' => $backup]);
$runner->check((bool) $previewRestore['ok'], '恢复预览校验通过');
$runner->check(isset($previewRestore['overwrite']['accounts']), '预览展示覆盖范围');

$restore = $client->post('/api/backup/restore/apply', [
    'file' => $backup,
    'confirm' => true,
    'request_id' => requestId('restore'),
]);
$runner->equals(200, $client->lastStatus, '恢复成功');
$runner->check(!empty($restore['pre_restore_backup']), '恢复前已自动备份当前数据');

$after = $client->get('/api/day?date=' . TOMORROW);
$runner->equals(
    json_encode($snapshot['groups'], JSON_UNESCAPED_UNICODE),
    json_encode($after['groups'], JSON_UNESCAPED_UNICODE),
    '账号、日期、时间与勾选状态已恢复'
);
$notes = $client->get('/api/notes')['notes'];
$runner->equals(1, count($notes), '便签恢复为 1 条');
$runner->check((bool) $notes[0]['pinned'], '置顶状态已恢复');

$broken = $backup;
$broken['data']['slots'][] = ['id' => 999999, 'plan_id' => 1, 'minute_of_day' => 480, 'checked_at' => null, 'created_at' => '2026-12-23 00:00:00', 'updated_at' => '2026-12-23 00:00:00'];
$brokenPreview = $client->post('/api/backup/restore/preview', ['file' => $broken]);
$runner->check(!($brokenPreview['ok'] ?? true), '错误文件被校验拦截');
$brokenApply = $client->post('/api/backup/restore/apply', [
    'file' => $broken,
    'confirm' => true,
    'request_id' => requestId('restore-bad'),
]);
$runner->equals(422, $client->lastStatus, '错误文件恢复被拒绝');
$afterBad = $client->get('/api/day?date=' . TOMORROW);
$runner->equals(
    json_encode($after['groups'], JSON_UNESCAPED_UNICODE),
    json_encode($afterBad['groups'], JSON_UNESCAPED_UNICODE),
    '错误文件没有破坏现有数据'
);
$runner->finish();

exit($runner->summary());
