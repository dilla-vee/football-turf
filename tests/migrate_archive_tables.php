<?php
require_once __DIR__ . '/../db.php';
$pdo = getDb();

$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
echo "Database driver: {$driver}\n";

// 1. Create matches table
if ($driver === 'pgsql') {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS matches (
            id SERIAL PRIMARY KEY,
            played_on DATE NOT NULL DEFAULT CURRENT_DATE,
            started_at TIMESTAMPTZ NULL,
            ended_at TIMESTAMPTZ NULL,
            duration_seconds INT NOT NULL DEFAULT 0,
            runda_score INT NOT NULL DEFAULT 0,
            makongeni_score INT NOT NULL DEFAULT 0,
            winner VARCHAR(50) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'finished',
            team_mode VARCHAR(16) NOT NULL DEFAULT '2_teams',
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );
        CREATE INDEX IF NOT EXISTS idx_matches_played ON matches (played_on);
        CREATE INDEX IF NOT EXISTS idx_matches_status ON matches (status);
    ");
} else {
    $autoInc = ($driver === 'sqlite') ? 'AUTOINCREMENT' : 'AUTO_INCREMENT';
    $dtType = ($driver === 'sqlite') ? 'TEXT' : 'DATETIME';
    $dType = ($driver === 'sqlite') ? 'TEXT' : 'DATE';
    $engine = ($driver === 'mysql') ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $nowDefault = ($driver === 'sqlite') ? 'TEXT DEFAULT CURRENT_TIMESTAMP' : 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS matches (
            id INTEGER PRIMARY KEY {$autoInc},
            played_on {$dType} NOT NULL,
            started_at {$dtType} NULL,
            ended_at {$dtType} NULL,
            duration_seconds INT NOT NULL DEFAULT 0,
            runda_score INT NOT NULL DEFAULT 0,
            makongeni_score INT NOT NULL DEFAULT 0,
            winner VARCHAR(50) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'finished',
            team_mode VARCHAR(16) NOT NULL DEFAULT '2_teams',
            created_at {$nowDefault}
        ) {$engine}
    ");
}
echo "Created matches table.\n";

// 2. Create match_players table
if ($driver === 'pgsql') {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS match_players (
            match_id INT NOT NULL REFERENCES matches(id) ON DELETE CASCADE,
            player_id INT NOT NULL REFERENCES players(id) ON DELETE CASCADE,
            team_id INT NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
            PRIMARY KEY (match_id, player_id)
        );
        CREATE INDEX IF NOT EXISTS idx_mp_match ON match_players(match_id);
        CREATE INDEX IF NOT EXISTS idx_mp_player ON match_players(player_id);
    ");
} else {
    $engine = ($driver === 'mysql') ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS match_players (
            match_id INT NOT NULL,
            player_id INT NOT NULL,
            team_id INT NOT NULL,
            PRIMARY KEY (match_id, player_id),
            INDEX idx_mp_match (match_id),
            INDEX idx_mp_player (player_id)
        ) {$engine}
    ");
}
echo "Created match_players table.\n";

// 3. Add match_id to goals table if missing
$hasMatchId = false;
if ($driver === 'mysql') {
    $cols = $pdo->query("SHOW COLUMNS FROM goals LIKE 'match_id'")->fetchAll();
    $hasMatchId = !empty($cols);
} else {
    try {
        $pdo->query("SELECT match_id FROM goals LIMIT 1");
        $hasMatchId = true;
    } catch (Throwable $e) {
        $hasMatchId = false;
    }
}

if (!$hasMatchId) {
    echo "Adding match_id column to goals...\n";
    $pdo->exec("ALTER TABLE goals ADD COLUMN match_id INT NULL AFTER id");
    try {
        $pdo->exec("CREATE INDEX idx_goals_match_player ON goals (match_id, player_id)");
    } catch (Throwable $e) {}
} else {
    echo "goals already has match_id column.\n";
}

// 4. Ensure settings keys
$settingsNeeded = [
    'next_match_date' => '',
    'active_match_id' => ''
];
foreach ($settingsNeeded as $k => $v) {
    $check = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = ?");
    $check->execute([$k]);
    if ((int)$check->fetchColumn() === 0) {
        $ins = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)");
        $ins->execute([$k, $v]);
    }
}
echo "Settings keys ensured.\n";

// 5. Migrate existing data from match_history into matches & match_players if matches is empty
$matchesCount = (int)$pdo->query("SELECT COUNT(*) FROM matches")->fetchColumn();
echo "Current matches count: {$matchesCount}\n";

if ($matchesCount === 0) {
    try {
        $oldMatches = $pdo->query("SELECT * FROM match_history ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        echo "Found " . count($oldMatches) . " old matches to migrate.\n";
        foreach ($oldMatches as $om) {
            $playedOn = !empty($om['started_at']) ? substr($om['started_at'], 0, 10) : date('Y-m-d', strtotime($om['created_at']));
            $ts = json_decode($om['teams_summary'] ?? '[]', true) ?: [];
            $rundaScore = 0;
            $makongeniScore = 0;
            foreach ($ts as $t) {
                if (stripos($t['name'] ?? '', 'runda') !== false) $rundaScore = (int)($t['score'] ?? 0);
                if (stripos($t['name'] ?? '', 'makongeni') !== false) $makongeniScore = (int)($t['score'] ?? 0);
            }
            $insM = $pdo->prepare("
                INSERT INTO matches (id, played_on, started_at, ended_at, duration_seconds, runda_score, makongeni_score, winner, status, team_mode, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'finished', ?, ?)
            ");
            $insM->execute([
                $om['id'],
                $playedOn,
                $om['started_at'],
                $om['ended_at'],
                (int)$om['duration_seconds'],
                $rundaScore,
                $makongeniScore,
                $om['winner_team_name'],
                $om['team_mode'] ?? '2_teams',
                $om['created_at']
            ]);
            $newMid = (int)$om['id'];

            // Migrate goals from match_history_goals into goals
            $oldGoals = $pdo->prepare("SELECT * FROM match_history_goals WHERE match_id = ? ORDER BY id ASC");
            $oldGoals->execute([$om['id']]);
            $gRows = $oldGoals->fetchAll(PDO::FETCH_ASSOC);

            $insG = $pdo->prepare("
                INSERT INTO goals (match_id, player_id, team_id, is_own_goal, match_minute, match_second, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($gRows as $gr) {
                $pId = !empty($gr['player_id']) ? (int)$gr['player_id'] : null;
                if (!$pId && !empty($gr['player_name'])) {
                    $pFind = $pdo->prepare("SELECT id FROM players WHERE name = ? LIMIT 1");
                    $pFind->execute([$gr['player_name']]);
                    $pId = (int)$pFind->fetchColumn();
                }
                if ($pId && !empty($gr['team_id'])) {
                    $insG->execute([
                        $newMid,
                        $pId,
                        (int)$gr['team_id'],
                        !empty($gr['is_own_goal']) ? 1 : 0,
                        (int)$gr['match_minute'],
                        (int)$gr['match_second'],
                        $gr['created_at']
                    ]);
                }
            }

            // Snapshot active players into match_players if available
            $playersAssigned = $pdo->query("SELECT id, team_id FROM players WHERE team_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
            $insMp = $pdo->prepare("INSERT IGNORE INTO match_players (match_id, player_id, team_id) VALUES (?, ?, ?)");
            foreach ($playersAssigned as $pa) {
                $insMp->execute([$newMid, (int)$pa['id'], (int)$pa['team_id']]);
            }
        }
        echo "Migration from match_history completed successfully.\n";
    } catch (Throwable $e) {
        echo "Migration notice: " . $e->getMessage() . "\n";
    }
}

echo "Done.\n";
