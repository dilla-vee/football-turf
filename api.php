<?php
/**
 * Turf Teams - Player Hub API Endpoint
 * Provides token-authenticated, read-only data for the Player Hub:
 * 1. My Team (squad assignments, draw status, personal player stats)
 * 2. Live (live scoreboard, synced timer, live goal feed, last match fallback, next match date)
 * 3. Top Scorers (leaderboard with medals, tied ranks, G/M ratio, personal highlight, scope toggle, own goal club)
 * 4. History (head-to-head summary, match cards, squad snapshots, side-by-side goal timeline)
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
$GLOBALS['TURF_SKIP_MATCH_DISPATCH'] = true;
require_once __DIR__ . '/api/match_state.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
}

/**
 * Authenticate player via URL token.
 */
function authenticatePlayerToken(PDO $pdo, ?string $token): ?array {
    $cleanToken = trim($token ?? '');
    if (empty($cleanToken)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT id, name, team_id, tier, picked_at FROM players WHERE token = ? LIMIT 1");
    $stmt->execute([$cleanToken]);
    $player = $stmt->fetch(PDO::FETCH_ASSOC);
    return $player ?: null;
}

/**
 * Tab 1: My Team
 * Returns viewer player details, personal stats (goals, matches, win rate),
 * draw status, and squad rosters (names only, no skill tier badges).
 */
function handleStatus(PDO $pdo, array $viewer): void {
    ensureDatabaseTeamSupport($pdo);
    ensureDrawSettings($pdo);
    ensureMatchArchiveTables($pdo);

    $viewerId = (int)$viewer['id'];
    $drawState = getDrawState($pdo);
    $teamMode = getTeamMode($pdo);
    $caps = getTeamCaps($teamMode);

    // Calculate Personal Stats for the viewer
    // 1. Total goals (excluding own goals)
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $ogFalse = ($driver === 'pgsql') ? 'is_own_goal = FALSE' : 'is_own_goal = 0';

    $goalsStmt = $pdo->prepare("SELECT COUNT(*) FROM goals WHERE player_id = ? AND {$ogFalse}");
    $goalsStmt->execute([$viewerId]);
    $personalGoals = (int)$goalsStmt->fetchColumn();

    // 2. Matches played (distinct finished or live matches from match_players)
    $matchesStmt = $pdo->prepare("SELECT COUNT(DISTINCT match_id) FROM match_players WHERE player_id = ?");
    $matchesStmt->execute([$viewerId]);
    $matchesPlayed = (int)$matchesStmt->fetchColumn();

    // 3. Wins & Win rate
    $winsStmt = $pdo->prepare("
        SELECT m.winner, t.name AS team_name 
        FROM match_players mp 
        JOIN matches m ON mp.match_id = m.id 
        JOIN teams t ON mp.team_id = t.id 
        WHERE mp.player_id = ? AND m.status = 'finished'
    ");
    $winsStmt->execute([$viewerId]);
    $finishedMatches = $winsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $winsCount = 0;
    foreach ($finishedMatches as $fm) {
        if (!empty($fm['winner']) && strcasecmp(trim($fm['winner']), trim($fm['team_name'])) === 0) {
            $winsCount++;
        }
    }
    $finishedCount = count($finishedMatches);
    $winRate = ($finishedCount > 0) ? round(($winsCount / $finishedCount) * 100, 1) : 0.0;

    // Check if match is currently live
    $isLive = false;
    try {
        $stStmt = $pdo->query("SELECT state FROM match_state WHERE id = 1 LIMIT 1");
        $isLive = (($stStmt ? $stStmt->fetchColumn() : '') === 'live');
    } catch (Throwable $e) {}

    // Fetch active teams & squads (names ONLY, never tier badges)
    $teamsStmt = $pdo->prepare("SELECT id, name FROM teams ORDER BY id ASC LIMIT ?");
    $teamsStmt->bindValue(1, $caps['team_count'], PDO::PARAM_INT);
    $teamsStmt->execute();
    $teams = $teamsStmt->fetchAll(PDO::FETCH_ASSOC);

    $pickedTeamName = null;
    $teamsData = [];

    foreach ($teams as $team) {
        $teamId = (int)$team['id'];
        $teamName = $team['name'];

        if ($viewer['team_id'] !== null && (int)$viewer['team_id'] === $teamId) {
            $pickedTeamName = $teamName;
        }

        $rosterStmt = $pdo->prepare("SELECT id, name FROM players WHERE team_id = ? ORDER BY name ASC");
        $rosterStmt->execute([$teamId]);
        $rosterRows = $rosterStmt->fetchAll(PDO::FETCH_ASSOC);

        $roster = [];
        foreach ($rosterRows as $row) {
            $isYou = ((int)$row['id'] === $viewerId);
            $roster[] = [
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'is_you' => $isYou
            ];
        }

        $teamsData[] = [
            'id' => $teamId,
            'name' => $teamName,
            'total_players' => count($roster),
            'roster' => $roster
        ];
    }

    echo json_encode([
        'success' => true,
        'team_mode' => $teamMode,
        'team_caps' => $caps,
        'teams_drawn' => $drawState['teams_drawn'],
        'drawn_at' => $drawState['drawn_at'],
        'is_live' => $isLive,
        'player' => [
            'id' => $viewerId,
            'name' => $viewer['name'],
            'team_id' => $viewer['team_id'] !== null ? (int)$viewer['team_id'] : null,
            'team_name' => $pickedTeamName,
            'has_picked' => ($viewer['team_id'] !== null),
            'stats' => [
                'goals' => $personalGoals,
                'matches' => $matchesPlayed,
                'wins' => $winsCount,
                'win_rate' => $winRate
            ]
        ],
        'teams' => $teamsData
    ]);
}

/**
 * Tab 2: Live
 * Returns live match status, server clock, live goal feed (newest first, OG tagged),
 * fallback to the last match result if not live, and next match date.
 */
function handleLive(PDO $pdo, array $viewer): void {
    ensureMatchArchiveTables($pdo);
    $matchPayload = buildMatchPayload($pdo);

    // If match is not currently live, fetch the most recent finished match for fallback
    $lastMatch = null;
    if (($matchPayload['state'] ?? 'setup') !== 'live') {
        $stmtLast = $pdo->query("SELECT * FROM matches WHERE status = 'finished' ORDER BY id DESC LIMIT 1");
        $rowLast = $stmtLast ? $stmtLast->fetch(PDO::FETCH_ASSOC) : null;
        if ($rowLast) {
            $durationSec = (int)$rowLast['duration_seconds'];
            $lastMatch = [
                'id' => (int)$rowLast['id'],
                'played_on' => $rowLast['played_on'],
                'played_on_formatted' => date('M j, Y', strtotime($rowLast['played_on'])),
                'duration_seconds' => $durationSec,
                'duration_formatted' => sprintf("%02d:%02d", floor($durationSec / 60), $durationSec % 60),
                'runda_score' => (int)$rowLast['runda_score'],
                'makongeni_score' => (int)$rowLast['makongeni_score'],
                'winner' => $rowLast['winner'],
                'team_mode' => $rowLast['team_mode']
            ];
        }
    }

    // Next match date from settings
    $stmtNext = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'next_match_date' LIMIT 1");
    $stmtNext->execute();
    $nextMatchDate = $stmtNext->fetchColumn() ?: '';

    // Reverse goals so newest is first in the live feed
    $goals = $matchPayload['goals'] ?? [];
    $feedGoals = array_reverse($goals);

    echo json_encode([
        'success' => true,
        'state' => $matchPayload['state'] ?? 'setup',
        'is_live' => (($matchPayload['state'] ?? 'setup') === 'live'),
        'server_time' => $matchPayload['server_time'] ?? time(),
        'started_at' => $matchPayload['started_at'] ?? null,
        'started_at_ts' => $matchPayload['started_at_ts'] ?? null,
        'ended_at' => $matchPayload['ended_at'] ?? null,
        'elapsed_seconds' => $matchPayload['elapsed_seconds'] ?? 0,
        'elapsed_formatted' => $matchPayload['elapsed_formatted'] ?? '00:00',
        'scores' => $matchPayload['scores'] ?? ['runda' => 0, 'makongeni' => 0],
        'teams' => $matchPayload['teams'] ?? [],
        'goals_feed' => $feedGoals,
        'last_match' => $lastMatch,
        'next_match_date' => $nextMatchDate
    ]);
}

/**
 * Tab 3: Top Scorers
 * Returns leaderboard ranked by total goals (excluding own goals),
 * matches played, goals per match (G/M). Ties share rank, top 3 get medals,
 * viewer row is highlighted. Supports scope='all_time' (default) and scope='last_match'.
 * Also returns small "Own Goal Club" list.
 */
function handleTopScorers(PDO $pdo, array $viewer, array $jsonInput): void {
    ensureMatchArchiveTables($pdo);
    $viewerId = (int)$viewer['id'];
    $scope = trim($_GET['scope'] ?? ($jsonInput['scope'] ?? 'all_time'));
    if ($scope !== 'last_match') {
        $scope = 'all_time';
    }

    $targetMatchId = null;
    if ($scope === 'last_match') {
        $activeMatchId = getActiveMatchId($pdo);
        if ($activeMatchId) {
            $targetMatchId = $activeMatchId;
        } else {
            $lastMatchStmt = $pdo->query("SELECT id FROM matches WHERE status = 'finished' ORDER BY id DESC LIMIT 1");
            $targetMatchId = $lastMatchStmt ? (int)$lastMatchStmt->fetchColumn() : null;
        }
    }

    // 1. Fetch all players
    $allPlayers = $pdo->query("SELECT id, name FROM players ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    // 2. Fetch goals by player (excluding own goals)
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $ogFalse = ($driver === 'pgsql') ? 'is_own_goal = FALSE' : 'is_own_goal = 0';
    $ogTrue  = ($driver === 'pgsql') ? 'g.is_own_goal = TRUE' : 'g.is_own_goal = 1';

    $goalsByPlayer = [];
    if ($scope === 'last_match') {
        if ($targetMatchId) {
            $stmtGoals = $pdo->prepare("SELECT player_id, COUNT(*) as goals FROM goals WHERE {$ogFalse} AND match_id = ? GROUP BY player_id");
            $stmtGoals->execute([$targetMatchId]);
            while ($r = $stmtGoals->fetch(PDO::FETCH_ASSOC)) {
                $goalsByPlayer[(int)$r['player_id']] = (int)$r['goals'];
            }
        }
    } else {
        $stmtGoals = $pdo->query("SELECT player_id, COUNT(*) as goals FROM goals WHERE {$ogFalse} GROUP BY player_id");
        while ($r = $stmtGoals->fetch(PDO::FETCH_ASSOC)) {
            $goalsByPlayer[(int)$r['player_id']] = (int)$r['goals'];
        }
    }

    // 3. Fetch matches played by player
    $mpByPlayer = [];
    if ($scope === 'last_match') {
        if ($targetMatchId) {
            $stmtMp = $pdo->prepare("SELECT player_id FROM match_players WHERE match_id = ?");
            $stmtMp->execute([$targetMatchId]);
            while ($r = $stmtMp->fetch(PDO::FETCH_ASSOC)) {
                $mpByPlayer[(int)$r['player_id']] = 1;
            }
        }
    } else {
        $stmtMp = $pdo->query("SELECT player_id, COUNT(DISTINCT match_id) as mp FROM match_players GROUP BY player_id");
        while ($r = $stmtMp->fetch(PDO::FETCH_ASSOC)) {
            $mpByPlayer[(int)$r['player_id']] = (int)$r['mp'];
        }
    }

    // 4. Build scorer records
    $scorers = [];
    foreach ($allPlayers as $p) {
        $pid = (int)$p['id'];
        $goals = $goalsByPlayer[$pid] ?? 0;
        $mp = $mpByPlayer[$pid] ?? 0;

        // In last_match scope, if player wasn't involved and scored 0, optionally keep only involved or all
        $gpm = ($mp > 0) ? round($goals / $mp, 2) : (float)$goals;

        $scorers[] = [
            'id' => $pid,
            'name' => $p['name'],
            'goals' => $goals,
            'matches_played' => $mp,
            'goals_per_match' => $gpm,
            'is_you' => ($pid === $viewerId)
        ];
    }

    // Sort: goals DESC, goals_per_match DESC, matches_played ASC, name ASC
    usort($scorers, function ($a, $b) {
        if ($b['goals'] !== $a['goals']) return $b['goals'] <=> $a['goals'];
        if ($b['goals_per_match'] != $a['goals_per_match']) return ($b['goals_per_match'] > $a['goals_per_match']) ? 1 : -1;
        if ($a['matches_played'] !== $b['matches_played']) return $a['matches_played'] <=> $b['matches_played'];
        return strcasecmp($a['name'], $b['name']);
    });

    // 5. Assign tied ranks & top 3 medals
    $rankedScorers = [];
    $currentRank = 0;
    $prevGoals = -1;

    foreach ($scorers as $idx => $sc) {
        if ($sc['goals'] !== $prevGoals) {
            $currentRank = $idx + 1;
            $prevGoals = $sc['goals'];
        }

        $medal = '';
        if ($sc['goals'] > 0) {
            if ($currentRank === 1) $medal = '🥇';
            elseif ($currentRank === 2) $medal = '🥈';
            elseif ($currentRank === 3) $medal = '🥉';
        }

        $rankedScorers[] = [
            'rank' => $currentRank,
            'medal' => $medal,
            'id' => $sc['id'],
            'name' => $sc['name'],
            'goals' => $sc['goals'],
            'matches_played' => $sc['matches_played'],
            'goals_per_match' => number_format((float)$sc['goals_per_match'], 2),
            'is_you' => $sc['is_you']
        ];
    }

    // 6. Own Goal Club (all-time own goals scored)
    $stmtOg = $pdo->query("
        SELECT p.id, p.name, COUNT(*) as own_goals
        FROM goals g
        JOIN players p ON g.player_id = p.id
        WHERE {$ogTrue}
        GROUP BY p.id, p.name
        ORDER BY own_goals DESC, p.name ASC
    ");
    $ownGoalClub = [];
    while ($r = $stmtOg->fetch(PDO::FETCH_ASSOC)) {
        $pid = (int)$r['id'];
        $ownGoalClub[] = [
            'id' => $pid,
            'name' => $r['name'],
            'own_goals' => (int)$r['own_goals'],
            'is_you' => ($pid === $viewerId)
        ];
    }

    echo json_encode([
        'success' => true,
        'scope' => $scope,
        'target_match_id' => $targetMatchId,
        'scorers' => $rankedScorers,
        'own_goal_club' => $ownGoalClub
    ]);
}

/**
 * Tab 4: History
 * Returns head-to-head summary on top (wins each, draws, total goals)
 * and finished match cards (date, score, winner, duration) with squad snapshots
 * and side-by-side goal timeline per team with match minutes.
 */
function handleHistory(PDO $pdo, array $viewer): void {
    ensureMatchArchiveTables($pdo);
    $h2h = getHeadToHeadSummary($pdo);

    // Fetch finished matches
    $matchesStmt = $pdo->query("SELECT * FROM matches WHERE status = 'finished' ORDER BY id DESC");
    $rawMatches = $matchesStmt ? $matchesStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $matches = [];
    foreach ($rawMatches as $m) {
        $mid = (int)$m['id'];
        $durationSec = (int)$m['duration_seconds'];

        // Squad snapshots for this match
        $mpStmt = $pdo->prepare("
            SELECT mp.team_id, t.name as team_name, p.id as player_id, p.name as player_name
            FROM match_players mp
            JOIN players p ON mp.player_id = p.id
            JOIN teams t ON mp.team_id = t.id
            WHERE mp.match_id = ?
            ORDER BY t.id ASC, p.name ASC
        ");
        $mpStmt->execute([$mid]);
        $squadRows = $mpStmt->fetchAll(PDO::FETCH_ASSOC);

        $rundaSquad = [];
        $makongeniSquad = [];
        foreach ($squadRows as $sr) {
            $pData = [
                'id' => (int)$sr['player_id'],
                'name' => $sr['player_name'],
                'is_you' => ((int)$sr['player_id'] === (int)$viewer['id'])
            ];
            if (stripos($sr['team_name'], 'runda') !== false || (int)$sr['team_id'] === 1) {
                $rundaSquad[] = $pData;
            } else {
                $makongeniSquad[] = $pData;
            }
        }

        // Goal timeline for this match
        $gStmt = $pdo->prepare("
            SELECT g.id, g.team_id, t.name as credited_team_name, g.player_id, p.name as player_name, g.is_own_goal, g.match_minute, g.match_second
            FROM goals g
            JOIN players p ON g.player_id = p.id
            JOIN teams t ON g.team_id = t.id
            WHERE g.match_id = ?
            ORDER BY g.match_minute ASC, g.match_second ASC, g.id ASC
        ");
        $gStmt->execute([$mid]);
        $goalRows = $gStmt->fetchAll(PDO::FETCH_ASSOC);

        $rundaTimeline = [];
        $makongeniTimeline = [];
        foreach ($goalRows as $gr) {
            $gItem = [
                'minute' => (int)$gr['match_minute'],
                'second' => (int)$gr['match_second'],
                'time_formatted' => sprintf("%02d:%02d", (int)$gr['match_minute'], (int)$gr['match_second']),
                'player_name' => $gr['player_name'],
                'is_own_goal' => (bool)$gr['is_own_goal'],
                'is_you' => ((int)$gr['player_id'] === (int)$viewer['id'])
            ];
            if (stripos($gr['credited_team_name'], 'runda') !== false || (int)$gr['team_id'] === 1) {
                $rundaTimeline[] = $gItem;
            } else {
                $makongeniTimeline[] = $gItem;
            }
        }

        $matches[] = [
            'id' => $mid,
            'played_on' => $m['played_on'],
            'played_on_formatted' => date('M j, Y', strtotime($m['played_on'])),
            'duration_seconds' => $durationSec,
            'duration_formatted' => sprintf("%02d:%02d", floor($durationSec / 60), $durationSec % 60),
            'runda_score' => (int)$m['runda_score'],
            'makongeni_score' => (int)$m['makongeni_score'],
            'winner' => $m['winner'] ?: 'Draw',
            'team_mode' => $m['team_mode'],
            'squads' => [
                'runda' => $rundaSquad,
                'makongeni' => $makongeniSquad
            ],
            'timeline' => [
                'runda' => $rundaTimeline,
                'makongeni' => $makongeniTimeline
            ]
        ];
    }

    echo json_encode([
        'success' => true,
        'head_to_head' => $h2h,
        'matches' => $matches
    ]);
}

/**
 * Handle pick request: Permanently disabled.
 */
function handlePick(PDO $pdo, array $jsonInput = []): void {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'Team self-selection has been disabled. Teams are drawn randomly by the match organizer.'
    ]);
}

// Request Dispatcher
if (empty($GLOBALS['TURF_SKIP_API_DISPATCH'])) {
    $rawInput = file_get_contents('php://input');
    $jsonInput = json_decode($rawInput, true) ?: [];

    $token = trim($_GET['t'] ?? ($_POST['t'] ?? ($jsonInput['t'] ?? '')));
    $action = trim($_GET['action'] ?? ($_POST['action'] ?? ($jsonInput['action'] ?? 'status')));

    if (empty($token)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing player token', 'code' => 'INVALID_TOKEN']);
        exit;
    }

    try {
        $pdo = getDb();
        $viewer = authenticatePlayerToken($pdo, $token);

        if (!$viewer) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Invalid or unknown player token', 'code' => 'INVALID_TOKEN']);
            exit;
        }

        switch ($action) {
            case 'status':
                handleStatus($pdo, $viewer);
                break;

            case 'live':
                handleLive($pdo, $viewer);
                break;

            case 'top_scorers':
                handleTopScorers($pdo, $viewer, $jsonInput);
                break;

            case 'history':
                handleHistory($pdo, $viewer);
                break;

            case 'pick':
                handlePick($pdo, $jsonInput);
                break;

            default:
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => "Unknown action '{$action}'."]);
                break;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
    }
}
