<?php
declare(strict_types=1);

/**
 * 排期本 · 前端控制器
 * 站点根目录指向本目录（public），所有 /api 请求由这里分发。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\AccountController;
use App\Controllers\AiController;
use App\Controllers\AlertController;
use App\Controllers\BackupController;
use App\Controllers\CalendarController;
use App\Controllers\ContentController;
use App\Controllers\DashboardController;
use App\Controllers\HolidayController;
use App\Controllers\IcalController;
use App\Controllers\MemoryController;
use App\Controllers\NoteController;
use App\Controllers\NotificationController;
use App\Controllers\OpenApiController;
use App\Controllers\OpenController;
use App\Controllers\PlanController;
use App\Controllers\PublishController;
use App\Controllers\ReportController;
use App\Controllers\RuleBatchController;
use App\Controllers\SessionController;
use App\Controllers\TagController;
use App\Controllers\UserController;
use App\Controllers\WechatController;
use App\Core\Acl;
use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Core\RawResponse;
use App\Core\Request;
use App\Core\Router;
use App\Services\OpenApiService;

// PHP 内置服务器：静态文件直接返回
if (PHP_SAPI === 'cli-server') {
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($uri !== '/' && is_file(__DIR__ . $uri)) {
        return false;
    }
}

$request = Request::fromGlobals();
$path = $request->path;
$method = $request->method === 'HEAD' ? 'GET' : $request->method;

// ---- iCal 订阅：凭令牌访问，不起会话、不写 Cookie（手机日历来拉的时候没有登录态） ----
if (preg_match('#^/ical/([A-Za-z0-9]+)$#', $path, $icalMatch) === 1) {
    try {
        if ($method !== 'GET') {
            throw new ApiException(405, 'method_not_allowed', '日历订阅只支持 GET');
        }
        (new IcalController())->feed($request, ['token' => $icalMatch[1]])->send();
    } catch (ApiException $e) {
        header('Content-Type: application/json; charset=utf-8');
        respond($e->status, ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
    } catch (Throwable $e) {
        header('Content-Type: application/json; charset=utf-8');
        respond(500, ['error' => ['code' => 'server_error', 'message' => '服务器内部错误，请稍后再试']]);
    }
}

// ---- 微信扫码登录回调：微信把用户跳回这里，换完身份直接跳回首页（不走 JSON）----
if ($path === '/api/wechat/callback') {
    try {
        if ($method !== 'GET') {
            throw new ApiException(405, 'method_not_allowed', '微信回调只支持 GET');
        }
        Auth::startSession();
        (new WechatController())->callback($request);
    } catch (Throwable $e) {
        // 回调出错也不能把人丢在空白页：带着原因跳回登录页
        $message = $e instanceof ApiException ? $e->getMessage() : '微信登录失败，请稍后再试';
        WechatController::bounce($message);
    }
    exit;
}

// ---- 开放接口 v1：API Key 鉴权，不走会话、CSRF 和成员权限 ----
if (str_starts_with($path, '/api/v1/')) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    try {
        $apiKey = (new OpenApiService())->authenticate($request);
        // 没有会话也要有操作人：幂等键按人隔离、操作日志能落到这个 Key 上
        Auth::setExternalActor($apiKey['user_id'], 'api:' . mb_substr($apiKey['name'], 0, 56), 'admin');

        $open = new OpenApiController();
        if ($method === 'GET' && $path === '/api/v1/day') {
            $result = $open->day($request);
        } elseif ($method === 'GET' && $path === '/api/v1/week') {
            $result = $open->week($request);
        } elseif ($method === 'PATCH' && preg_match('#^/api/v1/slots/(\d+)$#', $path, $v1Match) === 1) {
            $result = $open->toggleSlot($request, ['id' => $v1Match[1]]);
        } else {
            throw ApiException::notFound('开放接口没有这个路径');
        }
        respond(200, is_array($result) ? $result : ['ok' => true]);
    } catch (ApiException $e) {
        respond($e->status, ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]]);
    } catch (Throwable $e) {
        $logDir = (string) Config::get('log_dir', APP_ROOT . '/storage/logs');
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0750, true);
        }
        @file_put_contents(
            $logDir . '/app.log',
            sprintf("[%s] %s: %s in %s:%d\n%s\n", Clock::utcNow(), get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()),
            FILE_APPEND
        );
        respond(500, ['error' => ['code' => 'server_error', 'message' => '服务器内部错误，请稍后再试']]);
    }
}

if (!str_starts_with($path, '/api')) {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    readfile(__DIR__ . '/index.html');
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

/** 输出 JSON 响应并结束。 */
function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    Auth::startSession();

    $session = new SessionController();
    $plans = new PlanController();
    $accounts = new AccountController();
    $notes = new NoteController();
    $backup = new BackupController();

    $router = new Router();
    $router->get('/api/session', static fn (Request $r, array $a) => $session->state($r));
    $router->post('/api/session', static fn (Request $r, array $a) => $session->login($r));
    $router->delete('/api/session', static fn (Request $r, array $a) => $session->logout());
    $router->post('/api/session/heartbeat', static fn (Request $r, array $a) => $session->heartbeat());
    $router->post('/api/session/beacon-logout', static fn (Request $r, array $a) => $session->beaconLogout($r));
    $router->patch('/api/password', static fn (Request $r, array $a) => $session->changePassword($r));
    $router->patch('/api/preferences', static fn (Request $r, array $a) => $session->savePreferences($r));

    // ---- 微信扫码登录：取码地址、绑定、解绑（回调在文件开头单独分流）----
    $wechat = new WechatController();
    $router->get('/api/wechat/qr', static fn (Request $r, array $a) => $wechat->qr($r));
    $router->post('/api/wechat/bind', static fn (Request $r, array $a) => $wechat->bind($r));
    $router->get('/api/wechat/binding', static fn (Request $r, array $a) => $wechat->status());
    $router->delete('/api/wechat/binding', static fn (Request $r, array $a) => $wechat->unbind());

    $router->get('/api/day', static fn (Request $r, array $a) => $plans->day($r));
    $router->get('/api/week', static fn (Request $r, array $a) => $plans->week($r));
    $router->post('/api/plans/ensure', static fn (Request $r, array $a) => $plans->ensure($r));
    $router->post('/api/plans/preview', static fn (Request $r, array $a) => $plans->preview($r));
    $router->post('/api/plans/apply', static fn (Request $r, array $a) => $plans->apply($r));
    $router->post('/api/plans/{id}/complete', static fn (Request $r, array $a) => $plans->complete($r, $a));
    $router->patch('/api/slots/{id}', static fn (Request $r, array $a) => $plans->toggleSlot($r, $a));
    $router->post('/api/operations/{id}/undo', static fn (Request $r, array $a) => $plans->undo($r, $a));

    $router->get('/api/accounts', static fn (Request $r, array $a) => $accounts->listAccounts());
    $router->post('/api/accounts', static fn (Request $r, array $a) => $accounts->createAccount($r));
    $router->patch('/api/accounts/{id}', static fn (Request $r, array $a) => $accounts->updateAccount($r, $a));
    $router->post('/api/accounts/reorder', static fn (Request $r, array $a) => $accounts->reorder($r));
    $router->delete('/api/accounts/{id}', static fn (Request $r, array $a) => $accounts->deleteAccount($r, $a));
    $router->post('/api/accounts/{id}/replan', static fn (Request $r, array $a) => $accounts->replan($r, $a));
$router->post('/api/accounts/{id}/pause', static fn (Request $r, array $a) => $accounts->pauseAccount($r, $a));
    $router->post('/api/accounts/{id}/resume', static fn (Request $r, array $a) => $accounts->resumeAccount($r, $a));
    $router->post('/api/accounts/{id}/archive', static fn (Request $r, array $a) => $accounts->archiveAccount($r, $a));

    $router->get('/api/platforms', static fn (Request $r, array $a) => $accounts->listPlatforms());
    $router->post('/api/platforms', static fn (Request $r, array $a) => $accounts->createPlatform($r));
    $router->patch('/api/platforms/{id}', static fn (Request $r, array $a) => $accounts->updatePlatform($r, $a));
    $router->delete('/api/platforms/{id}', static fn (Request $r, array $a) => $accounts->deletePlatform($r, $a));

    $router->get('/api/rules', static fn (Request $r, array $a) => $accounts->listRules($r));
    $router->post('/api/rules', static fn (Request $r, array $a) => $accounts->createRule($r));
    $router->patch('/api/rules/{id}', static fn (Request $r, array $a) => $accounts->updateRule($r, $a));

    // ---- 规则模板、复制规则、批量修改（先预览、确认后才写入） ----
    $router->get('/api/rule-templates', static fn (Request $r, array $a) => (new RuleBatchController())->templates());
    $router->post('/api/rule-templates', static fn (Request $r, array $a) => (new RuleBatchController())->saveTemplate($r));
    $router->delete('/api/rule-templates/{id}', static fn (Request $r, array $a) => (new RuleBatchController())->deleteTemplate($r, $a));
    $router->post('/api/rules/copy/preview', static fn (Request $r, array $a) => (new RuleBatchController())->copyPreview($r));
    $router->post('/api/rules/copy/apply', static fn (Request $r, array $a) => (new RuleBatchController())->copyApply($r));
    $router->post('/api/rules/batch/preview', static fn (Request $r, array $a) => (new RuleBatchController())->batchPreview($r));
    $router->post('/api/rules/batch/apply', static fn (Request $r, array $a) => (new RuleBatchController())->batchApply($r));

    // ---- 特殊日历：节假日停更 / 大促加更 / 自定义当天 ----
    $router->get('/api/calendar', static fn (Request $r, array $a) => (new CalendarController())->list($r));
    $router->post('/api/calendar', static fn (Request $r, array $a) => (new CalendarController())->save($r));
    $router->delete('/api/calendar/{id}', static fn (Request $r, array $a) => (new CalendarController())->remove($r, $a));

    // ---- 日期算法：法定节假日库 + 四个开关（AI 获取直接写进特殊日历）----
    $router->get('/api/holidays', static fn (Request $r, array $a) => (new HolidayController())->state($r));
    $router->patch('/api/holidays/settings', static fn (Request $r, array $a) => (new HolidayController())->saveSettings($r));
    $router->post('/api/holidays', static fn (Request $r, array $a) => (new HolidayController())->add($r));
    $router->post('/api/holidays/ai', static fn (Request $r, array $a) => (new HolidayController())->fetch($r));
    $router->delete('/api/holidays/{id}', static fn (Request $r, array $a) => (new HolidayController())->remove($r, $a));

    // ---- 排期格内容槽 + 内容库（内容与勾选解耦，不碰排期版本号） ----
    $router->patch('/api/slots/{id}/content', static fn (Request $r, array $a) => (new ContentController())->slotContent($r, $a));
    $router->delete('/api/slots/{id}/content', static fn (Request $r, array $a) => (new ContentController())->clearSlot($r, $a));
    $router->post('/api/slots/{id}/content/reuse', static fn (Request $r, array $a) => (new ContentController())->reuseSlot($r, $a));
    $router->get('/api/contents', static fn (Request $r, array $a) => (new ContentController())->listLibrary($r));
    $router->post('/api/contents', static fn (Request $r, array $a) => (new ContentController())->createLibrary($r));
    $router->post('/api/contents/batch', static fn (Request $r, array $a) => (new ContentController())->batch($r));
    $router->patch('/api/contents/{id}', static fn (Request $r, array $a) => (new ContentController())->updateLibrary($r, $a));
    $router->delete('/api/contents/{id}', static fn (Request $r, array $a) => (new ContentController())->deleteLibrary($r, $a));

    // ---- 内容库批量导入：模板下载 + 导入（Excel / Markdown / JSON / CSV）----
    $router->get('/api/contents/import/template', static fn (Request $r, array $a) => (new ContentController())->importTemplate($r));
    $router->post('/api/contents/import', static fn (Request $r, array $a) => (new ContentController())->import($r));

    // ---- 内容库：已发标记 + AI 分析（排队在后台一次一条，结果跟着内容存）----
    $router->get('/api/contents/analysis/queue', static fn (Request $r, array $a) => (new ContentController())->analysisQueue($r));
    $router->post('/api/contents/analysis/pump', static fn (Request $r, array $a) => (new ContentController())->pumpAnalysis($r));
    $router->post('/api/contents/{id}/published', static fn (Request $r, array $a) => (new ContentController())->setPublished($r, $a));
    $router->post('/api/contents/{id}/analysis', static fn (Request $r, array $a) => (new ContentController())->requestAnalysis($r, $a));
    $router->get('/api/contents/{id}/analysis', static fn (Request $r, array $a) => (new ContentController())->showAnalysis($r, $a));

    $router->get('/api/notes', static fn (Request $r, array $a) => $notes->list());
    $router->post('/api/notes', static fn (Request $r, array $a) => $notes->create($r));
    $router->post('/api/notes/batch', static fn (Request $r, array $a) => $notes->batch($r));
    $router->patch('/api/notes/{id}', static fn (Request $r, array $a) => $notes->update($r, $a));
    $router->delete('/api/notes/{id}', static fn (Request $r, array $a) => $notes->delete($r, $a));

    // ---- AI：模型通道、Token 消耗、每日提醒、周报复盘、排期建议 ----
    $router->get('/api/ai/channels', static fn (Request $r, array $a) => (new AiController())->listChannels());
    $router->post('/api/ai/channels', static fn (Request $r, array $a) => (new AiController())->createChannel($r));
    $router->post('/api/ai/channels/test', static fn (Request $r, array $a) => (new AiController())->testChannel($r));
    $router->post('/api/ai/channels/models', static fn (Request $r, array $a) => (new AiController())->channelModels($r));
    $router->post('/api/ai/channels/{id}/default', static fn (Request $r, array $a) => (new AiController())->setDefault($r, $a));
    $router->patch('/api/ai/channels/{id}', static fn (Request $r, array $a) => (new AiController())->updateChannel($r, $a));
    $router->delete('/api/ai/channels/{id}', static fn (Request $r, array $a) => (new AiController())->deleteChannel($r, $a));
    $router->get('/api/ai/usage', static fn (Request $r, array $a) => (new AiController())->usage());
    $router->get('/api/ai/reminder', static fn (Request $r, array $a) => (new AiController())->reminder($r));
    $router->get('/api/ai/weekly', static fn (Request $r, array $a) => (new AiController())->weekly($r));
    $router->post('/api/ai/advices/apply', static fn (Request $r, array $a) => (new AiController())->applyAdvice($r));

    // ---- 到点推送提醒：设置、渠道、推送记录、页面取提醒 ----
    $router->get('/api/notifications/settings', static fn (Request $r, array $a) => (new NotificationController())->showSettings($r));
    $router->patch('/api/notifications/settings', static fn (Request $r, array $a) => (new NotificationController())->saveSettings($r));
    $router->get('/api/notifications/channels', static fn (Request $r, array $a) => (new NotificationController())->listChannels($r));
    $router->post('/api/notifications/channels', static fn (Request $r, array $a) => (new NotificationController())->createChannel($r));
    $router->post('/api/notifications/channels/test', static fn (Request $r, array $a) => (new NotificationController())->testChannel($r));
    $router->patch('/api/notifications/channels/{id}', static fn (Request $r, array $a) => (new NotificationController())->updateChannel($r, $a));
    $router->delete('/api/notifications/channels/{id}', static fn (Request $r, array $a) => (new NotificationController())->deleteChannel($r, $a));
    $router->get('/api/notifications/logs', static fn (Request $r, array $a) => (new NotificationController())->logs($r));
    $router->get('/api/notifications/pending', static fn (Request $r, array $a) => (new NotificationController())->pending($r));
    $router->post('/api/notifications/ack', static fn (Request $r, array $a) => (new NotificationController())->ack($r));

    // ---- 账号记忆 ----
    $router->get('/api/memories', static fn (Request $r, array $a) => (new MemoryController())->list());
    $router->post('/api/memories/auto-analyze', static fn (Request $r, array $a) => (new MemoryController())->autoAnalyze($r));
    $router->patch('/api/memories/{account_id}', static fn (Request $r, array $a) => (new MemoryController())->update($r, $a));
    $router->post('/api/memories/{account_id}/analyze', static fn (Request $r, array $a) => (new MemoryController())->analyze($r, $a));

    // ---- 多用户与操作日志（仅管理员） ----
    $router->get('/api/users', static fn (Request $r, array $a) => (new UserController())->list());
    $router->post('/api/users', static fn (Request $r, array $a) => (new UserController())->create($r));
    $router->patch('/api/users/{id}', static fn (Request $r, array $a) => (new UserController())->update($r, $a));
    $router->get('/api/audit-logs', static fn (Request $r, array $a) => (new UserController())->logs($r));

    // ---- 账号标签（分组） ----
    $router->get('/api/tags', static fn (Request $r, array $a) => (new TagController())->list());
    $router->post('/api/tags', static fn (Request $r, array $a) => (new TagController())->create($r));
    $router->post('/api/tags/merge', static fn (Request $r, array $a) => (new TagController())->merge($r));
    $router->patch('/api/tags/{id}', static fn (Request $r, array $a) => (new TagController())->update($r, $a));
    $router->delete('/api/tags/{id}', static fn (Request $r, array $a) => (new TagController())->remove($r, $a));
    $router->patch('/api/accounts/{id}/tags', static fn (Request $r, array $a) => (new TagController())->setAccountTags($r, $a));

    // ---- 数据看板与目标 ----
    $router->get('/api/dashboard', static fn (Request $r, array $a) => (new DashboardController())->overview($r));
    $router->get('/api/goals', static fn (Request $r, array $a) => (new DashboardController())->list($r));
    $router->post('/api/goals', static fn (Request $r, array $a) => (new DashboardController())->save($r));
    $router->delete('/api/goals/{id}', static fn (Request $r, array $a) => (new DashboardController())->remove($r, $a));

    // ---- 报表导出（Excel / CSV）----
    $router->get('/api/reports/preview', static fn (Request $r, array $a) => (new ReportController())->preview($r));
    $router->get('/api/reports/export', static fn (Request $r, array $a) => (new ReportController())->export($r));

    // ---- 主动告警 ----
    $router->get('/api/alerts', static fn (Request $r, array $a) => (new AlertController())->list($r));
    $router->post('/api/alerts/scan', static fn (Request $r, array $a) => (new AlertController())->scan());
    $router->post('/api/alerts/ack', static fn (Request $r, array $a) => (new AlertController())->ack($r));

    // ---- iCal 日历订阅（管理端；真正给日历看的 /ical/{token} 在文件开头单独分流）----
    $router->get('/api/ical', static fn (Request $r, array $a) => (new IcalController())->status());
    $router->post('/api/ical/rotate', static fn (Request $r, array $a) => (new IcalController())->rotate());
    $router->delete('/api/ical', static fn (Request $r, array $a) => (new IcalController())->revoke());

    // ---- 发布助手：只记录「已跳转」，不替你去平台发东西 ----
    $router->post('/api/slots/{id}/publish', static fn (Request $r, array $a) => (new PublishController())->open($r, $a));

    // ---- 开放接口与 Webhook（仅管理员）----
    $router->get('/api/open/keys', static fn (Request $r, array $a) => (new OpenController())->listKeys());
    $router->post('/api/open/keys', static fn (Request $r, array $a) => (new OpenController())->createKey($r));
    $router->delete('/api/open/keys/{id}', static fn (Request $r, array $a) => (new OpenController())->revokeKey($r, $a));
    $router->get('/api/open/webhooks', static fn (Request $r, array $a) => (new OpenController())->listHooks());
    $router->post('/api/open/webhooks', static fn (Request $r, array $a) => (new OpenController())->createHook($r));
    $router->post('/api/open/webhooks/retry', static fn (Request $r, array $a) => (new OpenController())->retry());
    $router->patch('/api/open/webhooks/{id}', static fn (Request $r, array $a) => (new OpenController())->updateHook($r, $a));
    $router->delete('/api/open/webhooks/{id}', static fn (Request $r, array $a) => (new OpenController())->deleteHook($r, $a));
    $router->post('/api/open/webhooks/{id}/test', static fn (Request $r, array $a) => (new OpenController())->testHook($r, $a));
    $router->get('/api/open/deliveries', static fn (Request $r, array $a) => (new OpenController())->deliveries($r));

    $router->get('/api/backup/export', static fn (Request $r, array $a) => $backup->export());
    $router->post('/api/backup/restore/preview', static fn (Request $r, array $a) => $backup->previewRestore($r));
    $router->post('/api/backup/restore/apply', static fn (Request $r, array $a) => $backup->applyRestore($r));

    [$handler, $args] = $router->match($method, $path);

    $publicRoutes = [
        'GET /api/session',
        'POST /api/session',
        'POST /api/session/beacon-logout',
        'GET /api/wechat/qr',
        'POST /api/wechat/bind',
    ];
    if (!in_array($method . ' ' . $path, $publicRoutes, true)) {
        Auth::requireUser();
        // 权限在接口层硬拦截：普通成员绕开前端直接调管理接口同样是 403
        Acl::assert($method, $path);
        if (in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)) {
            Auth::verifyCsrf($request);
        }
    }

    $result = $handler($request, $args);
    // 报表下载之类的直出响应：自己发头和正文，然后结束
    if ($result instanceof RawResponse) {
        $result->send();
    }
    respond(200, is_array($result) ? $result : ['ok' => true]);
} catch (ApiException $e) {
    respond($e->status, [
        'error' => [
            'code' => $e->errorCode,
            'message' => $e->getMessage(),
            'details' => $e->details,
        ],
    ]);
} catch (Throwable $e) {
    $logDir = (string) Config::get('log_dir', APP_ROOT . '/storage/logs');
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0750, true);
    }
    $line = sprintf(
        "[%s] %s: %s in %s:%d\n%s\n",
        Clock::utcNow(),
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString()
    );
    @file_put_contents($logDir . '/app.log', $line, FILE_APPEND);
    respond(500, [
        'error' => [
            'code' => 'server_error',
            'message' => '服务器内部错误，请稍后再试',
        ],
    ]);
}
