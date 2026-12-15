<?php

namespace App;

use Psr\SimpleCache\CacheInterface;

// Workbook-only cache. Trusted serialized cells live in an automatically removed temp file.
class WorkbookCellCache implements CacheInterface
{
    private $file;
    private array $offsets = [];

    public function __construct()
    {
        $this->file = tmpfile();
        if (! $this->file) throw new \RuntimeException('Cannot open workbook cell cache.');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! isset($this->offsets[$key])) return $default;
        fseek($this->file, $this->offsets[$key]);
        $header = fread($this->file, 4);
        if (strlen($header) !== 4) throw new \RuntimeException('Workbook cache header is incomplete.');
        $length = unpack('N', $header)[1];
        $bytes = '';
        while (strlen($bytes) < $length) {
            $part = fread($this->file, $length - strlen($bytes));
            if ($part === false || $part === '') throw new \RuntimeException('Workbook cache is incomplete.');
            $bytes .= $part;
        }
        return unserialize($bytes);
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $bytes = serialize($value);
        fseek($this->file, 0, SEEK_END);
        $this->offsets[$key] = ftell($this->file);
        $payload = pack('N', strlen($bytes)).$bytes;
        $written = 0;
        while ($written < strlen($payload)) {
            $count = fwrite($this->file, substr($payload, $written));
            if (! $count) throw new \RuntimeException('Cannot write workbook cell cache.');
            $written += $count;
        }
        return true;
    }

    public function delete(string $key): bool { unset($this->offsets[$key]); return true; }
    public function clear(): bool { $this->offsets = []; return ftruncate($this->file, 0); }
    public function has(string $key): bool { return isset($this->offsets[$key]); }
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $key) yield $key => $this->get($key, $default);
    }
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        foreach ($values as $key=>$value) $this->set($key, $value, $ttl);
        return true;
    }
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) $this->delete($key);
        return true;
    }
    public function __destruct() { if (is_resource($this->file)) fclose($this->file); }
}
