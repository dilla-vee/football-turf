<?php
/**
 * Turf Teams - Test Player API Endpoint & Privacy Guards
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';

$pdo = getDb();
$pass = 0;
$fail = 0;

function check(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) {
        echo "  [PASS] {$msg}\n";
        $pass++;
    } else {
        echo "  [FAIL] {$msg}\n";
        $fail++;
    }
}

echo "\n--- Testing Player API Security & Privacy ---\n";

// Get Jimmy's token
$jimmy = $pdo->query("SELECT token FROM players WHERE name = 'Jimmy' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$token = $jimmy['token'];

// 1. Test status endpoint
$_GET = ['action' => 'status', 't' => $token];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
require __DIR__ . '/../api.php';
$output = ob_get_clean();

$json = json_decode($output, true);
check($json !== null && ($json['success'] ?? false) === true, "Status returns JSON success");
check(isset($json['teams_drawn']), "Status includes teams_drawn flag");
check(isset($json['player']), "Status includes player object");
check(!isset($json['player']['tier']), "CRITICAL: Player tier is NOT leaked in status response");

if (isset($json['teams'])) {
    $hasTierInRoster = false;
    foreach ($json['teams'] as $team) {
        if (!empty($team['roster'])) {
            foreach ($team['roster'] as $r) {
                if (isset($r['tier'])) {
                    $hasTierInRoster = true;
                }
            }
        }
    }
    check(!$hasTierInRoster, "CRITICAL: No player tiers leaked in team rosters");
}

// 2. Test pick endpoint is blocked (HTTP 403)
$_GET = ['action' => 'pick'];
$_SERVER['REQUEST_METHOD'] = 'POST';
ob_start();
handlePick($pdo, ['t' => $token, 'team_id' => 1]);
$pickOutput = ob_get_clean();
$pickJson = json_decode($pickOutput, true);

check(http_response_code() === 403, "Pick endpoint returns HTTP 403 Forbidden");
check(($pickJson['success'] ?? true) === false, "Pick endpoint success is false");

echo "\nResult: {$pass} Passed, {$fail} Failed\n";
if ($fail > 0) exit(1);
