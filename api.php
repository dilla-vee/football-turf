<?php
/**
 * Turf Teams - Player API Endpoint
 * Handles live team polling, paired rival opponent balancing, and race-condition-safe atomic team picking.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

/**
 * Handle live status polling for the player page.
 * Returns player assigned squad, draw state, and squad rosters (names ONLY, no tier data or slot counters).
 */
function handleStatus(PDO $pdo, array $jsonInput = []): void {
    $token = trim($_GET['t'] ?? ($_POST['t'] ?? ($jsonInput['t'] ?? '')));

    if (empty($token)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing player token', 'code' => 'INVALID_TOKEN']);
        return;
    }

    ensureDatabaseTeamSupport($pdo);
    ensureDrawSettings($pdo);

    // Lookup viewer player by token
    $stmt = $pdo->prepare("SELECT id, name, team_id, picked_at FROM players WHERE token = ? LIMIT 1");
    $stmt->execute([$token]);
    $viewer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$viewer) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Invalid or unknown player token', 'code' => 'INVALID_TOKEN']);
        return;
    }

    $drawState = getDrawState($pdo);
    $teamMode = getTeamMode($pdo);
    $caps = getTeamCaps($teamMode);

    // Fetch active teams (2 or 3 teams based on active match mode)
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

        // Fetch roster: names ONLY (No tier data to preserve privacy)
        $rosterStmt = $pdo->prepare("SELECT name FROM players WHERE team_id = ? ORDER BY name ASC");
        $rosterStmt->execute([$teamId]);
        $rosterRows = $rosterStmt->fetchAll(PDO::FETCH_ASSOC);

        $roster = [];
        foreach ($rosterRows as $row) {
            $roster[] = [
                'name' => $row['name']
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
        'player' => [
            'id' => (int)$viewer['id'],
            'name' => $viewer['name'],
            'team_id' => $viewer['team_id'] !== null ? (int)$viewer['team_id'] : null,
            'team_name' => $pickedTeamName,
            'has_picked' => ($viewer['team_id'] !== null),
            'picked_at' => $viewer['picked_at']
        ],
        'teams' => $teamsData
    ]);
}

/**
 * Handle pick request: Self-selection has been disabled.
 * Returns HTTP 403 Forbidden to permanently disable picking from any client or script.
 */
function handlePick(PDO $pdo, array $jsonInput = []): void {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'Team self-selection has been disabled. Teams are drawn randomly by the match organizer.'
    ]);
}

// Request Dispatcher
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
}

$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true) ?: [];

$action = $_GET['action'] 
    ?? ($_POST['action'] 
    ?? ($jsonInput['action'] 
    ?? 'status'));

try {
    $pdo = getDb();

    if ($action === 'status') {
        handleStatus($pdo, $jsonInput);
    } elseif ($action === 'pick') {
        handlePick($pdo, $jsonInput);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unknown action requested']);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
}
