<?php
declare(strict_types=1);

$myId = 1;
$peers = [
    1 => ['host' => 'localhost', 'port' => 8001],
    2 => ['host' => 'localhost', 'port' => 8002],
    3 => ['host' => 'localhost', 'port' => 8003],
];

const LEADER_TIMEOUT_SEC = 6;
const LEADER_CHECK_INTERVAL_SEC = 2;
const STATE_FILE = '/tmp/cluster_state_1.json';

function jsonResponse(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
}

function loadState(int $myId): array
{
    $default = [
        'node_id' => $myId,
        'term' => 0,
        'is_leader' => false,
        'leader_id' => null,
        'leader_seen_at' => 0,
        'last_leader_check_at' => 0,
        'data' => [],
    ];

    if (!file_exists(STATE_FILE)) {
        return $default;
    }

    $raw = file_get_contents(STATE_FILE);
    if ($raw === false || $raw === '') {
        return $default;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $default;
    }

    return array_merge($default, $decoded);
}

function saveState(array $state): void
{
    file_put_contents(STATE_FILE, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

function httpRequest(string $host, int $port, string $path, string $method = 'GET', ?array $payload = null): ?array
{
    $url = "http://{$host}:{$port}{$path}";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
        }
    }

    $resp = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
        return null;
    }

    $decoded = json_decode($resp, true);
    return is_array($decoded) ? $decoded : ['raw' => $resp];
}

function announceSelfAsLeader(array &$state, int $myId, array $peers): void
{
    $state['term'] = (int) $state['term'] + 1;
    $state['is_leader'] = true;
    $state['leader_id'] = $myId;
    $state['leader_seen_at'] = time();
    saveState($state);

    foreach ($peers as $id => $peer) {
        if ($id === $myId) {
            continue;
        }
        httpRequest($peer['host'], $peer['port'], '/internal/announce-leader', 'POST', [
            'leader_id' => $myId,
            'term' => $state['term'],
            'ts' => time(),
        ]);
    }
}

function ensureLeader(array &$state, int $myId, array $peers): void
{
    $now = time();
    $leaderId = (int) ($state['leader_id'] ?? 0);

    if ($leaderId > 0 && isset($peers[$leaderId])) {
        if ($leaderId === $myId) {
            $bestRemoteLeader = null;
            foreach ($peers as $id => $peer) {
                if ($id === $myId) {
                    continue;
                }
                $st = httpRequest($peer['host'], $peer['port'], '/internal/status');
                if ($st === null) {
                    continue;
                }
                $remoteLeaderId = (int) ($st['leader_id'] ?? 0);
                $remoteTerm = (int) ($st['term'] ?? 0);
                $remoteIsLeader = (bool) ($st['is_leader'] ?? false);

                if (!$remoteIsLeader || $remoteLeaderId !== $id) {
                    continue;
                }

                if (
                    $bestRemoteLeader === null ||
                    $remoteTerm > $bestRemoteLeader['term'] ||
                    ($remoteTerm === $bestRemoteLeader['term'] && $remoteLeaderId < $bestRemoteLeader['leader_id'])
                ) {
                    $bestRemoteLeader = ['leader_id' => $remoteLeaderId, 'term' => $remoteTerm];
                }
            }

            $myTerm = (int) ($state['term'] ?? 0);
            if (
                $bestRemoteLeader !== null &&
                (
                    $bestRemoteLeader['term'] > $myTerm ||
                    ($bestRemoteLeader['term'] === $myTerm && $bestRemoteLeader['leader_id'] < $myId)
                )
            ) {
                $state['is_leader'] = false;
                $state['leader_id'] = $bestRemoteLeader['leader_id'];
                $state['term'] = $bestRemoteLeader['term'];
                $state['leader_seen_at'] = $now;
                saveState($state);
                return;
            }

            $state['is_leader'] = true;
            $state['leader_id'] = $myId;
            $state['leader_seen_at'] = $now;
            saveState($state);
            return;
        } else {
            $ping = httpRequest($peers[$leaderId]['host'], $peers[$leaderId]['port'], '/internal/status');
            if ($ping !== null && (int) ($ping['leader_id'] ?? 0) === $leaderId) {
                $state['leader_seen_at'] = $now;
                $state['term'] = max((int) $state['term'], (int) ($ping['term'] ?? 0));
                $state['is_leader'] = false;
                saveState($state);
                return;
            }
            $state['leader_id'] = null;
            $state['leader_seen_at'] = 0;
            $state['last_leader_check_at'] = 0;
            saveState($state);
        }
    }

    $lastCheck = (int) ($state['last_leader_check_at'] ?? 0);
    if (($now - $lastCheck) < LEADER_CHECK_INTERVAL_SEC && (int) ($state['leader_id'] ?? 0) !== 0) {
        return;
    }
    $state['last_leader_check_at'] = $now;

    $aliveNodeIds = [$myId];
    $candidates = [];
    foreach ($peers as $id => $peer) {
        if ($id === $myId) {
            continue;
        }
        $st = httpRequest($peer['host'], $peer['port'], '/internal/status');
        if ($st === null) {
            continue;
        }
        $aliveNodeIds[] = $id;
        if ((int) ($st['leader_id'] ?? 0) === $id) {
            $candidates[] = $st;
        }
    }

    if (count($candidates) > 0) {
        usort($candidates, static function (array $a, array $b): int {
            $ta = (int) ($a['term'] ?? 0);
            $tb = (int) ($b['term'] ?? 0);
            if ($ta !== $tb) {
                return $tb <=> $ta;
            }
            return ((int) ($a['leader_id'] ?? 0)) <=> ((int) ($b['leader_id'] ?? 0));
        });
        $winner = $candidates[0];
        $state['leader_id'] = (int) $winner['leader_id'];
        $state['term'] = max((int) $state['term'], (int) ($winner['term'] ?? 0));
        $state['is_leader'] = ((int) $winner['leader_id'] === $myId);
        $state['leader_seen_at'] = $now;
        saveState($state);
        return;
    }

    $lastSeen = (int) ($state['leader_seen_at'] ?? 0);
    if ($lastSeen === 0 || ($now - $lastSeen) >= LEADER_TIMEOUT_SEC) {
        $elected = min($aliveNodeIds);
        $electedTerm = (int)$state['term'] + 1;
if (min($aliveNodeIds) === $myId) {
    announceSelfAsLeader($state, $myId, $peers);
} else {
    $state['is_leader'] = false;
    $state['leader_id'] = min($aliveNodeIds);
    $state['term'] = $electedTerm;
    $state['leader_seen_at'] = $now;
    saveState($state);
}
    }
}

function replicateWrite(array $peers, int $myId, array $record, ?int $skipNodeId = null): void
{
    $announce = ['leader_id' => $myId, 'term' => time(), 'ts' => time()];
    
    foreach ($peers as $id => $peer) {
        if ($id === $myId || ($skipNodeId !== null && $id === $skipNodeId)) {
            continue;
        }
        httpRequest($peer['host'], $peer['port'], '/internal/replicate', 'POST', $record);
        httpRequest($peer['host'], $peer['port'], '/internal/announce-leader', 'POST', $announce);
    }
}


$state = loadState($myId);

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

$input = json_decode(file_get_contents('php://input'), true);
$isInternalCall = str_starts_with($path, '/internal/') || 
                 (is_array($input) && isset($input['__forwarded_by']));
if (!$isInternalCall) {
    ensureLeader($state, $myId, $peers);
}




if ($method === 'GET' && $path === '/internal/status') {
    jsonResponse([
        'node_id' => $myId,
        'is_leader' => (bool) $state['is_leader'],
        'leader_id' => $state['leader_id'],
        'term' => $state['term'],
        'items' => count($state['data']),
    ]);
    return;
}

if ($method === 'GET' && $path === '/status') {
    jsonResponse([
        'node_id' => $myId,
        'is_leader' => (bool) $state['is_leader'],
        'leader_id' => $state['leader_id'],
        'term' => $state['term'],
        'items' => count($state['data']),
    ]);
    return;
}

if ($method === 'POST' && $path === '/internal/announce-leader') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || !isset($input['leader_id'], $input['term'])) {
        jsonResponse(['error' => 'bad announce payload'], 400);
        return;
    }

    $incomingTerm = (int) $input['term'];
    $incomingLeader = (int) $input['leader_id'];
    $currentLeader = (int) ($state['leader_id'] ?? PHP_INT_MAX);
    if (
        $incomingTerm > (int) $state['term'] ||
        ($incomingTerm === (int) $state['term'] && $incomingLeader < $currentLeader)
    ) {
        $state['term'] = $incomingTerm;
        $state['leader_id'] = $incomingLeader;
        $state['is_leader'] = ($incomingLeader === $myId);
        $state['leader_seen_at'] = time();
        saveState($state);
    }
    jsonResponse(['ok' => true]);
    return;
}

if ($method === 'POST' && $path === '/internal/replicate') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || !isset($input['id'], $input['value'], $input['ts'])) {
        jsonResponse(['error' => 'bad replication payload'], 400);
        return;
    }
    $key = (string) $input['id'];
    $state['data'][$key] = [
        'id' => $key,
        'value' => $input['value'],
        'ts' => (int) $input['ts'],
    ];
    saveState($state);
    jsonResponse(['ok' => true, 'source' => 'leader']);
    return;
}

if ($path === '/data' && $method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || !isset($input['id'], $input['value'])) {
        jsonResponse(['error' => 'payload must contain id and value'], 400);
        return;
    }

if (!$state['is_leader']) {
    $forwardPayload = $input;
    $forwardPayload['__forwarded_by'] = $myId;
    
    $leaderId = (int)($state['leader_id'] ?? 0);
    if ($leaderId > 0 && isset($peers[$leaderId])) {
        $resp = httpRequest($peers[$leaderId]['host'], $peers[$leaderId]['port'], '/data', 'POST', $forwardPayload);
        if ($resp !== null) {
            jsonResponse($resp);
            return;
        }
    }
    
    jsonResponse(['error' => 'leader unavailable'], 503);
    return;
}


    $forwardedBy = isset($input['__forwarded_by']) ? (int) $input['__forwarded_by'] : null;

    $record = [
        'id' => (string) $input['id'],
        'value' => $input['value'],
        'ts' => time(),
    ];
    $state['data'][$record['id']] = $record;
    saveState($state);
    replicateWrite($peers, $myId, $record, $forwardedBy);
    jsonResponse(['ok' => true, 'leader_id' => $myId, 'record' => $record]);
    return;
}

if ($path === '/data' && $method === 'GET') {
    $id = isset($_GET['id']) ? (string) $_GET['id'] : '';
    if ($id === '') {
        jsonResponse(['error' => 'query param id is required'], 400);
        return;
    }

    if (!$state['is_leader']) {
        $leaderId = (int) ($state['leader_id'] ?? 0);
        if ($leaderId > 0 && isset($peers[$leaderId])) {
            $resp = httpRequest($peers[$leaderId]['host'], $peers[$leaderId]['port'], '/data?id=' . rawurlencode($id));
            if ($resp !== null) {
                jsonResponse($resp);
                return;
            }
        }
        jsonResponse(['error' => 'leader is unavailable'], 503);
        return;
    }

    if (isset($state['data'][$id])) {
        jsonResponse(['ok' => true, 'leader_id' => $myId, 'record' => $state['data'][$id]]);
        return;
    }

    jsonResponse(['error' => 'not found'], 404);
    return;
}

if ($path === '/internal/local-get' && $method === 'GET') {
    $id = isset($_GET['id']) ? (string) $_GET['id'] : '';
    if ($id !== '' && isset($state['data'][$id])) {
        jsonResponse(['record' => $state['data'][$id]]);
        return;
    }
    jsonResponse(['error' => 'not found'], 404);
    return;
}

jsonResponse(['error' => 'not found'], 404);