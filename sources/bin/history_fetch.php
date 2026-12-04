<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Flood Watcher. Copyright (C) 2026 Vernon Spain. See LICENSE.

/**
 * Download historical rain, river height and flow for one region from the Queensland
 * Government's water monitoring service (WMIP), for working out flood potential rules.
 *
 * Usage: sudo -u my_webapp php8.3 bin/history_fetch.php lockyer
 *
 * Steps (each one is saved as it goes, so the script can be stopped and run again to carry on):
 *   1. Hourly rainfall for every station, for every year since 'from_year'.
 *   2. Heavy-rain events found from that rainfall (see 'event_station_24h_mm' and
 *      'event_mean_72h_mm'), written to events.csv.
 *   3. Hourly river height (highest in each hour) and flow (average) around each event.
 *   4. Daily highest height and average flow for the whole record, so floods are seen even
 *      where rainfall records have gaps.
 *
 * Files go in var/history/<region>/ (rain/, events/, daily/, events.csv, log.txt).
 * Times in the files are UTC ("2011-01-10 04:00"). Brisbane time is UTC + 10.
 * Data: © State of Queensland (Department of Natural Resources and Mines, Manufacturing and
 * Regional and Rural Development), CC BY 4.0.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}

require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/http.php';
require dirname(__DIR__) . '/lib/wmip.php';
require dirname(__DIR__) . '/lib/store.php';

$config = sfw_config();
$hist = $config['history'];
$qld = $config['qld'];
$region = $argv[1] ?? 'lockyer';
if (!isset($hist['regions'][$region]) || !preg_match('/^[a-z0-9_]+$/', $region)) {
    sfw_fail("Unknown region '{$region}'. Regions: " . implode(', ', array_keys($hist['regions'])));
}
$sites = $hist['regions'][$region];
$dir = rtrim($hist['dir'], '/') . '/' . $region;
$lock = sfw_lock('history_' . $region);
$offset = (int) $qld['tz_offset_hours'] * 3600; // WMIP times are Brisbane time.
$pause = (int) $hist['pause_ms'] * 1000;
$maxdays = max(1, (int) ($hist['fetch_days'] ?? 30)); // Longest span per hourly WMIP request (lesson 5).
$dailydays = max(1, (int) ($hist['daily_fetch_days'] ?? 730)); // Daily aggregates are light; use a big window.
$tries = max(1, (int) ($hist['retry_tries'] ?? 3));   // Attempts per request on a transient WMIP timeout.
$waitms = max(0, (int) ($hist['retry_wait_ms'] ?? 3000)); // Base wait between those attempts (grows per try).
foreach (['', '/rain', '/events', '/daily'] as $sub) {
    if (!is_dir($dir . $sub) && !mkdir($dir . $sub, 0750, true) && !is_dir($dir . $sub)) {
        sfw_fail("Cannot create {$dir}{$sub}");
    }
}

$params = [
    'rain'  => ['datasource' => 'AT', 'varfrom' => '10.00', 'varto' => '10.00', 'data_type' => 'tot'],
    'hmax'  => ['datasource' => 'AT', 'varfrom' => '100.00', 'varto' => '100.00', 'data_type' => 'max'],
    'hpt'   => ['datasource' => 'AT', 'varfrom' => '100.00', 'varto' => '100.00', 'data_type' => 'point'],
    'flow'  => ['datasource' => 'AT', 'varfrom' => '100.00', 'varto' => '140.00', 'data_type' => 'mean'],
];

/**
 * Write a line to the screen and to the region's log.
 */
function hist_log(string $dir, string $message): void
{
    sfw_log($message);
    file_put_contents($dir . '/log.txt', '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $message . PHP_EOL, FILE_APPEND);
}

/**
 * True when a WMIP failure message looks transient — WMIP was busy or slow, not a real problem
 * with the request. WMIP serves only about two requests at once; when more pile up it returns its
 * "the client took too long … the server closed the connection" page (HTTP 408) or error 219
 * ("more than 2 concurrent request for more than 30 seconds"). These clear on a short wait, so
 * hist_get retries them. A genuine problem (unknown variable, bad station) is not matched here and
 * fails straight away. See CLAUDE.md lesson 5.
 */
function hist_is_transient(string $msg): bool
{
    $m = strtolower($msg);
    // WMIP busy/slow, plus curl-level network blips (lib/http.php throws "Request failed: <curl
    // error>", e.g. "Recv failure: Connection reset by peer"). All clear on a short wait.
    foreach (['took too long', 'closed the connection', 'concurrent request', 'timed out', 'timeout',
        'request failed', 'connection reset', 'recv failure', 'connection refused', 'could not resolve'] as $needle) {
        if (str_contains($m, $needle)) {
            return true;
        }
    }
    // A transient HTTP status, from either transport in lib/http.php: curl says "Status 503 from
    // source", the stream fallback (no curl extension) says "HTTP 503 from source". Match both.
    foreach (['408', '429', '500', '502', '503', '504'] as $code) {
        if (str_contains($m, "status {$code}") || str_contains($m, "http {$code}")) {
            return true;
        }
    }
    return false;
}

/**
 * One request to WMIP for one measurement at one station. Returns [UTC time => value], or null if
 * the station has no such data for the period. Throws on network or service errors.
 *
 * @param array<string, string> $p
 * @return array<int, float>|null
 */
function hist_get_once(string $url, string $site, array $p, int $from, int $to, string $interval, int $offset): ?array
{
    $data = sfw_wmip_traces($url, $p, $site, $from, $to, $offset, $interval);
    $err = (int) ($data['error_num'] ?? 0);
    if ($err !== 0) {
        $msg = (string) ($data['error_msg'] ?? '');
        if (stripos($msg, 'no data') !== false || stripos($msg, 'no records') !== false || stripos($msg, 'not found') !== false) {
            return null;
        }
        throw new RuntimeException("WMIP error {$err}: {$msg}");
    }
    $out = [];
    foreach ($data['return']['traces'] ?? [] as $trace) {
        if ((int) ($trace['error_num'] ?? 0) !== 0) {
            return null;
        }
        foreach (sfw_wmip_points($trace, $offset) as $ts => $v) {
            $out[$ts] = $v; // A later trace's reading for the same time wins, as before.
        }
    }
    ksort($out);
    return $out;
}

/**
 * hist_get_once with a retry on a transient WMIP timeout (see hist_is_transient). Tries up to
 * $tries times, waiting $waitms × the attempt number between tries so a busy spell has time to
 * clear, then lets the error through for the caller to record and retry next run. A non-transient
 * error throws on the first try. $tries = 1 means no retry (the old behaviour).
 *
 * @param array<string, string> $p
 * @return array<int, float>|null
 */
function hist_get(
    string $url,
    string $site,
    array $p,
    int $from,
    int $to,
    string $interval,
    int $offset,
    int $tries = 1,
    int $waitms = 0
): ?array {
    for ($attempt = 1; ; $attempt++) {
        try {
            return hist_get_once($url, $site, $p, $from, $to, $interval, $offset);
        } catch (Throwable $e) {
            if ($attempt >= $tries || !hist_is_transient($e->getMessage())) {
                throw $e;
            }
            usleep($waitms * 1000 * $attempt);
        }
    }
}

/**
 * hist_get for one window, but if it still times out after its retries (a window too heavy for
 * WMIP to serve in time — e.g. hourly rain over the Feb 2022 flood), halve the window and fetch
 * each half, down to a two-day floor. Only a window WMIP can't serve pays this cost; everything
 * else returns on the first call. A non-transient error, or a window already at the floor, throws
 * for the caller to record. Returns merged readings, or null if no half had data.
 *
 * @param array<string, string> $p
 * @return array<int, float>|null
 */
function hist_get_split(
    string $url,
    string $site,
    array $p,
    int $from,
    int $to,
    string $interval,
    int $offset,
    int $tries,
    int $waitms,
    int $pause
): ?array {
    try {
        return hist_get($url, $site, $p, $from, $to, $interval, $offset, $tries, $waitms);
    } catch (Throwable $e) {
        if (($to - $from) < 2 * 86400 || !hist_is_transient($e->getMessage())) {
            throw $e; // Already tiny, or a real error — splitting won't help.
        }
    }
    $mid = intdiv($from + $to, 2);
    $first = hist_get_split($url, $site, $p, $from, $mid, $interval, $offset, $tries, $waitms, $pause);
    usleep($pause);
    $second = hist_get_split($url, $site, $p, $mid + 1, $to, $interval, $offset, $tries, $waitms, $pause);
    if ($first === null && $second === null) {
        return null;
    }
    $out = ($first ?? []) + ($second ?? []);
    ksort($out);
    return $out;
}

/**
 * Fetch a long span from WMIP in windows of at most $maxdays each and merge the readings. WMIP
 * closes a request that runs too long (HTTP 408 on a year of hourly data; CLAUDE.md lesson 5), so
 * the long-range steps ask for one window at a time. $from/$to are UTC. A window that errors
 * throws (lib/http.php / hist_get), so the caller's try/catch records it and the whole span is
 * retried on the next run; a window with no data is skipped. Returns the merged readings as
 * [UTC time => value], or null when every window returned no data.
 *
 * @param array<string, string> $p
 * @return array<int, float>|null
 */
function hist_get_windowed(
    string $url,
    string $site,
    array $p,
    int $from,
    int $to,
    string $interval,
    int $offset,
    int $maxdays,
    int $pause,
    int $tries = 1,
    int $waitms = 0
): ?array {
    $span = $maxdays * 86400;
    $out = [];
    $any = false;
    for ($wstart = $from; $wstart <= $to; $wstart += $span) {
        $wend = min($wstart + $span - 1, $to);
        $part = hist_get_split($url, $site, $p, $wstart, $wend, $interval, $offset, $tries, $waitms, $pause);
        if ($part !== null) {
            $out += $part;
            $any = true;
        }
        if ($wend < $to) {
            usleep($pause);
        }
    }
    if (!$any) {
        return null;
    }
    ksort($out);
    return $out;
}

/**
 * Save a series as CSV (time UTC, value). A file holding only "# none" means "asked; no data".
 *
 * @param array<int, float>|null $series
 */
function hist_save(string $path, ?array $series, bool $skipzero = false): int
{
    $lines = [];
    if ($series === null) {
        $lines[] = '# none';
    } else {
        $lines[] = 'time_utc,value';
        foreach ($series as $t => $v) {
            if ($skipzero && $v == 0.0) {
                continue;
            }
            $lines[] = gmdate('Y-m-d H:i', $t) . ',' . rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        }
    }
    sfw_write_atomic($path, implode("\n", $lines) . "\n");
    return max(0, count($lines) - 1);
}

/**
 * Read a saved series back.
 *
 * @return array<int, float>
 */
function hist_read(string $path): array
{
    $out = [];
    if (!is_file($path)) {
        return $out;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        if ($line === '' || $line[0] === '#' || str_starts_with($line, 'time_utc')) {
            continue;
        }
        [$t, $v] = explode(',', $line);
        $out[strtotime($t . ' UTC')] = (float) $v;
    }
    return $out;
}

$thisyear = (int) gmdate('Y');
$from = (int) $hist['from_year'];
$errors = 0;

// ---------- 1. Hourly rainfall, a year at a time (each year fetched in smaller windows) ----------
hist_log($dir, "Step 1: hourly rainfall for {$region} (" . count($sites) . " stations, {$from}-{$thisyear}).");
foreach ($sites as $site) {
    $got = 0;
    for ($y = $from; $y <= $thisyear; $y++) {
        $file = "{$dir}/rain/{$site}_{$y}.csv";
        if (is_file($file) && $y < $thisyear) {
            continue; // Past years don't change; already saved.
        }
        try {
            $series = hist_get_windowed($qld['url'], $site, $params['rain'], gmmktime(0, 0, 0, 1, 1, $y) - $offset,
                gmmktime(0, 0, 0, 1, 1, $y + 1) - $offset - 1, 'hour', $offset, $maxdays, $pause, $tries, $waitms);
            $got += hist_save($file, $series, true);
        } catch (Throwable $e) {
            $errors++;
            hist_log($dir, "  {$site} rain {$y}: " . $e->getMessage() . ' (will retry next run)');
        }
        usleep($pause);
    }
    hist_log($dir, "  {$site}: rainfall done ({$got} new rainy hours saved).");
}

// ---------- 2. Find heavy-rain events ----------
hist_log($dir, 'Step 2: finding heavy-rain events.');
$rain = [];      // site => [t => mm]
$years = [];     // year => number of stations with rainfall records that year
foreach ($sites as $site) {
    $rain[$site] = [];
    for ($y = $from; $y <= $thisyear; $y++) {
        $file = "{$dir}/rain/{$site}_{$y}.csv";
        $series = hist_read($file);
        if ($series !== []) { // Only years with a rainfall record count towards the average.
            $years[$y] = ($years[$y] ?? 0) + 1;
            $rain[$site] += $series;
        }
    }
}
$hits = [];
$hour = 3600;
foreach ($rain as $site => $series) {
    // Running 24-hour total at each rainy hour.
    $times = array_keys($series);
    $sum = 0.0;
    $start = 0;
    foreach ($times as $i => $t) {
        $sum += $series[$t];
        while ($times[$start] <= $t - 24 * $hour) {
            $sum -= $series[$times[$start]];
            $start++;
        }
        if ($sum >= (float) $hist['event_station_24h_mm']) {
            $hits[$t] = true;
        }
    }
}
// Average of the stations with records that year, over 72 hours.
$all = [];
foreach ($rain as $site => $series) {
    foreach ($series as $t => $mm) {
        $all[$t] = ($all[$t] ?? 0.0) + $mm;
    }
}
ksort($all);
$times = array_keys($all);
$sum = 0.0;
$start = 0;
foreach ($times as $t) {
    $sum += $all[$t];
    while ($times[$start] <= $t - 72 * $hour) {
        $sum -= $all[$times[$start]];
        $start++;
    }
    $n = $years[(int) gmdate('Y', $t)] ?? 1;
    if ($sum / max(1, $n) >= (float) $hist['event_mean_72h_mm']) {
        $hits[$t] = true;
    }
}
ksort($hits);
// Merge trigger hours into windows.
$before = (int) $hist['window_before_days'] * 86400;
$after = (int) $hist['window_after_days'] * 86400;
$events = [];
foreach (array_keys($hits) as $t) {
    $s = $t - $before;
    $e = $t + $after;
    $last = count($events) - 1;
    if ($last >= 0 && $s <= $events[$last]['end']) {
        $events[$last]['end'] = max($events[$last]['end'], $e);
        $events[$last]['trigger_last'] = $t;
    } else {
        $events[] = ['start' => $s, 'end' => $e, 'trigger_first' => $t, 'trigger_last' => $t];
    }
}
$lines = ['event,start_utc,end_utc,first_trigger_utc,last_trigger_utc'];
foreach ($events as $i => &$ev) {
    $ev['id'] = gmdate('Ymd', $ev['trigger_first']);
    $lines[] = implode(',', [$ev['id'], gmdate('Y-m-d H:i', $ev['start']), gmdate('Y-m-d H:i', $ev['end']),
        gmdate('Y-m-d H:i', $ev['trigger_first']), gmdate('Y-m-d H:i', $ev['trigger_last'])]);
}
unset($ev);
sfw_write_atomic("{$dir}/events.csv", implode("\n", $lines) . "\n");
hist_log($dir, '  Found ' . count($events) . ' heavy-rain events since ' . $from . '.');

// ---------- 3. Hourly height and flow around each event ----------
hist_log($dir, 'Step 3: hourly river height and flow around each event.');
$hmode = [];  // site => 'hmax' or 'hpt' (whichever WMIP accepts)
foreach ($events as $n => $ev) {
    foreach ($sites as $site) {
        foreach (['H', 'F'] as $kind) {
            $file = "{$dir}/events/{$ev['id']}_{$site}_{$kind}.csv";
            if (is_file($file) && $ev['end'] < time() - 86400) {
                continue;
            }
            try {
                if ($kind === 'F') {
                    $series = hist_get($qld['url'], $site, $params['flow'], $ev['start'], $ev['end'], 'hour', $offset, $tries, $waitms);
                } else {
                    $series = null;
                    foreach ($hmode[$site] ?? ['hmax', 'hpt'] as $mode) {
                        try {
                            $series = hist_get($qld['url'], $site, $params[$mode], $ev['start'], $ev['end'], 'hour', $offset, $tries, $waitms);
                            $hmode[$site] = [$mode];
                            break;
                        } catch (RuntimeException $e) {
                            if ($mode === 'hpt') {
                                throw $e;
                            }
                        }
                    }
                }
                hist_save($file, $series);
            } catch (Throwable $e) {
                $errors++;
                hist_log($dir, "  {$ev['id']} {$site} {$kind}: " . $e->getMessage() . ' (will retry next run)');
            }
            usleep($pause);
        }
    }
    if (($n + 1) % 10 === 0) {
        hist_log($dir, '  ' . ($n + 1) . ' of ' . count($events) . ' events done.');
    }
}

// ---------- 4. Daily highest height and average flow, whole record ----------
hist_log($dir, 'Step 4: daily highest height and average flow for the whole record.');
foreach ($sites as $site) {
    foreach (['H' => ['hmax', 'day'], 'F' => ['flow', 'day']] as $kind => [$p, $interval]) {
        $file = "{$dir}/daily/{$site}_{$kind}.csv";
        if (is_file($file) && filemtime($file) > time() - 86400) {
            continue;
        }
        try {
            $series = hist_get_windowed($qld['url'], $site, $params[$p], gmmktime(0, 0, 0, 1, 1, $from) - $offset,
                gmmktime(0, 0, 0, 1, 1, $thisyear + 1) - $offset - 1, $interval, $offset, $dailydays, $pause, $tries, $waitms);
            hist_save($file, $series); // null (no data in any window) saves "# none"; an error is not reached here.
        } catch (Throwable $e) {
            $errors++;
            hist_log($dir, "  {$site} daily {$kind}: " . $e->getMessage() . ' (will retry next run)');
        }
        usleep($pause);
    }
    hist_log($dir, "  {$site}: daily record done.");
}

hist_log($dir, $errors
    ? "Finished with {$errors} problems (see above). Run again to retry them."
    : "Finished. Zip the folder and send it: cd {$dir}/.. && zip -r {$region}.zip {$region}");
exit($errors ? 1 : 0);
