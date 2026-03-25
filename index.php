<?php

declare(strict_types=1);

function readFileTrimmed(string $path): ?string
{
    if (! is_readable($path)) {
        return null;
    }

    $contents = @file_get_contents($path);

    if ($contents === false) {
        return null;
    }

    return trim($contents);
}

function commandOutput(string $command): ?string
{
    $output = @shell_exec('PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin '.$command);

    if (! is_string($output)) {
        return null;
    }

    $trimmed = trim($output);

    return $trimmed === '' ? null : $trimmed;
}

function parseMeminfo(): array
{
    $result = [];
    $contents = readFileTrimmed('/proc/meminfo');

    if ($contents === null) {
        return $result;
    }

    foreach (explode("\n", $contents) as $line) {
        if (preg_match('/^([A-Za-z_\\(\\)]+):\\s+(\\d+)\\s+kB$/', $line, $matches) === 1) {
            $result[$matches[1]] = (int) $matches[2];
        }
    }

    return $result;
}

function formatBytes(float|int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $value = (float) $bytes;
    $unitIndex = 0;

    while ($value >= 1024 && $unitIndex < count($units) - 1) {
        $value /= 1024;
        $unitIndex++;
    }

    return sprintf($value >= 10 ? '%.0f %s' : '%.1f %s', $value, $units[$unitIndex]);
}

function formatDuration(int $seconds): string
{
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    $parts = [];

    if ($days > 0) {
        $parts[] = $days.'d';
    }

    if ($hours > 0 || $days > 0) {
        $parts[] = $hours.'h';
    }

    $parts[] = $minutes.'m';

    return implode(' ', $parts);
}

function readCpuTemperatureCelsius(): ?float
{
    $sensorOutput = commandOutput('/usr/bin/sensors 2>/dev/null');

    if ($sensorOutput !== null) {
        foreach (preg_split("/\\n\\s*\\n/", $sensorOutput) ?: [] as $sensorBlock) {
            if (! str_contains($sensorBlock, 'k10temp')) {
                continue;
            }

            if (preg_match('/temp1:\\s*\\+([0-9]+(?:\\.[0-9]+)?)/', $sensorBlock, $matches) === 1) {
                return (float) $matches[1];
            }
        }

        if (preg_match('/temp1:\\s*\\+([0-9]+(?:\\.[0-9]+)?)/', $sensorOutput, $matches) === 1) {
            return (float) $matches[1];
        }
    }

    foreach (glob('/sys/class/thermal/thermal_zone*/temp') ?: [] as $path) {
        $rawValue = readFileTrimmed($path);

        if ($rawValue === null || ! is_numeric($rawValue)) {
            continue;
        }

        $value = (float) $rawValue;

        if ($value > 1000) {
            $value /= 1000;
        }

        if ($value > 0) {
            return round($value, 1);
        }
    }

    return null;
}

function readDiskTemperatureCelsius(): ?float
{
    $smartOutput = commandOutput('/usr/bin/sudo -n /usr/sbin/smartctl -A /dev/sda 2>/dev/null');

    if ($smartOutput === null) {
        return null;
    }

    foreach (explode("\n", $smartOutput) as $line) {
        if (! str_contains($line, 'Temperature_Celsius')) {
            continue;
        }

        if (preg_match('/-\\s+([0-9]+)/', $line, $matches) === 1) {
            return (float) $matches[1];
        }
    }

    return null;
}

function serviceStatuses(array $serviceNames): array
{
    $statuses = [];

    foreach ($serviceNames as $serviceName) {
        $statuses[$serviceName] = commandOutput(sprintf('/usr/bin/systemctl is-active %s 2>/dev/null', escapeshellarg($serviceName))) ?? 'unknown';
    }

    return $statuses;
}

function topProcesses(): array
{
    $output = commandOutput("ps -eo pid,comm,%cpu,%mem --sort=-%cpu | sed -n '2,7p'");

    if ($output === null) {
        return [];
    }

    return array_values(array_filter(explode("\n", $output)));
}

function statusColor(string $status): string
{
    return match ($status) {
        'active' => '#86efac',
        'inactive', 'failed' => '#fca5a5',
        default => '#fcd34d',
    };
}

$hostname = gethostname() ?: 'unknown';
$tailscaleIp = commandOutput("/usr/bin/tailscale ip -4 2>/dev/null | head -n1") ?? 'n/a';
$loadAverages = sys_getloadavg() ?: [0, 0, 0];
$uptimeContents = readFileTrimmed('/proc/uptime');
$uptimeSeconds = $uptimeContents !== null ? (int) floor((float) explode(' ', $uptimeContents)[0]) : 0;
$memory = parseMeminfo();
$memoryTotal = (($memory['MemTotal'] ?? 0) * 1024);
$memoryAvailable = (($memory['MemAvailable'] ?? 0) * 1024);
$memoryUsed = max($memoryTotal - $memoryAvailable, 0);
$diskTotal = @disk_total_space('/') ?: 0;
$diskFree = @disk_free_space('/') ?: 0;
$diskUsed = max($diskTotal - $diskFree, 0);
$cpuTemperature = readCpuTemperatureCelsius();
$diskTemperature = readDiskTemperatureCelsius();
$serviceStatuses = serviceStatuses([
    'nginx',
    'php8.4-fpm',
    'mariadb',
    'redis-server',
    'tailscaled',
    'cloudflared',
    'crm-dental-queue.service',
]);
$processes = topProcesses();
$generatedAt = date('Y-m-d H:i:s T');

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="refresh" content="15">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mini Server Status</title>
    <style>
        :root {
            color-scheme: dark;
            --bg: #0b1220;
            --panel: #111827;
            --line: #1f2937;
            --text: #d1d5db;
            --muted: #94a3b8;
            --accent: #22c55e;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 24px;
            background: var(--bg);
            color: var(--text);
            font: 14px/1.5 ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }

        .terminal {
            max-width: 980px;
            margin: 0 auto;
            border: 1px solid var(--line);
            border-radius: 14px;
            overflow: hidden;
            background: var(--panel);
            box-shadow: 0 18px 60px rgba(0, 0, 0, 0.35);
        }

        .bar {
            display: flex;
            gap: 8px;
            align-items: center;
            padding: 12px 16px;
            border-bottom: 1px solid var(--line);
            color: var(--muted);
        }

        .dot {
            width: 10px;
            height: 10px;
            border-radius: 999px;
            display: inline-block;
        }

        .content {
            padding: 18px 20px 20px;
        }

        .section {
            margin-bottom: 18px;
        }

        .section:last-child {
            margin-bottom: 0;
        }

        .title {
            color: var(--accent);
            margin-bottom: 6px;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 10px 18px;
        }

        .item {
            border: 1px solid var(--line);
            border-radius: 10px;
            padding: 10px 12px;
            background: rgba(255, 255, 255, 0.02);
        }

        .label {
            color: var(--muted);
            display: block;
            margin-bottom: 4px;
        }

        .value {
            font-size: 18px;
            color: #f8fafc;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        td {
            padding: 6px 0;
            border-bottom: 1px solid rgba(148, 163, 184, 0.12);
        }

        td:first-child {
            color: var(--muted);
            width: 220px;
        }

        .status {
            font-weight: 700;
        }

        pre {
            margin: 0;
            white-space: pre-wrap;
            word-break: break-word;
            color: #e5e7eb;
        }

        @media (max-width: 640px) {
            body {
                padding: 14px;
            }

            td:first-child {
                width: 140px;
            }
        }
    </style>
</head>
<body>
    <div class="terminal">
        <div class="bar">
            <span class="dot" style="background:#ef4444"></span>
            <span class="dot" style="background:#f59e0b"></span>
            <span class="dot" style="background:#22c55e"></span>
            <span>status@<?= htmlspecialchars($hostname, ENT_QUOTES, 'UTF-8') ?></span>
        </div>

        <div class="content">
            <div class="section">
                <div class="title">$ overview</div>
                <div class="grid">
                    <div class="item">
                        <span class="label">Host</span>
                        <span class="value"><?= htmlspecialchars($hostname, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Tailscale IP</span>
                        <span class="value"><?= htmlspecialchars($tailscaleIp, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Uptime</span>
                        <span class="value"><?= htmlspecialchars(formatDuration($uptimeSeconds), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Generated</span>
                        <span class="value"><?= htmlspecialchars($generatedAt, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>
            </div>

            <div class="section">
                <div class="title">$ thermals_and_load</div>
                <div class="grid">
                    <div class="item">
                        <span class="label">CPU temp</span>
                        <span class="value"><?= $cpuTemperature !== null ? htmlspecialchars(number_format($cpuTemperature, 1).' °C', ENT_QUOTES, 'UTF-8') : 'n/a' ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Disk temp</span>
                        <span class="value"><?= $diskTemperature !== null ? htmlspecialchars(number_format($diskTemperature, 1).' °C', ENT_QUOTES, 'UTF-8') : 'n/a' ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Load avg</span>
                        <span class="value"><?= htmlspecialchars(implode(' / ', array_map(static fn ($value): string => number_format((float) $value, 2), $loadAverages)), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>
            </div>

            <div class="section">
                <div class="title">$ memory_and_disk</div>
                <div class="grid">
                    <div class="item">
                        <span class="label">Memory used</span>
                        <span class="value"><?= htmlspecialchars(formatBytes($memoryUsed).' / '.formatBytes($memoryTotal), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Memory available</span>
                        <span class="value"><?= htmlspecialchars(formatBytes($memoryAvailable), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Disk used (/)</span>
                        <span class="value"><?= htmlspecialchars(formatBytes($diskUsed).' / '.formatBytes($diskTotal), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="item">
                        <span class="label">Disk free (/)</span>
                        <span class="value"><?= htmlspecialchars(formatBytes($diskFree), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>
            </div>

            <div class="section">
                <div class="title">$ services</div>
                <table>
                    <tbody>
                    <?php foreach ($serviceStatuses as $serviceName => $serviceStatus): ?>
                        <tr>
                            <td><?= htmlspecialchars($serviceName, ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="status" style="color: <?= htmlspecialchars(statusColor($serviceStatus), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($serviceStatus, ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="section">
                <div class="title">$ top_processes</div>
                <pre><?= htmlspecialchars(implode("\n", $processes), ENT_QUOTES, 'UTF-8') ?></pre>
            </div>
        </div>
    </div>
</body>
</html>
