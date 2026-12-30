<?php
/**
 * Linux host metrics for web servers (same JSON shape as Python /health/metrics).
 * Swap is folded into RAM totals — no separate swap fields.
 *
 * In a container with cgroup limits, /proc still describes the whole host,
 * so memory and CPU come from the cgroup instead and disk reports the web
 * root's own use against the free space available to it. That keeps a
 * shared host's other services out of this server's public meters.
 *
 * @return array<string, mixed>|null
 */
function specter_collect_host_metrics(string $serverName, string $service = 'web'): ?array {
    if (!is_readable('/proc/meminfo') || !is_readable('/proc/stat')) {
        return null;
    }

    $memKb = [];
    $memRaw = @file('/proc/meminfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($memRaw)) {
        return null;
    }
    foreach ($memRaw as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
            $memKb[$m[1]] = (int) $m[2];
        }
    }
    $memTotalB = (int) (($memKb['MemTotal'] ?? 0) * 1024);
    $memAvailB = (int) (($memKb['MemAvailable'] ?? ($memKb['MemFree'] ?? 0)) * 1024);
    $memUsedB = max(0, $memTotalB - $memAvailB);
    $swapTotalB = (int) (($memKb['SwapTotal'] ?? 0) * 1024);
    $swapFreeB = (int) (($memKb['SwapFree'] ?? 0) * 1024);
    $swapUsedB = max(0, $swapTotalB - $swapFreeB);
    $ramTotalB = $memTotalB + $swapTotalB;
    $ramUsedB = $memUsedB + $swapUsedB;
    $ramPercent = $ramTotalB > 0 ? ($ramUsedB / $ramTotalB) * 100.0 : 0.0;

    // Container memory limit, when one is set and below the host total.
    $cgroupLimited = false;
    $memMaxRaw = @file_get_contents('/sys/fs/cgroup/memory.max');
    if (is_string($memMaxRaw) && ctype_digit(trim($memMaxRaw))) {
        $memMaxB = (int) trim($memMaxRaw);
        $memCurrentRaw = @file_get_contents('/sys/fs/cgroup/memory.current');
        if ($memMaxB > 0 && $memMaxB < $memTotalB && is_string($memCurrentRaw)) {
            $inactiveFileB = 0;
            $memStatRaw = @file('/sys/fs/cgroup/memory.stat', FILE_IGNORE_NEW_LINES);
            if (is_array($memStatRaw)) {
                foreach ($memStatRaw as $line) {
                    if (preg_match('/^inactive_file\s+(\d+)/', $line, $m)) {
                        $inactiveFileB = (int) $m[1];
                        break;
                    }
                }
            }
            $cgroupLimited = true;
            $ramTotalB = $memMaxB;
            $ramUsedB = max(0, (int) trim($memCurrentRaw) - $inactiveFileB);
            $ramPercent = ($ramUsedB / $ramTotalB) * 100.0;
        }
    }

    $readCpu = static function (): array {
        $line = @file('/proc/stat', FILE_IGNORE_NEW_LINES);
        if (!is_array($line) || empty($line[0]) || strpos($line[0], 'cpu ') !== 0) {
            return [0, 0];
        }
        $parts = preg_split('/\s+/', trim($line[0]));
        $nums = [];
        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            if (ctype_digit((string) $parts[$i])) {
                $nums[] = (int) $parts[$i];
            }
        }
        if (count($nums) < 4) {
            return [0, 0];
        }
        $idle = $nums[3] + ($nums[4] ?? 0);
        return [array_sum($nums), $idle];
    };
    // Container CPU quota, when one is set, measures this container only.
    $cpuQuotaCores = 0.0;
    $cpuMaxRaw = @file_get_contents('/sys/fs/cgroup/cpu.max');
    if (is_string($cpuMaxRaw) && preg_match('/^(\d+)\s+(\d+)/', trim($cpuMaxRaw), $m)) {
        $cpuQuotaCores = (int) $m[2] > 0 ? (int) $m[1] / (int) $m[2] : 0.0;
    }
    $readCpuUsageUsec = static function (): ?int {
        $raw = @file('/sys/fs/cgroup/cpu.stat', FILE_IGNORE_NEW_LINES);
        if (!is_array($raw)) {
            return null;
        }
        foreach ($raw as $line) {
            if (preg_match('/^usage_usec\s+(\d+)/', $line, $m)) {
                return (int) $m[1];
            }
        }
        return null;
    };

    if ($cgroupLimited && $cpuQuotaCores > 0) {
        $usage1 = $readCpuUsageUsec();
        $sampleStart = microtime(true);
        usleep(100000);
        $usage2 = $readCpuUsageUsec();
        $sampleUsec = max(1.0, (microtime(true) - $sampleStart) * 1000000.0);
        $cpuPercent = ($usage1 !== null && $usage2 !== null)
            ? max(0.0, min(100.0, (($usage2 - $usage1) / ($cpuQuotaCores * $sampleUsec)) * 100.0))
            : 0.0;
    } else {
        [$t1, $i1] = $readCpu();
        usleep(100000);
        [$t2, $i2] = $readCpu();
        $dTotal = max(0, $t2 - $t1);
        $dIdle = max(0, $i2 - $i1);
        $cpuPercent = $dTotal > 0 ? max(0.0, min(100.0, (1.0 - ($dIdle / $dTotal)) * 100.0)) : 0.0;
    }

    $diskPath = is_dir('/') ? '/' : dirname(__DIR__);
    $diskTotal = @disk_total_space($diskPath);
    $diskFree = @disk_free_space($diskPath);
    if ($diskTotal === false || $diskFree === false || $diskTotal <= 0) {
        $diskTotal = 0;
        $diskUsed = 0;
        $diskPercent = 0.0;
    } else {
        $diskUsed = max(0.0, (float) $diskTotal - (float) $diskFree);
        $diskPercent = ($diskUsed / (float) $diskTotal) * 100.0;
    }

    if ($cgroupLimited) {
        // Disk for this service only: the web root's own use, excluding the
        // shared media mounts, against that use plus the free space left.
        // Cached for a minute so the status page stays fast.
        $webRoot = is_dir('/var/www') ? '/var/www' : dirname(__DIR__, 2);
        $diskCache = sys_get_temp_dir() . '/specter_web_disk.json';
        $webUsedB = null;
        if (is_file($diskCache) && (time() - (int) @filemtime($diskCache)) < 60) {
            $cached = json_decode((string) @file_get_contents($diskCache), true);
            if (is_array($cached) && isset($cached['used'])) {
                $webUsedB = (float) $cached['used'];
            }
        }
        if ($webUsedB === null) {
            $webUsedB = 0.0;
            $skip = ['cdn', 'media', 'usermusic', 'walkons', 'soundalerts', 'videoalerts'];
            $walk = static function (string $dir) use (&$walk, &$webUsedB, $skip, $webRoot): void {
                $entries = @scandir($dir);
                if (!is_array($entries)) {
                    return;
                }
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $path = $dir . '/' . $entry;
                    if (is_link($path)) {
                        continue;
                    }
                    if (is_dir($path)) {
                        if ($dir === $webRoot && in_array($entry, $skip, true)) {
                            continue;
                        }
                        $walk($path);
                    } elseif (is_file($path)) {
                        $webUsedB += (float) @filesize($path);
                    }
                }
            };
            $walk($webRoot);
            @file_put_contents($diskCache, json_encode(['used' => $webUsedB]));
        }
        $freeB = @disk_free_space($webRoot);
        if ($freeB !== false && $webUsedB > 0) {
            $diskUsed = $webUsedB;
            $diskTotal = $webUsedB + (float) $freeB;
            $diskPercent = ($diskUsed / $diskTotal) * 100.0;
        }
    }

    $readNet = static function (): array {
        $sent = 0;
        $recv = 0;
        $raw = @file('/proc/net/dev', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($raw)) {
            return [0, 0];
        }
        foreach ($raw as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$name, $rest] = explode(':', $line, 2);
            if (trim($name) === 'lo') {
                continue;
            }
            $cols = preg_split('/\s+/', trim($rest));
            if (!is_array($cols) || count($cols) < 9) {
                continue;
            }
            $recv += (int) $cols[0];
            $sent += (int) $cols[8];
        }
        return [$sent, $recv];
    };

    $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $serverName) ?: 'web';
    $netCache = sys_get_temp_dir() . '/specter_web_net_' . $safeId . '.json';
    $now = microtime(true);
    [$bytesSent, $bytesRecv] = $readNet();
    $netSent = 0.0;
    $netRecv = 0.0;
    if (is_file($netCache)) {
        $prev = json_decode((string) @file_get_contents($netCache), true);
        if (is_array($prev) && isset($prev['t'], $prev['sent'], $prev['recv'])) {
            $dt = max($now - (float) $prev['t'], 0.001);
            $netSent = max(0.0, ($bytesSent - (int) $prev['sent']) / $dt / (1024 ** 2));
            $netRecv = max(0.0, ($bytesRecv - (int) $prev['recv']) / $dt / (1024 ** 2));
        }
    }
    @file_put_contents($netCache, json_encode([
        't' => $now,
        'sent' => $bytesSent,
        'recv' => $bytesRecv,
    ]));

    $gb = static function ($bytes): float {
        return round(((float) $bytes) / (1000 ** 3), 2);
    };

    return [
        'ok' => true,
        'server_name' => $serverName,
        'service' => $service,
        'cpu_percent' => round($cpuPercent, 1),
        'ram_percent' => round($ramPercent, 1),
        'ram_used' => $gb($ramUsedB),
        'ram_total' => $gb($ramTotalB),
        'disk_percent' => round($diskPercent, 1),
        'disk_used' => $gb($diskUsed),
        'disk_total' => $gb($diskTotal),
        'net_sent' => round($netSent, 3),
        'net_recv' => round($netRecv, 3),
        'collected_at' => (int) $now,
    ];
}
