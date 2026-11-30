<?php
/**
 * Turf Teams - Automated Test Suite: Balanced Draw Engine, Redraw, Swap & Security
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';

echo "========================================================\n";
echo " TURF TEAMS - BALANCED DRAW & SECURITY TEST SUITE\n";
echo "========================================================\n\n";

$pdo = getDb();
$passCount = 0;
$failCount = 0;

function assertCondition(bool $condition, string $testName, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        echo "  [PASS] {$testName}\n";
        $passCount++;
    } else {
        echo "  [FAIL] {$testName}" . ($details ? " - {$details}" : "") . "\n";
        $failCount++;
    }
}

// Ensure database clean setup state
$pdo->exec("UPDATE match_state SET state = 'setup', started_at = NULL, ended_at = NULL WHERE id = 1");
performResetTeams($pdo);

// ----------------------------------------------------
// Test 1: Verify Initial Player Counts & Seed
// ----------------------------------------------------
echo "\n--- Test 1: Verify Initial 18 Players (8 Skilled + 10 Regular) ---\n";
$totalPlayers = (int)$pdo->query("SELECT COUNT(*) FROM players")->fetchColumn();
$skilledPlayers = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE tier = 'skilled'")->fetchColumn();
$regularPlayers = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE tier = 'regular'")->fetchColumn();

assertCondition($totalPlayers === 18, "Total players is exactly 18", "Got {$totalPlayers}");
assertCondition($skilledPlayers === 8, "Skilled players is exactly 8", "Got {$skilledPlayers}");
assertCondition($regularPlayers === 10, "Regular players is exactly 10", "Got {$regularPlayers}");

// ----------------------------------------------------
// Test 2: canDrawTeams condition checks
// ----------------------------------------------------
echo "\n--- Test 2: canDrawTeams Condition Checks ---\n";
$reason = '';
$canDraw = canDrawTeams($pdo, $reason);
assertCondition($canDraw === true, "canDrawTeams returns true in initial setup state", "Reason: {$reason}");

// Set match state to live temporarily
$pdo->exec("UPDATE match_state SET state = 'live' WHERE id = 1");
$canDrawLive = canDrawTeams($pdo, $reason);
assertCondition($canDrawLive === false, "canDrawTeams returns false when match is live", "Reason: {$reason}");
// Restore to setup
$pdo->exec("UPDATE match_state SET state = 'setup' WHERE id = 1");

// ----------------------------------------------------
// Test 3: Unbiased Fisher-Yates Shuffle
// ----------------------------------------------------
echo "\n--- Test 3: Fisher-Yates Unbiased Shuffle ---\n";
$sample = [1, 2, 3, 4, 5, 6, 7, 8];
$shuffled = $sample;
fisherYatesShuffle($shuffled);
assertCondition(count($shuffled) === 8, "Shuffle preserves all elements");
assertCondition(sort($shuffled) && $shuffled === $sample, "All elements intact after shuffle");

// ----------------------------------------------------
// Test 4: Run 20 Consecutive Balanced Random Draws
// ----------------------------------------------------
echo "\n--- Test 4: Run 20 Consecutive Balanced Draws (Confirm 4 Skilled + 5 Regular every time) ---\n";
$drawsPassed = 0;
$drawCount = 20;

for ($i = 1; $i <= $drawCount; $i++) {
    // If not first draw, perform redraw
    $isRedraw = ($i > 1);
    $result = performTeamDraw($pdo, $isRedraw);

    // Verify database rows directly
    $t1Skilled = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 1 AND tier = 'skilled'")->fetchColumn();
    $t1Regular = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 1 AND tier = 'regular'")->fetchColumn();
    $t1Total = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 1")->fetchColumn();

    $t2Skilled = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 2 AND tier = 'skilled'")->fetchColumn();
    $t2Regular = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 2 AND tier = 'regular'")->fetchColumn();
    $t2Total = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 2")->fetchColumn();

    $unassigned = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id IS NULL")->fetchColumn();

    $isBalanced = ($t1Skilled === 4 && $t1Regular === 5 && $t1Total === 9 &&
                   $t2Skilled === 4 && $t2Regular === 5 && $t2Total === 9 &&
                   $unassigned === 0);

    if ($isBalanced) {
        $drawsPassed++;
    } else {
        echo "    Draw #{$i} mismatch: Runda({$t1Skilled}S, {$t1Regular}R, {$t1Total}T), Makongeni({$t2Skilled}S, {$t2Regular}R, {$t2Total}T), Unassigned: {$unassigned}\n";
    }
}

assertCondition($drawsPassed === $drawCount, "All {$drawCount} draws produced exactly 4 Skilled + 5 Regular per team (9 total)");

$drawState = getDrawState($pdo);
assertCondition($drawState['teams_drawn'] === true, "teams_drawn is true after draw");
assertCondition($drawState['redraw_count'] === ($drawCount - 1), "redraw_count is " . ($drawCount - 1), "Got " . $drawState['redraw_count']);

// ----------------------------------------------------
// Test 5: Player Swap Validation
// ----------------------------------------------------
echo "\n--- Test 5: Player Swap Validation (Same-tier vs Cross-tier) ---\n";
// Find a skilled player on Team 1 and a skilled player on Team 2
$s1 = $pdo->query("SELECT id, name, tier FROM players WHERE team_id = 1 AND tier = 'skilled' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$s2 = $pdo->query("SELECT id, name, tier FROM players WHERE team_id = 2 AND tier = 'skilled' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

// Find a regular player on Team 2
$r2 = $pdo->query("SELECT id, name, tier FROM players WHERE team_id = 2 AND tier = 'regular' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

// 5a: Same-tier swap (Skilled ↔ Skilled)
$swapResult = performSwapPlayers($pdo, (int)$s1['id'], (int)$s2['id']);
assertCondition($swapResult['success'] === true, "Same-tier swap (Skilled ↔ Skilled) succeeds: {$s1['name']} ↔ {$s2['name']}");

// Re-verify balance after swap
$t1S_after = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 1 AND tier = 'skilled'")->fetchColumn();
$t1R_after = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 1 AND tier = 'regular'")->fetchColumn();
assertCondition($t1S_after === 4 && $t1R_after === 5, "4 Skilled + 5 Regular balance maintained after same-tier swap");

// 5b: Cross-tier swap (Skilled ↔ Regular) MUST fail
$crossTierFailed = false;
try {
    performSwapPlayers($pdo, (int)$s1['id'], (int)$r2['id']);
} catch (Throwable $e) {
    $crossTierFailed = true;
    echo "    (Caught expected exception for cross-tier swap: " . $e->getMessage() . ")\n";
}
assertCondition($crossTierFailed === true, "Cross-tier swap (Skilled ↔ Regular) is strictly rejected by server");

// 5c: Same-team swap MUST fail
$s1_now = $pdo->query("SELECT id FROM players WHERE team_id = 2 AND tier = 'skilled' LIMIT 1")->fetchColumn();
$s2_now = $pdo->query("SELECT id FROM players WHERE team_id = 2 AND tier = 'skilled' AND id != {$s1_now} LIMIT 1")->fetchColumn();
$sameTeamFailed = false;
try {
    performSwapPlayers($pdo, (int)$s1_now, (int)$s2_now);
} catch (Throwable $e) {
    $sameTeamFailed = true;
}
assertCondition($sameTeamFailed === true, "Same-team swap is strictly rejected by server");

// ----------------------------------------------------
// Test 6: Reset Teams
// ----------------------------------------------------
echo "\n--- Test 6: Reset Teams ---\n";
performResetTeams($pdo);
$unassignedAfterReset = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id IS NULL")->fetchColumn();
$drawStateAfterReset = getDrawState($pdo);

assertCondition($unassignedAfterReset === 18, "All 18 players unassigned after reset");
assertCondition($drawStateAfterReset['teams_drawn'] === false, "teams_drawn is false after reset");
assertCondition($drawStateAfterReset['redraw_count'] === 0, "redraw_count is 0 after reset");

// ----------------------------------------------------
// Test 7: Match Flow Interlock (Cannot start before draw)
// ----------------------------------------------------
echo "\n--- Test 7: Match Flow Interlock ---\n";
require_once __DIR__ . '/../api/match_state.php';
$payloadBefore = buildMatchPayload($pdo);
assertCondition($payloadBefore['can_start'] === false, "Match cannot start before draw (can_start is false)");

// Perform draw
performTeamDraw($pdo, false);
$payloadAfter = buildMatchPayload($pdo);
assertCondition($payloadAfter['can_start'] === true, "Match can start after draw (can_start is true)");

// Start match
$startResult = [];
$pdo->beginTransaction();
$pdo->exec("UPDATE match_state SET state = 'live', started_at = NOW(), ended_at = NULL WHERE id = 1");
$pdo->commit();

// When match is live, Redraw Teams must throw exception
$redrawWhileLiveFailed = false;
try {
    performTeamDraw($pdo, true);
} catch (Throwable $e) {
    $redrawWhileLiveFailed = true;
}
assertCondition($redrawWhileLiveFailed === true, "Redraw is blocked when match is live");

// When match is live, Swap Players must throw exception
$swapWhileLiveFailed = false;
try {
    performSwapPlayers($pdo, 1, 2);
} catch (Throwable $e) {
    $swapWhileLiveFailed = true;
}
assertCondition($swapWhileLiveFailed === true, "Swap is blocked when match is live");

// Restore match to setup and reset
$pdo->exec("UPDATE match_state SET state = 'setup', started_at = NULL, ended_at = NULL WHERE id = 1");
performResetTeams($pdo);

// ----------------------------------------------------
// Summary
// ----------------------------------------------------
echo "\n========================================================\n";
echo " TEST SUITE COMPLETE: {$passCount} Passed, {$failCount} Failed\n";
echo "========================================================\n";

if ($failCount > 0) {
    exit(1);
}
