<?php
/**
 * Turf Teams - End-to-End Test Suite: Match Archives, Start New Match & Player Hub
 * Simulates playing 2 full matches, verifying Start New Match keeps history,
 * Top Scorers rankings (ties, medals, G/M, OG exclusion, Own Goal Club),
 * History (head-to-head, squad snapshots, side-by-side timeline),
 * Admin goal editing/deletion with score recomputation, and typed-word RESET guard.
 */

$GLOBALS['TURF_SKIP_MATCH_DISPATCH'] = true;
$GLOBALS['TURF_SKIP_API_DISPATCH'] = true;

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../api/match_state.php';
require_once __DIR__ . '/../api.php';
require_once __DIR__ . '/../admin/api.php';

$pdo = getDb();
ensureDatabaseTeamSupport($pdo);
ensureMatchArchiveTables($pdo);
ensureMatchHistoryTables($pdo);

echo "==============================================================\n";
echo "   TURF TEAMS - ARCHIVE & PLAYER HUB END-TO-END TEST SUITE\n";
echo "==============================================================\n\n";

$pass = 0;
$fail = 0;

function check(bool $cond, string $msg, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        echo "  [PASS] {$msg}\n";
        $pass++;
    } else {
        echo "  [FAIL] {$msg}" . ($detail ? " -> {$detail}" : "") . "\n";
        $fail++;
    }
}

function callHandler(callable $fn): array {
    ob_start();
    $fn();
    $out = ob_get_clean();
    $decoded = json_decode($out, true);
    return is_array($decoded) ? $decoded : ['_raw' => $out];
}

// ------------------------------------------------------------------
// Step 0: Clean Slate Setup (2_teams mode, draw 18 players)
// ------------------------------------------------------------------
echo "--- Step 0: Reset & Perform Initial Balanced Draw ---\n";
$_POST = ['confirm' => 'RESET'];
$resetRes = callHandler(fn() => handleResetAll($pdo));
check(($resetRes['success'] ?? false) === true, "Initial RESET clears previous test archives");

$pdo->prepare("UPDATE settings SET setting_value = '2_teams' WHERE setting_key = 'team_mode'")->execute();
$drawResult = performTeamDraw($pdo, false);
check(($drawResult['success'] ?? false) === true, "Balanced draw succeeded for 18 players");

$rundaPlayers = $pdo->query("SELECT id, name, token FROM players WHERE team_id = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$makoPlayers  = $pdo->query("SELECT id, name, token FROM players WHERE team_id = 2 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

check(count($rundaPlayers) === 9 && count($makoPlayers) === 9, "9 Runda FC + 9 Makongeni FC players assigned");

$playerA = $rundaPlayers[0]; // Runda scorer
$playerD = $rundaPlayers[1]; // Second Runda scorer
$playerB = $makoPlayers[0];  // Makongeni scorer
$playerC = $makoPlayers[1];  // Makongeni Own-Goal player

// ------------------------------------------------------------------
// Step 1: Play Match 1 (Runda 3 - 1 Makongeni, including 1 OG)
// ------------------------------------------------------------------
echo "\n--- Step 1: Play Match 1 ---\n";
$_POST = [];
$startM1 = callHandler(fn() => handleStartMatch($pdo, []));
check(($startM1['success'] ?? false) === true && ($startM1['state'] ?? '') === 'live', "Match 1 started (state = live)");

$match1Id = (int)($startM1['active_match_id'] ?? 0);
check($match1Id > 0, "Match 1 created in matches table (id={$match1Id})");

$snapCount1 = (int)$pdo->query("SELECT COUNT(*) FROM match_players WHERE match_id = {$match1Id}")->fetchColumn();
check($snapCount1 === 18, "Match 1 snapshot stored 18 rows in match_players", "Got {$snapCount1}");

// Record goals for Match 1: Player A x2, Player B x1, Player C OG x1 (credited to Runda)
$r1 = callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerA['id'], 'is_own_goal' => false, 'match_minute' => 5, 'match_second' => 10]));
$r2 = callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerA['id'], 'is_own_goal' => false, 'match_minute' => 15, 'match_second' => 20]));
$r3 = callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerB['id'], 'is_own_goal' => false, 'match_minute' => 22, 'match_second' => 0]));
$r4 = callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerC['id'], 'is_own_goal' => true,  'match_minute' => 30, 'match_second' => 45]));

check(($r4['scores']['runda'] ?? -1) === 3 && ($r4['scores']['makongeni'] ?? -1) === 1, "Live score after Match 1 goals is Runda 3 - 1 Makongeni (OG credited to Runda)");

// End Match 1
$endM1 = callHandler(fn() => handleEndMatch($pdo));
check(($endM1['state'] ?? '') === 'finished', "Match 1 ended (state = finished)");

$m1Row = $pdo->query("SELECT * FROM matches WHERE id = {$match1Id}")->fetch(PDO::FETCH_ASSOC);
check((int)$m1Row['runda_score'] === 3 && (int)$m1Row['makongeni_score'] === 1 && $m1Row['winner'] === 'Runda FC' && $m1Row['status'] === 'finished',
    "Match 1 archived row reflects 3-1 win for Runda FC");

// ------------------------------------------------------------------
// Step 2: Start New Match (Verify Match 1 Preserved!)
// ------------------------------------------------------------------
echo "\n--- Step 2: Start New Match (Preserves Match 1 History) ---\n";
$newMatchRes = callHandler(fn() => handleResetMatch($pdo, []));
check(($newMatchRes['state'] ?? '') === 'setup', "Scoreboard reset to 'setup' for Match 2");
check(($newMatchRes['scores']['runda'] ?? -1) === 0 && ($newMatchRes['scores']['makongeni'] ?? -1) === 0, "Live scores cleared to 0-0 for Match 2");

$stillMatches = (int)$pdo->query("SELECT COUNT(*) FROM matches WHERE status = 'finished'")->fetchColumn();
$stillGoals1  = (int)$pdo->query("SELECT COUNT(*) FROM goals WHERE match_id = {$match1Id}")->fetchColumn();
check($stillMatches === 1 && $stillGoals1 === 4, "Start New Match preserved Match 1 & its 4 goals in database");

// Verify Player Hub Live tab falls back to last match when not live
$viewerA = authenticatePlayerToken($pdo, $playerA['token']);
$liveFallback = callHandler(fn() => handleLive($pdo, $viewerA));
check(($liveFallback['is_live'] ?? true) === false && !empty($liveFallback['last_match']) && (int)$liveFallback['last_match']['id'] === $match1Id,
    "Live tab falls back to last finished match (#{$match1Id}) when no match is live");

// ------------------------------------------------------------------
// Step 3: Play Match 2 (Makongeni 2 - 2 Runda -> Draw)
// ------------------------------------------------------------------
echo "\n--- Step 3: Play Match 2 ---\n";
$startM2 = callHandler(fn() => handleStartMatch($pdo, []));
$match2Id = (int)($startM2['active_match_id'] ?? 0);
check($match2Id > $match1Id, "Match 2 created with new ID ({$match2Id} > {$match1Id})");

callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerB['id'], 'is_own_goal' => false, 'match_minute' => 10, 'match_second' => 0]));
callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerD['id'], 'is_own_goal' => false, 'match_minute' => 18, 'match_second' => 30]));
$gDelTarget = callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerD['id'], 'is_own_goal' => false, 'match_minute' => 35, 'match_second' => 0]));
$goalToDeleteId = (int)($gDelTarget['new_goal_id'] ?? 0);
callHandler(fn() => handleRecordGoal($pdo, ['player_id' => $playerB['id'], 'is_own_goal' => false, 'match_minute' => 40, 'match_second' => 15]));

// Verify Live tab feed ordering (newest first) while Match 2 is live
$liveFeed = callHandler(fn() => handleLive($pdo, $viewerA));
check(($liveFeed['is_live'] ?? false) === true && count($liveFeed['goals_feed'] ?? []) === 4 && (int)$liveFeed['goals_feed'][0]['match_minute'] === 40,
    "Live tab shows LIVE status and newest goal first (40')");

// End Match 2
$endM2 = callHandler(fn() => handleEndMatch($pdo));
$m2Row = $pdo->query("SELECT * FROM matches WHERE id = {$match2Id}")->fetch(PDO::FETCH_ASSOC);
check((int)$m2Row['runda_score'] === 2 && (int)$m2Row['makongeni_score'] === 2 && $m2Row['winner'] === 'Draw',
    "Match 2 ended 2-2 Draw");

// ------------------------------------------------------------------
// Step 4: Verify Player Hub (My Team, Top Scorers, History)
// ------------------------------------------------------------------
echo "\n--- Step 4: Verify Player Hub Endpoints ---\n";

// 4a. My Team personal stats for Player A (2 goals, 2 matches, 1 win, 50% win rate, NO tier leaked)
$statusA = callHandler(fn() => handleStatus($pdo, $viewerA));
check(($statusA['player']['stats']['goals'] ?? -1) === 2, "Player A stats show 2 goals");
check(($statusA['player']['stats']['matches'] ?? -1) === 2, "Player A stats show 2 matches played");
check((float)($statusA['player']['stats']['win_rate'] ?? -1) === 50.0, "Player A stats show 50% win rate (1 win / 2 finished)");
check(!isset($statusA['player']['tier']), "Player tier is strictly omitted from My Team response");

// 4b. Top Scorers (All Time)
$_GET = ['scope' => 'all_time'];
$topAll = callHandler(fn() => handleTopScorers($pdo, $viewerA, []));
$scorers = $topAll['scorers'] ?? [];
$rank1 = $scorers[0] ?? null;
$rank2a = $scorers[1] ?? null;
$rank2b = $scorers[2] ?? null;

check($rank1 && (int)$rank1['id'] === (int)$playerB['id'] && (int)$rank1['goals'] === 3 && (int)$rank1['rank'] === 1 && $rank1['medal'] === '🥇',
    "Top Scorers #1 is {$playerB['name']} with 3 goals and gold medal");
check($rank2a && $rank2b && (int)$rank2a['goals'] === 2 && (int)$rank2b['goals'] === 2 && (int)$rank2a['rank'] === 2 && (int)$rank2b['rank'] === 2 && $rank2a['medal'] === '🥈' && $rank2b['medal'] === '🥈',
    "Tied 2nd place players ({$playerA['name']} & {$playerD['name']}) share Rank 2 and silver medal");

// Check Own Goal exclusion & Own Goal Club
$ogClub = $topAll['own_goal_club'] ?? [];
check(count($ogClub) === 1 && (int)$ogClub[0]['id'] === (int)$playerC['id'] && (int)$ogClub[0]['own_goals'] === 1,
    "Own Goal Club lists {$playerC['name']} with 1 OG (excluded from scorers tally)");

// 4c. Top Scorers (Last Match)
$_GET = ['scope' => 'last_match'];
$topLast = callHandler(fn() => handleTopScorers($pdo, $viewerA, []));
$lastScorers = $topLast['scorers'] ?? [];
check((int)($lastScorers[0]['goals'] ?? 0) === 2 && (int)($lastScorers[1]['goals'] ?? 0) === 2 && (int)($lastScorers[0]['rank'] ?? 0) === 1 && (int)($lastScorers[1]['rank'] ?? 0) === 1,
    "Last Match scope ranks Match 2 scorers (2 goals each) at Rank 1");

// 4d. History & Head-to-Head
$hist = callHandler(fn() => handleHistory($pdo, $viewerA));
$h2h = $hist['head_to_head'] ?? [];
check((int)($h2h['total_matches'] ?? 0) === 2 && (int)($h2h['runda_wins'] ?? 0) === 1 && (int)($h2h['makongeni_wins'] ?? 0) === 0 && (int)($h2h['draws'] ?? 0) === 1 && (int)($h2h['total_goals'] ?? 0) === 8,
    "Head-to-Head accurately shows 2 matches, 1 Runda win, 0 Mako wins, 1 draw, 8 total goals");
check(count($hist['matches'] ?? []) === 2 && count($hist['matches'][0]['squads']['runda'] ?? []) === 9 && count($hist['matches'][0]['timeline']['makongeni'] ?? []) === 2,
    "History match cards include 9-player squad snapshots and side-by-side timelines");

// ------------------------------------------------------------------
// Step 5: Admin Matches Goal Edit / Delete & Next Match Date
// ------------------------------------------------------------------
echo "\n--- Step 5: Verify Admin Goal Editor & Recompute ---\n";
$_POST = ['next_match_date' => 'Saturday 8:00 AM'];
$nextRes = callHandler(fn() => handleAdminSetNextMatch($pdo));
check(($nextRes['success'] ?? false) === true, "Admin set next_match_date");

$liveWithNext = callHandler(fn() => handleLive($pdo, $viewerA));
check(($liveWithNext['next_match_date'] ?? '') === 'Saturday 8:00 AM', "Live tab returns updated next_match_date");

// Edit a goal time in Match 2
$_POST = ['goal_id' => $goalToDeleteId, 'match_minute' => 37, 'match_second' => 12];
$editRes = callHandler(fn() => handleAdminMatchEditGoal($pdo));
check(($editRes['success'] ?? false) === true, "Admin edited archived goal minute to 37'");

// Delete Runda goal in Match 2 -> should recompute Match 2 to Runda 1 - 2 Makongeni (Makongeni FC win!)
$_POST = ['goal_id' => $goalToDeleteId];
$delRes = callHandler(fn() => handleAdminMatchDeleteGoal($pdo));
check(($delRes['success'] ?? false) === true && ($delRes['scores']['runda_score'] ?? -1) === 1 && ($delRes['scores']['makongeni_score'] ?? -1) === 2 && ($delRes['scores']['winner'] ?? '') === 'Makongeni FC',
    "Admin deleted goal in Match 2 and recomputed score to 1-2 (Makongeni FC win)");

// Confirm Head-to-Head updated automatically
$histAfterDel = callHandler(fn() => handleHistory($pdo, $viewerA));
$h2hAfter = $histAfterDel['head_to_head'] ?? [];
check((int)($h2hAfter['runda_wins'] ?? 0) === 1 && (int)($h2hAfter['makongeni_wins'] ?? 0) === 1 && (int)($h2hAfter['draws'] ?? 0) === 0,
    "Head-to-Head updated to 1 Runda win, 1 Makongeni win, 0 draws after goal deletion");

// ------------------------------------------------------------------
// Step 6: Typed-Word RESET Guard
// ------------------------------------------------------------------
echo "\n--- Step 6: Verify Typed-Word 'RESET' Confirmation ---\n";
$_POST = ['confirm' => 'wrong'];
$badReset = callHandler(fn() => handleResetAll($pdo));
check(($badReset['success'] ?? true) === false, "reset_all rejected when confirm != 'RESET'");
$matchesSurvive = (int)$pdo->query("SELECT COUNT(*) FROM matches")->fetchColumn();
check($matchesSurvive === 2, "Matches preserved when typed-word confirmation fails");

$_POST = ['confirm' => 'RESET'];
$goodReset = callHandler(fn() => handleResetAll($pdo));
check(($goodReset['success'] ?? false) === true, "reset_all succeeded when confirm === 'RESET'");
$matchesWiped = (int)$pdo->query("SELECT COUNT(*) FROM matches")->fetchColumn();
$playersCount = (int)$pdo->query("SELECT COUNT(*) FROM players")->fetchColumn();
check($matchesWiped === 0 && $playersCount === 18, "Full RESET wiped match history while preserving 18 player profiles");

echo "\n==============================================================\n";
echo " RESULT: {$pass} Passed, {$fail} Failed\n";
echo "==============================================================\n";

if ($fail > 0) exit(1);
