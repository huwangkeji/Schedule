<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 接口层权限。
 *
 * 管理员：全部接口。
 * 普通成员：只能看排期、勾选排期、写便签、写记忆备注，以及和登录相关的接口；
 * 其余（账号管理、规则、备份、AI 通道、开放接口、报表……）一律 403。
 *
 * 这里是接口层的硬拦截：前端隐藏只是顺手，绕开前端直接调接口同样会被拒。
 */
final class Acl
{
    /** 成员可以用的接口（方法 + 路径）。不在表里的一律拒绝。 */
    private const MEMBER_ALLOW = [
        // 登录与个人设置
        '#^(GET|POST|DELETE) /api/session$#',
        '#^POST /api/session/(heartbeat|beacon-logout)$#',
        '#^PATCH /api/(password|preferences)$#',
        // 微信扫码登录与绑定（自己绑自己）
        '#^GET /api/wechat/(qr|binding)$#',
        '#^POST /api/wechat/bind$#',
        '#^DELETE /api/wechat/binding$#',
        // 看排期、勾选、整行完成、发布助手
        '#^GET /api/(day|week)$#',
        // 按规则把当天的排期补齐（只生成、不改已有排期）：成员打开页面时如果计划任务还没跑，需要它
        '#^POST /api/plans/ensure$#',
        '#^PATCH /api/slots/\d+$#',
        '#^POST /api/plans/\d+/complete$#',
        '#^POST /api/slots/\d+/publish$#',
        // 便签
        '#^GET /api/notes$#',
        '#^POST /api/notes$#',
        '#^POST /api/notes/batch$#',
        '#^PATCH /api/notes/\d+$#',
        '#^DELETE /api/notes/\d+$#',
        // 记忆：看得到、可以写备注；AI 分析要管理员
        '#^GET /api/memories$#',
        '#^PATCH /api/memories/\d+$#',
        // 页面上的到点提醒
        '#^GET /api/notifications/pending$#',
        '#^POST /api/notifications/ack$#',
        // 主动告警：看得到、可以标已读；立即扫描要管理员
        '#^GET /api/alerts$#',
        '#^POST /api/alerts/ack$#',
        // 只读：当天例外、今日 AI 提醒
        '#^GET /api/calendar$#',
        '#^GET /api/ai/reminder$#',
    ];

    public static function assert(string $method, string $path): void
    {
        $user = Auth::currentUser();
        if ($user === null) {
            return; // 未登录由 requireUser 处理
        }
        if (($user['role'] ?? 'admin') === 'admin') {
            return;
        }
        $key = strtoupper($method) . ' ' . $path;
        foreach (self::MEMBER_ALLOW as $pattern) {
            if (preg_match($pattern, $key) === 1) {
                return;
            }
        }
        throw ApiException::forbidden('普通成员只能勾选排期、写便签和记忆备注，这一项需要管理员权限');
    }

    /** 成员是否被允许（给前端渲染用；真正的拦截在 assert）。 */
    public static function allows(string $method, string $path): bool
    {
        $user = Auth::currentUser();
        if ($user === null || ($user['role'] ?? 'admin') === 'admin') {
            return true;
        }
        $key = strtoupper($method) . ' ' . $path;
        foreach (self::MEMBER_ALLOW as $pattern) {
            if (preg_match($pattern, $key) === 1) {
                return true;
            }
        }
        return false;
    }
}
