<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Support\TimeGen;

/**
 * 规则批量与模板。
 *
 * - 模板：把常用的规则组合存下来，新增账号或复制规则时直接套用；
 * - 复制：把一个账号的当前规则套到其他账号上；
 * - 批量修改：给一批账号统一改条数、时间段、错峰开关。
 *
 * 写操作一律分两步：先 preview（只算不写），用户确认后再 apply。
 * 某个账号失败不影响其他账号，失败清单放在 failed[] 里。
 */
final class RuleBatchService
{
    private RuleService $rules;
    private PlanService $plans;

    public function __construct()
    {
        $this->rules = new RuleService();
        $this->plans = new PlanService();
    }

    private function maxCount(): int
    {
        return (int) Config::get('max_daily_count', 100);
    }

    // ------------------------------------------------------------------
    // 模板
    // ------------------------------------------------------------------

    public function listTemplates(): array
    {
        $out = [];
        try {
            $stmt = Db::pdo()->query('SELECT id, name, config_json, note, created_at, updated_at FROM rule_templates ORDER BY id ASC');
            foreach ($stmt->fetchAll() as $row) {
                $out[] = $this->presentTemplate($row);
            }
        } catch (\PDOException $e) {
            // 没跑 006 迁移：当作没有模板
            return [];
        }
        return $out;
    }

    private function presentTemplate(array $row): array
    {
        $config = Repo::decodeJson($row['config_json'] ?? null);
        $config = is_array($config) ? $config : [];
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'note' => (string) ($row['note'] ?? ''),
            'config' => $config,
            'summary' => TimeGen::describe($config),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /** 保存模板：同名覆盖，方便「改一改再存」。 */
    public function saveTemplate(array $payload): array
    {
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ApiException::unprocessable('请填写模板名称');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('模板名称不能超过 64 个字');
        }
        $note = trim((string) ($payload['note'] ?? ''));
        if (mb_strlen($note) > 255) {
            throw ApiException::unprocessable('模板备注不能超过 255 个字');
        }
        $raw = $payload['config'] ?? null;
        if (!is_array($raw)) {
            throw ApiException::unprocessable('缺少规则配置');
        }
        $config = TimeGen::normalizeConfig($raw, $this->maxCount());

        $pdo = Db::pdo();
        $now = Clock::utcNow();
        $id = Db::tx(function () use ($pdo, $name, $note, $config, $now): int {
            $stmt = $pdo->prepare('SELECT id FROM rule_templates WHERE name = ? FOR UPDATE');
            $stmt->execute([$name]);
            $existing = $stmt->fetch();
            if ($existing !== false) {
                $pdo->prepare('UPDATE rule_templates SET config_json = ?, note = ?, updated_at = ? WHERE id = ?')
                    ->execute([Repo::encodeJson($config), $note, $now, (int) $existing['id']]);
                return (int) $existing['id'];
            }
            $pdo->prepare(
                'INSERT INTO rule_templates (name, config_json, note, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
            )->execute([$name, Repo::encodeJson($config), $note, $now, $now]);
            return (int) $pdo->lastInsertId();
        });

        $stmt = $pdo->prepare('SELECT * FROM rule_templates WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('模板不存在');
        }
        $tpl = $this->presentTemplate($row);
        AuditService::log('rule_template.save', 'rule_template', (string) $id, '保存规则模板「' . $name . '」', null, [
            'name' => $name,
            'note' => $note,
            'summary' => $tpl['summary'] ?? null,
        ]);
        return $tpl;
    }

    public function deleteTemplate(int $id): array
    {
        if ($id <= 0) {
            throw ApiException::unprocessable('模板编号不正确');
        }
        $pdo = Db::pdo();
        $before = $pdo->prepare('SELECT * FROM rule_templates WHERE id = ?');
        $before->execute([$id]);
        $row = $before->fetch();
        if ($row === false) {
            throw ApiException::notFound('模板不存在');
        }
        $pdo->prepare('DELETE FROM rule_templates WHERE id = ?')->execute([$id]);
        AuditService::log('rule_template.delete', 'rule_template', (string) $id, '删除规则模板「' . $row['name'] . '」', [
            'name' => (string) $row['name'],
            'note' => $row['note'] ?? null,
        ], null);
        return ['deleted' => true, 'id' => $id];
    }

    // ------------------------------------------------------------------
    // 复制规则
    // ------------------------------------------------------------------

    /** @return int[] 去重后的账号 ID 列表 */
    private function accountIds($raw): array
    {
        if (!is_array($raw) || $raw === []) {
            throw ApiException::unprocessable('请选择至少一个账号');
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_numeric($id) || (int) $id <= 0) {
                throw ApiException::unprocessable('账号编号不正确');
            }
            $ids[(int) $id] = true;
        }
        $ids = array_keys($ids);
        if (count($ids) > 200) {
            throw ApiException::unprocessable('一次最多操作 200 个账号');
        }
        return $ids;
    }

    private function effectiveDate($raw): string
    {
        $date = is_string($raw) && $raw !== '' ? $raw : Clock::addDays(Clock::today(), 1);
        if (!Clock::isValidDate($date)) {
            throw ApiException::unprocessable('生效日期格式不正确');
        }
        if ($date < Clock::today()) {
            throw ApiException::unprocessable('生效日期不能早于今天');
        }
        return $date;
    }

    public function copyPreview(array $payload): array
    {
        $sourceId = (int) ($payload['source_account_id'] ?? 0);
        if ($sourceId <= 0) {
            throw ApiException::unprocessable('请选择要复制的账号');
        }
        $source = Repo::requireAccount($sourceId);
        $effectiveDate = $this->effectiveDate($payload['effective_date'] ?? null);
        // 取「生效日那天真正生效」的规则：已经排了未来版本时，不能拿今天的旧规则顶替
        $rule = $this->rules->currentRule($sourceId, $effectiveDate);
        if ($rule === null) {
            throw ApiException::unprocessable('源账号在 ' . $effectiveDate . ' 没有生效中的规则');
        }
        $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];

        $targets = $this->accountIds($payload['target_ids'] ?? []);
        $items = [];
        foreach ($targets as $id) {
            if ($id === $sourceId) {
                continue;
            }
            $items[] = $this->previewItem($id, $config, 'copy', $effectiveDate);
        }
        if ($items === []) {
            throw ApiException::unprocessable('请选择至少一个目标账号（不能只选源账号自己）');
        }

        return [
            'operation' => 'copy',
            'source' => [
                'account_id' => $sourceId,
                'account_name' => (string) $source['name'],
                'summary' => TimeGen::describe($config),
            ],
            'effective_date' => $effectiveDate,
            'ok' => $this->allOk($items),
            'items' => $items,
        ];
    }

    public function copyApply(array $payload): array
    {
        $preview = $this->copyPreview($payload);
        $rule = $this->rules->currentRule((int) $preview['source']['account_id'], (string) $preview['effective_date']);
        $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];
        $items = [];
        foreach ($preview['items'] as $item) {
            if (empty($item['ok'])) {
                continue;
            }
            $items[] = ['account_id' => $item['account_id'], 'account_name' => $item['account_name'], 'config' => $config];
        }
        $result = $this->writeRules($items, (string) $preview['effective_date']);
        $result['operation'] = 'copy';
        $result['source'] = $preview['source'];
        AuditService::log(
            'rule.copy',
            'account',
            (string) $preview['source']['account_id'],
            '把「' . $preview['source']['account_name'] . '」的规则复制给 ' . count($result['applied']) . ' 个账号'
                . ($result['failed'] !== [] ? '，' . count($result['failed']) . ' 个失败' : ''),
            null,
            [
                'effective_date' => $result['effective_date'],
                'applied' => array_map(static fn (array $a): string => (string) $a['account_name'], $result['applied']),
                'failed' => $result['failed'],
            ]
        );
        return $result;
    }

    // ------------------------------------------------------------------
    // 批量修改
    // ------------------------------------------------------------------

    public function batchPreview(array $payload): array
    {
        $ids = $this->accountIds($payload['account_ids'] ?? []);
        $changes = $payload['changes'] ?? null;
        if (!is_array($changes) || $changes === []) {
            throw ApiException::unprocessable('请至少选择一项要统一修改的内容');
        }
        $effectiveDate = $this->effectiveDate($payload['effective_date'] ?? null);

        $items = [];
        foreach ($ids as $id) {
            $item = [
                'account_id' => $id,
                'account_name' => '',
                'ok' => true,
                'errors' => [],
                'current_summary' => null,
                'new_summary' => null,
                'new_config' => null,
                'changed' => false,
            ];
            try {
                $account = Repo::requireAccount($id);
                $item['account_name'] = (string) $account['name'];
                $rule = $this->rules->currentRule($id, $effectiveDate);
                if ($rule === null) {
                    $item['ok'] = false;
                    $item['errors'][] = ['code' => 'no_rule', 'message' => '这个账号在 ' . $effectiveDate . ' 没有生效中的规则'];
                    $items[] = $item;
                    continue;
                }
                $base = is_array($rule['config'] ?? null) ? $rule['config'] : [];
                $item['current_summary'] = TimeGen::describe($base);
                $merged = $this->applyChanges($base, $changes);
                $item['new_config'] = $merged;
                $item['new_summary'] = TimeGen::describe($merged);
                $item['changed'] = !$this->sameConfig($merged, $base);
            } catch (ApiException $e) {
                $item['ok'] = false;
                $item['errors'][] = ['code' => 'config', 'message' => $e->getMessage(), 'details' => $e->details];
            }
            $items[] = $item;
        }

        return [
            'operation' => 'batch',
            'effective_date' => $effectiveDate,
            'ok' => $this->allOk($items),
            'items' => $items,
        ];
    }

    public function batchApply(array $payload): array
    {
        $preview = $this->batchPreview($payload);
        $items = [];
        foreach ($preview['items'] as $item) {
            if (empty($item['ok']) || empty($item['changed'])) {
                continue;
            }
            $items[] = [
                'account_id' => $item['account_id'],
                'account_name' => $item['account_name'],
                'config' => $item['new_config'],
            ];
        }
        $result = $this->writeRules($items, (string) $preview['effective_date']);
        $result['operation'] = 'batch';
        $result['skipped_unchanged'] = count(array_filter(
            $preview['items'],
            static fn (array $item): bool => !empty($item['ok']) && empty($item['changed'])
        ));
        $result['rejected'] = array_values(array_filter(
            $preview['items'],
            static fn (array $item): bool => empty($item['ok'])
        ));
        AuditService::log(
            'rule.batch',
            'rule',
            '',
            '批量修改时间规则：' . count($result['applied']) . ' 个账号已改，'
                . (int) $result['skipped_unchanged'] . ' 个无变化，' . count($result['failed']) . ' 个失败',
            null,
            [
                'effective_date' => $result['effective_date'],
                'changes' => $preview['changes'] ?? null,
                'applied' => array_map(static fn (array $a): string => (string) $a['account_name'], $result['applied']),
                'failed' => $result['failed'],
            ]
        );
        return $result;
    }

    /** 把统一修改叠到账号现有配置上，再整体规范化一次（顺带做容量与冲突校验）。 */
    private function applyChanges(array $base, array $changes): array
    {
        $cfg = $base;

        if (array_key_exists('weekdays', $changes)) {
            // 传 null 或空数组表示「取消按星期差异化」
            $cfg['weekdays'] = $changes['weekdays'] === null ? [] : $changes['weekdays'];
        }

        if (array_key_exists('count', $changes) && $changes['count'] !== '' && $changes['count'] !== null) {
            if (($cfg['mode'] ?? '') === TimeGen::MODE_MANUAL) {
                throw ApiException::unprocessable('「指定时间」的规则不能批量改条数，请单独调整');
            }
            $cfg['count'] = $changes['count'];
            // 固定间隔的结束时间是从条数推出来的：条数变了就得跟着重新推，否则会报「最后一格超过结束时间」
            if (($cfg['mode'] ?? '') === TimeGen::MODE_FIXED && !array_key_exists('end', $changes)) {
                $start = TimeGen::toMinute($cfg['start'] ?? 0, '开始时间');
                $cfg['end'] = min(1439, $start + ((int) $cfg['count'] - 1) * (int) $cfg['interval']);
            }
        }
        if (array_key_exists('start', $changes) && $changes['start'] !== '' && $changes['start'] !== null) {
            $cfg['start'] = $changes['start'];
        }
        if (array_key_exists('end', $changes) && $changes['end'] !== '' && $changes['end'] !== null) {
            $cfg['end'] = $changes['end'];
        }
        if (array_key_exists('stagger_enabled', $changes)) {
            $cfg['stagger_enabled'] = (bool) $changes['stagger_enabled'];
            if (!$cfg['stagger_enabled']) {
                $cfg['stagger_offset'] = 0;
            }
        }
        if (array_key_exists('stagger_offset', $changes) && $changes['stagger_offset'] !== '' && $changes['stagger_offset'] !== null) {
            $cfg['stagger_offset'] = $changes['stagger_offset'];
        }

        return TimeGen::normalizeConfig($cfg, $this->maxCount());
    }

    // ------------------------------------------------------------------
    // 写入
    // ------------------------------------------------------------------

    private function previewItem(int $accountId, array $config, string $operation, string $onDate): array
    {
        $item = [
            'account_id' => $accountId,
            'account_name' => '',
            'ok' => true,
            'errors' => [],
            'current_summary' => null,
            'new_summary' => TimeGen::describe($config),
            'new_config' => $config,
            'changed' => false,
            'operation' => $operation,
        ];
        try {
            $account = Repo::requireAccount($accountId);
            $item['account_name'] = (string) $account['name'];
            $rule = $this->rules->currentRule($accountId, $onDate);
            if ($rule === null) {
                $item['current_summary'] = null;
                $item['changed'] = true;
                return $item;
            }
            $base = is_array($rule['config'] ?? null) ? $rule['config'] : [];
            $item['current_summary'] = TimeGen::describe($base);
            $item['changed'] = !$this->sameConfig($base, $config);
        } catch (ApiException $e) {
            $item['ok'] = false;
            $item['errors'][] = ['code' => 'account', 'message' => $e->getMessage()];
        }
        return $item;
    }

    /**
     * 逐个账号写规则版本并重排「还没人动过」的排期。
     * 单个账号失败只记进 failed[]，其余账号照常生效。
     */
    private function writeRules(array $items, string $effectiveDate): array
    {
        $applied = [];
        $failed = [];
        foreach ($items as $item) {
            $accountId = (int) $item['account_id'];
            $name = (string) ($item['account_name'] ?? '');
            try {
                $this->rules->createVersion($accountId, $effectiveDate, (array) $item['config']);
                $replanned = $this->plans->rebuildUntouched($accountId, $effectiveDate);
                $applied[] = [
                    'account_id' => $accountId,
                    'account_name' => $name,
                    'replanned' => $replanned,
                ];
            } catch (ApiException $e) {
                $failed[] = ['account_id' => $accountId, 'account_name' => $name, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                $failed[] = ['account_id' => $accountId, 'account_name' => $name, 'message' => '写入失败：' . $e->getMessage()];
            }
        }
        Repo::invalidateAi(null);

        return [
            'effective_date' => $effectiveDate,
            'applied' => $applied,
            'failed' => $failed,
            'ok' => $failed === [],
        ];
    }

    private function allOk(array $items): bool
    {
        foreach ($items as $item) {
            if (empty($item['ok'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * 两份配置是否等价。
     *
     * 不能直接用 !== 比：MySQL 的 JSON 列会把对象的键按自己的顺序吐出来，
     * 和 PHP 数组的插入顺序不一致，内容一样也会被判成「变了」。
     */
    private function sameConfig(array $a, array $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    /** 递归把关联数组的键排序（列表保持原顺序），只用于比较。 */
    private static function canonical($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::canonical($item);
        }
        if (!$isList) {
            ksort($out);
        }
        return $out;
    }
}
