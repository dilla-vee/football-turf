<?php
/**
 * Turf Teams - 3-Team (6v6v6) Balanced Draw & Swap Test Suite
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../config.php';

$pdo = getDb();
ensureDatabaseTeamSupport($pdo);
ensureDrawSettings($pdo);

$passed = 0;
$failed = 0;

function assertTest(bool $condition, string $label): void {
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] {$label}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$label}\n";
        $failed++;
    }
}

echo "========================================================\n";
echo " TURF TEAMS - 3-TEAM (6v6v6) DRAW TEST SUITE\n";
echo "========================================================\n\n";

// Setup: Switch to 3_teams mode & reset
$pdo->exec("UPDATE settings SET setting_value = '3_teams' WHERE setting_key = 'team_mode'");
$pdo->exec("UPDATE match_state SET state = 'setup', started_at = NULL, ended_at = NULL WHERE id = 1");
performResetTeams($pdo);

// 1. Verify Mode & Caps
$mode = getTeamMode($pdo);
$caps = getTeamCaps($mode);
assertTest($mode === '3_teams', "Active mode is 3_teams");
assertTest($caps['team_count'] === 3, "Caps team_count is 3");
assertTest($caps['max_team_size'] === 6, "Caps max_team_size is 6");

// 2. Verify canDrawTeams in 3_teams mode
$reason = '';
$canDraw = canDrawTeams($pdo, $reason);
assertTest($canDraw === true, "canDrawTeams is true in 3_teams setup mode");

// 3. Run 20 Consecutive Balanced Draws in 3_teams Mode
echo "\n--- Test: 20 Consecutive Draws in 3-Teams (6v6v6) Mode ---\n";
$allDrawsValid = true;

for ($i = 1; $i <= 20; $i++) {
    $result = performTeamDraw($pdo, $i > 1);
    $teams = $result['teams'];

    if (count($teams) !== 3) {
        $allDrawsValid = false;
        break;
    }

    $t1Count = $teams[0]['total'];
    $t2Count = $teams[1]['total'];
    $t3Count = $teams[2]['total'];

    if ($t1Count !== 6 || $t2Count !== 6 || $t3Count !== 6) {
        $allDrawsValid = false;
        echo "    Draw {$i} failed team counts: {$t1Count}, {$t2Count}, {$t3Count}\n";
        break;
    }

    $skilledCounts = [
        count($teams[0]['skilled']),
        count($teams[1]['skilled']),
        count($teams[2]['skilled'])
    ];
    sort($skilledCounts);

    if ($skilledCounts !== [2, 3, 3]) {
        $allDrawsValid = false;
        echo "    Draw {$i} failed skilled distribution: " . implode(',', $skilledCounts) . "\n";
        break;
    }

    $regularCounts = [
        count($teams[0]['regular']),
        count($teams[1]['regular']),
        count($teams[2]['regular'])
    ];
    sort($regularCounts);

    if ($regularCounts !== [3, 3, 4]) {
        $allDrawsValid = false;
        echo "    Draw {$i} failed regular distribution: " . implode(',', $regularCounts) . "\n";
        break;
    }
}

assertTest($allDrawsValid, "All 20 draws in 3-teams mode produced exactly 6 players per team with [2, 3, 3] skilled and [3, 3, 4] regular balance");

// 4. Test 3-way Swap (e.g. Team 1 and Team 3)
echo "\n--- Test: Swapping Players Across 3 Teams ---\n";
// Find a skilled player on Team 1 and a skilled player on Team 3
$p1 = $pdo->query("SELECT id, name, tier, team_id FROM players WHERE team_id = 1 AND tier = 'skilled' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$p3 = $pdo->query("SELECT id, name, tier, team_id FROM players WHERE team_id = 3 AND tier = 'skilled' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$swapResult = performSwapPlayers($pdo, (int)$p1['id'], (int)$p3['id']);
assertTest($swapResult['success'] === true, "Swapped {$p1['name']} (Team 1) with {$p3['name']} (Team 3) successfully");

// Verify Team 1 and Team 3 still have 6 players each
$t1CountAfter = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 1")->fetchColumn();
$t3CountAfter = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE team_id = 3")->fetchColumn();
assertTest($t1CountAfter === 6 && $t3CountAfter === 6, "Team 1 and Team 3 both remain at exactly 6 players after swap");

// 5. Test Cross-tier Swap Rejection
$pRegular = $pdo->query("SELECT id, name, tier FROM players WHERE team_id = 2 AND tier = 'regular' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$crossTierBlocked = false;
try {
    performSwapPlayers($pdo, (int)$p1['id'], (int)$pRegular['id']);
} catch (Throwable $e) {
    $crossTierBlocked = true;
}
assertTest($crossTierBlocked, "Cross-tier swap between Skilled and Regular is strictly rejected in 3-teams mode");

// 6. Test Switch back to 2_teams mode
echo "\n--- Test: Switch Back to 2-Teams (9v9) Mode ---\n";
$pdo->exec("UPDATE settings SET setting_value = '2_teams' WHERE setting_key = 'team_mode'");
performResetTeams($pdo);
$draw2 = performTeamDraw($pdo, false);
assertTest(count($draw2['teams']) === 2, "Draw in 2-teams mode produces exactly 2 teams");
assertTest($draw2['teams'][0]['total'] === 9 && $draw2['teams'][1]['total'] === 9, "Both teams have exactly 9 players in 2-teams mode");
assertTest(count($draw2['teams'][0]['skilled']) === 4 && count($draw2['teams'][1]['skilled']) === 4, "Both teams have exactly 4 skilled players in 2-teams mode");

// Cleanup: Reset to setup state
performResetTeams($pdo);

echo "\n========================================================\n";
echo " TEST SUITE COMPLETE: {$passed} Passed, {$failed} Failed\n";
echo "========================================================\n";
