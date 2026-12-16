<?php
declare(strict_types=1);

namespace app\service\export;

use think\Response;

/**
 * 大文件流式下载响应
 *
 * 不把 CSV 整个读进内存，按 64KB 分块输出，行数很大时也不会 OOM。
 */
class StreamFileResponse extends Response
{
    private string $filePath;
    private string $downloadName;

    public function __construct(string $filePath, string $downloadName = '', string $mimeType = 'text/csv; charset=UTF-8')
    {
        $this->filePath = $filePath;
        $this->downloadName = $downloadName !== '' ? $downloadName : basename($filePath);
        $this->code = 200;
        $this->data = '';
        $size = is_file($filePath) ? (int) filesize($filePath) : 0;
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $this->downloadName) ?: 'export.csv';
        $this->header = [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
            'Content-Length'      => (string) $size,
            'Cache-Control'       => 'no-store, private',
            'Pragma'              => 'no-cache',
        ];
    }

    public function send(): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code($this->code);
            foreach ($this->header as $name => $val) {
                header($name . ': ' . $val);
            }
        }
        $fp = @fopen($this->filePath, 'rb');
        if ($fp === false) {
            return;
        }
        while (!feof($fp)) {
            $chunk = fread($fp, 65536);
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            if (function_exists('flush')) {
                @flush();
            }
        }
        fclose($fp);
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
    }
}
