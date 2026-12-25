<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;

/**
 * iCal 日历订阅：给一个带令牌的地址，系统日历 / 手机日历订阅它就能看到未来 30 天的排期。
 *
 * 令牌等同凭据：库里只存 SHA-256，明文只在生成时返回一次；
 * 备份导出整表排除（见 BackupService::NEVER_EXPORTED），操作日志里也不出现。
 * 重置令牌会把旧的全部作废，旧订阅随之失效。
 */
final class IcalService
{
    public const DAYS = 30;

    private ?bool $ready = null;

    private ?bool $hasLastUsed = null;

    public function ready(): bool
    {
        if ($this->ready === null) {
            try {
                Db::pdo()->query('SELECT 1 FROM ical_tokens LIMIT 1');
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
            throw ApiException::unprocessable('数据库里还没有 iCal 表：请先在 phpMyAdmin 执行升级 SQL（010_open）');
        }
    }

    private function hasLastUsedColumn(): bool
    {
        if ($this->hasLastUsed === null) {
            try {
                $stmt = Db::pdo()->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
                );
                $stmt->execute(['ical_tokens', 'last_used_at']);
                $this->hasLastUsed = (int) $stmt->fetchColumn() > 0;
            } catch (\PDOException $e) {
                $this->hasLastUsed = false;
            }
        }
        return $this->hasLastUsed;
    }

    // ------------------------------------------------------------ 令牌

    public function status(): array
    {
        if (!$this->ready()) {
            return [
                'ready' => false,
                'active' => false,
                'message' => '还没有执行升级 SQL（010_open），日历订阅不可用',
                'days' => self::DAYS,
            ];
        }

        $columns = $this->hasLastUsedColumn() ? 'id, created_at, last_used_at' : 'id, created_at';
        $row = Db::pdo()->query(
            "SELECT $columns FROM ical_tokens WHERE revoked_at IS NULL ORDER BY id DESC LIMIT 1"
        )->fetch();

        return [
            'ready' => true,
            'active' => $row !== false,
            'created_at' => $row === false ? null : Clock::toBeijing($row['created_at']),
            'last_used_at' => $row === false || !$this->hasLastUsedColumn()
                ? null
                : Clock::toBeijing($row['last_used_at'] ?? null),
            'days' => self::DAYS,
            'note' => '订阅地址只在生成时显示一次；忘了就重新生成一个，旧地址会立刻失效。',
        ];
    }

    /** 重新生成：旧的全部作废。 */
    public function rotate(): array
    {
        $this->requireReady();

        $token = bin2hex(random_bytes(24));
        $hash = hash('sha256', $token);
        $now = Clock::utcNow();
        $userId = Auth::userId();

        Db::tx(function () use ($hash, $now, $userId): void {
            $pdo = Db::pdo();
            $pdo->prepare('UPDATE ical_tokens SET revoked_at = ? WHERE revoked_at IS NULL')->execute([$now]);
            $pdo->prepare(
                'INSERT INTO ical_tokens (user_id, token_hash, revoked_at, created_at) VALUES (?, ?, NULL, ?)'
            )->execute([$userId, $hash, $now]);
        });

        AuditService::log('ical.rotate', 'ical', '', '重新生成日历订阅地址（旧地址已失效）', null, ['days' => self::DAYS]);

        $path = '/ical/' . $token;
        return [
            'token' => $token,
            'path' => $path,
            'url' => $this->absoluteUrl($path, 'https'),
            'webcal_url' => $this->absoluteUrl($path, 'webcal'),
            'created_at' => Clock::toBeijing($now),
            'days' => self::DAYS,
        ];
    }

    public function revoke(): array
    {
        $this->requireReady();
        $stmt = Db::pdo()->prepare('UPDATE ical_tokens SET revoked_at = ? WHERE revoked_at IS NULL');
        $stmt->execute([Clock::utcNow()]);
        AuditService::log('ical.revoke', 'ical', '', '停用日历订阅地址');
        return ['revoked' => true, 'active' => false];
    }

    private function absoluteUrl(string $path, string $scheme): string
    {
        $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
        $host = preg_replace('/[^A-Za-z0-9\.\-:\[\]]/', '', $host) ?? '';
        if ($host === '') {
            $host = 'localhost';
        }
        return $scheme . '://' . $host . $path;
    }

    // ------------------------------------------------------------ 日历内容

    /** 令牌对不上或已作废：抛 404。 */
    public function render(string $token): string
    {
        $this->requireReady();

        if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
            throw ApiException::notFound('订阅地址无效或已失效');
        }
        $stmt = Db::pdo()->prepare('SELECT id FROM ical_tokens WHERE token_hash = ? AND revoked_at IS NULL LIMIT 1');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('订阅地址无效或已失效');
        }

        if ($this->hasLastUsedColumn()) {
            try {
                Db::pdo()->prepare('UPDATE ical_tokens SET last_used_at = ? WHERE id = ?')
                    ->execute([Clock::utcNow(), (int) $row['id']]);
            } catch (\PDOException $e) {
                // 记不上就算了，不影响订阅
            }
        }

        $today = Clock::today();
        $to = Clock::addDays($today, self::DAYS - 1);

        $events = Db::pdo()->prepare(
            "SELECT s.id AS slot_id, s.minute_of_day, s.checked_at,
                    dp.plan_date, dp.version, dp.updated_at AS plan_updated_at,
                    a.name AS account_name, p.name AS platform_name,
                    sc.title AS content_title, sc.body AS content_body
             FROM slots s
             JOIN day_plans dp ON dp.id = s.plan_id
             JOIN accounts a ON a.id = dp.account_id
             JOIN platforms p ON p.id = a.platform_id
             LEFT JOIN slot_contents sc ON sc.slot_id = s.id
             WHERE dp.plan_date >= ? AND dp.plan_date <= ?
               AND dp.day_type = 'normal' AND a.status <> 'archived'
             ORDER BY dp.plan_date ASC, s.minute_of_day ASC, a.sort_no ASC, a.id ASC"
        );
        $events->execute([$today, $to]);

        $utc = new \DateTimeZone('UTC');
        $stamp = (new \DateTimeImmutable('now', $utc))->format('Ymd\THis\Z');

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Paiqiben//Schedule//CN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:排期本',
            'X-WR-TIMEZONE:Asia/Shanghai',
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'X-PUBLISHED-TTL:PT1H',
        ];

        foreach ($events->fetchAll() as $row) {
            $date = (string) $row['plan_date'];
            $minute = (int) $row['minute_of_day'];
            $local = new \DateTimeImmutable($date . ' ' . Clock::minuteToTime($minute), Clock::tz());
            $start = $local->setTimezone($utc)->format('Ymd\THis\Z');
            $end = $local->modify('+15 minutes')->setTimezone($utc)->format('Ymd\THis\Z');

            $planUpdated = (string) $row['plan_updated_at'];
            $lastModified = $planUpdated === ''
                ? $stamp
                : (new \DateTimeImmutable($planUpdated, $utc))->format('Ymd\THis\Z');

            $title = trim((string) ($row['content_title'] ?? ''));
            $summary = (string) $row['account_name'] . ' ' . Clock::minuteToTime($minute);
            if ($title !== '') {
                $summary .= ' · ' . $title;
            }
            if ($row['checked_at'] !== null) {
                $summary = '[已发] ' . $summary;
            }

            $description = (string) $row['platform_name'] . ' · 排期本';
            $body = trim((string) ($row['content_body'] ?? ''));
            if ($body !== '') {
                $description .= "\n" . mb_substr($body, 0, 500);
            }

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:slot-' . (int) $row['slot_id'] . '@paiqiben';
            $lines[] = 'DTSTAMP:' . $stamp;
            $lines[] = 'DTSTART:' . $start;
            $lines[] = 'DTEND:' . $end;
            $lines[] = 'SUMMARY:' . $this->escape($summary);
            $lines[] = 'DESCRIPTION:' . $this->escape($description);
            // 排期改一次版本号加一：日历客户端靠它判断「这条要更新」
            $lines[] = 'SEQUENCE:' . (int) $row['version'];
            $lines[] = 'LAST-MODIFIED:' . $lastModified;
            $lines[] = 'STATUS:CONFIRMED';
            $lines[] = 'TRANSP:TRANSPARENT';
            $lines[] = 'X-PAIQIBEN-SLOT-ID:' . (int) $row['slot_id'];
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        $out = '';
        foreach ($lines as $line) {
            $out .= $this->fold($line) . "\r\n";
        }
        return $out;
    }

    /** RFC 5545 转义：反斜杠、分号、逗号、换行。顺序不能乱——先把反斜杠翻倍，再换行。 */
    private function escape(string $text): string
    {
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace(["\r\n", "\r", "\n"], '\\n', $text);
        $text = str_replace([';', ','], ['\\;', '\\,'], $text);
        return $text;
    }

    /** 超过 75 字节的行要折行：续行以一个空格开头。 */
    private function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $chunk = '';
        $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $char) {
            if (strlen($chunk) + strlen($char) > 73) {
                $out .= $chunk . "\r\n ";
                $chunk = '';
            }
            $chunk .= $char;
        }
        return $out . $chunk;
    }
}
