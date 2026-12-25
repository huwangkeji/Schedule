<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\AuditService;
use App\Services\BackupService;

final class BackupController
{
    private BackupService $backup;

    public function __construct()
    {
        $this->backup = new BackupService();
    }

    public function export(): array
    {
        $file = $this->backup->export();
        // 导出的是全站业务数据：谁导的、什么时候导的，要留痕
        AuditService::log('backup.export', 'backup', '', '导出备份文件', null, [
            'exported_at' => $file['exported_at'] ?? null,
            'tables' => array_map('count', (array) ($file['data'] ?? [])),
        ]);
        return $file;
    }

    public function previewRestore(Request $request): array
    {
        $file = $request->input('file');
        if (!is_array($file)) {
            throw ApiException::unprocessable('请上传备份文件内容');
        }
        return $this->backup->validate($file);
    }

    public function applyRestore(Request $request): array
    {
        $file = $request->input('file');
        if (!is_array($file)) {
            throw ApiException::unprocessable('请上传备份文件内容');
        }
        $confirm = $request->input('confirm');
        if ($confirm !== true && $confirm !== 1 && $confirm !== '1') {
            throw ApiException::unprocessable('请先确认覆盖当前数据');
        }
        $requestId = $request->requireRequestId();
        return $this->backup->restore($file, $requestId);
    }
}
