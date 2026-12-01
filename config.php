<?php
/**
 * Turf Teams - Configuration File
 * Dual-compatible with local XAMPP MySQL and Cloud Supabase PostgreSQL / Render.
 */

// Helper to look up an environment variable across getenv, $_SERVER, and $_ENV
function getEnvVar(string $key, ?string $default = null): ?string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return $val;
    }
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return (string)$_SERVER[$key];
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }
    return $default;
}

// 1. Check for cloud DATABASE_URL (supports DATABASE_URL, DATABASE_URI, POSTGRES_URL, or user custom keys)
$databaseUrl = getEnvVar('DATABASE_URL')
    ?: (getEnvVar('DATABASE_URI')
    ?: (getEnvVar('POSTGRES_URL')
    ?: (getEnvVar('turf2')
    ?: (getEnvVar('turrf')
    ?: (getEnvVar('TURF_DB')
    ?: null)))));

// Also check for .env file if present
if (empty($databaseUrl) && file_exists(__DIR__ . '/.env')) {
    $envLines = @file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($envLines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'DATABASE_URL=')) {
            $databaseUrl = trim(substr($line, strlen('DATABASE_URL=')));
            $databaseUrl = trim($databaseUrl, '"\'');
            break;
        }
    }
}

if (!empty($databaseUrl)) {
    // Robust parser that handles complex passwords with #, @, %, etc.
    $parsed = false;
    if (preg_match('#^(?:postgres|postgresql)://([^:]+):(.*)@([^:/]+)(?::(\d+))?/(.+?)(?:\?(.*))?$#i', $databaseUrl, $m)) {
        define('DB_DRIVER', 'pgsql');
        define('DB_USER', urldecode($m[1]));
        define('DB_PASS', urldecode($m[2]));
        define('DB_HOST', $m[3]);
        define('DB_PORT', !empty($m[4]) ? (int)$m[4] : 5432);
        define('DB_NAME', $m[5]);
        define('DB_SSLMODE', 'require');
        $parsed = true;
    } elseif ($parts = parse_url($databaseUrl)) {
        $scheme = strtolower($parts['scheme'] ?? 'mysql');
        $driver = ($scheme === 'postgres' || $scheme === 'postgresql') ? 'pgsql' : 'mysql';
        define('DB_DRIVER', $driver);
        define('DB_HOST', $parts['host'] ?? '127.0.0.1');
        define('DB_PORT', isset($parts['port']) ? (int)$parts['port'] : ($driver === 'pgsql' ? 5432 : 3306));
        define('DB_NAME', ltrim($parts['path'] ?? 'postgres', '/'));
        define('DB_USER', urldecode($parts['user'] ?? 'root'));
        define('DB_PASS', urldecode($parts['pass'] ?? ''));
        define('DB_SSLMODE', 'require');
        $parsed = true;
    }

    if (!$parsed) {
        define('DB_DRIVER', 'mysql');
        define('DB_HOST', '127.0.0.1');
        define('DB_PORT', 3306);
        define('DB_NAME', 'turf_teams');
        define('DB_USER', 'root');
        define('DB_PASS', '');
        define('DB_SSLMODE', 'prefer');
    }
} else {
    // Check individual environment variables (e.g. DB_HOST, DB_USER, DB_PASS)
    define('DB_DRIVER', getEnvVar('DB_DRIVER', 'mysql'));
    define('DB_HOST', getEnvVar('DB_HOST', '127.0.0.1'));
    define('DB_PORT', (int)getEnvVar('DB_PORT', DB_DRIVER === 'pgsql' ? '5432' : '3306'));
    define('DB_NAME', getEnvVar('DB_NAME', DB_DRIVER === 'pgsql' ? 'postgres' : 'turf_teams'));
    define('DB_USER', getEnvVar('DB_USER', 'root'));
    define('DB_PASS', getEnvVar('DB_PASS', ''));
    define('DB_SSLMODE', getEnvVar('DB_SSLMODE', 'prefer'));
}

define('DB_CHARSET', 'utf8mb4');

// Default Team Balance Rules (2 Teams Balanced Mode: 4 Skilled + 5 Regular per team = 18 players)
define('MAX_SKILLED_PER_TEAM', 4);
define('MAX_REGULAR_PER_TEAM', 5);
define('TOTAL_PLAYERS_PER_TEAM', 9);
define('TOTAL_PLAYERS_ALLOWED', 18);

/**
 * Get active team mode ('2_teams' or '3_teams').
 */
function getTeamMode(PDO $pdo, bool $refresh = false): string {
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'team_mode'");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        return ($val === '3_teams') ? '3_teams' : '2_teams';
    } catch (Throwable $e) {
        return '2_teams';
    }
}

/**
 * Get capacity parameters based on active match mode:
 * - 2 Teams: 2 squads of 9 (4 skilled, 5 regular = 18 total)
 * - 3 Teams: 3 squads of 6 (4 skilled max, 3 regular max = 18 total)
 */
function getTeamCaps(string $teamMode): array {
    if ($teamMode === '3_teams') {
        return [
            'mode' => '3_teams',
            'team_count' => 3,
            'max_team_size' => 6,
            'max_skilled_per_team' => 4,
            'max_regular_per_team' => 3,
            'total_target' => 18
        ];
    }
    return [
        'mode' => '2_teams',
        'team_count' => 2,
        'max_team_size' => 9,
        'max_skilled_per_team' => 4,
        'max_regular_per_team' => 5,
        'total_target' => 18
    ];
}

/**
 * Auto-ensures database supports 3rd team and mode settings across MySQL, PostgreSQL and SQLite.
 */
function ensureDatabaseTeamSupport(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    try {
        ensureMatchArchiveTables($pdo);

        // Ensure team_mode setting exists
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = 'team_mode'");
        $stmt->execute();
        if ((int)$stmt->fetchColumn() === 0) {
            $ins = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('team_mode', '2_teams')");
            $ins->execute();
        }

        // Ensure Team 3 exists
        $stmtT3 = $pdo->prepare("SELECT COUNT(*) FROM teams WHERE id = 3");
        $stmtT3->execute();
        if ((int)$stmtT3->fetchColumn() === 0) {
            $insT3 = $pdo->prepare("INSERT INTO teams (id, name) VALUES (3, 'Parklands FC')");
            $insT3->execute();
        }

        // Auto-heal roster to guarantee the exact 18-player balanced draw requirements:
        // 1. Remove Demicko or legacy test players if present
        $pdo->exec("DELETE FROM players WHERE name = 'Demicko' OR id = 19");

        // 2. Ensure Otis and Maina are regular tier
        $pdo->exec("UPDATE players SET tier = 'regular' WHERE name IN ('Otis', 'Maina') AND tier != 'regular'");

        // 3. Ensure the 8 skilled players are skilled tier
        $pdo->exec("UPDATE players SET tier = 'skilled' WHERE name IN ('Jimmy', 'Oliver', 'Jensen', 'Eddie', 'Maxy', 'Kristian', 'Spruu', 'Marto') AND tier != 'skilled'");

        // 4. Ensure the 10 regular players are regular tier
        $pdo->exec("UPDATE players SET tier = 'regular' WHERE name IN ('Otis', 'Josee', 'Cyro', 'Don', 'Maina', 'Kimi', 'Laban', 'Fidel', 'Zack', 'Joe') AND tier != 'regular'");
    } catch (Throwable $e) {
        // Non-blocking if table not ready yet
    }
}

/**
 * Auto-ensures match history & Ballon d'Or tables exist across MySQL, PostgreSQL and SQLite.
 */
function ensureMatchHistoryTables(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'pgsql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS match_history (
                    id SERIAL PRIMARY KEY,
                    match_code VARCHAR(32) NOT NULL,
                    team_mode VARCHAR(16) NOT NULL DEFAULT '2_teams',
                    started_at TIMESTAMPTZ NULL,
                    ended_at TIMESTAMPTZ NULL,
                    duration_seconds INT NOT NULL DEFAULT 0,
                    duration_formatted VARCHAR(16) NOT NULL DEFAULT '00:00',
                    teams_summary TEXT NOT NULL DEFAULT '[]',
                    winner_team_name VARCHAR(100) NULL,
                    top_scorer_name VARCHAR(100) NULL,
                    top_scorer_goals INT NOT NULL DEFAULT 0,
                    man_of_the_match VARCHAR(100) NULL,
                    total_goals INT NOT NULL DEFAULT 0,
                    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
                );

                CREATE TABLE IF NOT EXISTS match_history_goals (
                    id SERIAL PRIMARY KEY,
                    match_id INT NOT NULL REFERENCES match_history(id) ON DELETE CASCADE,
                    player_id INT NULL,
                    player_name VARCHAR(100) NOT NULL,
                    team_id INT NULL,
                    team_name VARCHAR(100) NOT NULL,
                    is_own_goal BOOLEAN NOT NULL DEFAULT FALSE,
                    match_minute INT NOT NULL DEFAULT 0,
                    match_second INT NOT NULL DEFAULT 0,
                    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
                );

                CREATE INDEX IF NOT EXISTS idx_mh_created ON match_history(created_at);
                CREATE INDEX IF NOT EXISTS idx_mhg_match ON match_history_goals(match_id);
                CREATE INDEX IF NOT EXISTS idx_mhg_player ON match_history_goals(player_name);
            ");
        } else {
            // MySQL and SQLite
            $autoInc = ($driver === 'sqlite') ? 'AUTOINCREMENT' : 'AUTO_INCREMENT';
            $dtType = ($driver === 'sqlite') ? 'TEXT' : 'DATETIME';
            $engine = ($driver === 'mysql') ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
            $boolType = ($driver === 'sqlite') ? 'INTEGER' : 'TINYINT(1)';
            $nowDefault = ($driver === 'sqlite') ? 'TEXT DEFAULT CURRENT_TIMESTAMP' : 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS match_history (
                    id INTEGER PRIMARY KEY {$autoInc},
                    match_code VARCHAR(32) NOT NULL,
                    team_mode VARCHAR(16) NOT NULL DEFAULT '2_teams',
                    started_at {$dtType} NULL,
                    ended_at {$dtType} NULL,
                    duration_seconds INT NOT NULL DEFAULT 0,
                    duration_formatted VARCHAR(16) NOT NULL DEFAULT '00:00',
                    teams_summary TEXT NOT NULL,
                    winner_team_name VARCHAR(100) NULL,
                    top_scorer_name VARCHAR(100) NULL,
                    top_scorer_goals INT NOT NULL DEFAULT 0,
                    man_of_the_match VARCHAR(100) NULL,
                    total_goals INT NOT NULL DEFAULT 0,
                    created_at {$nowDefault}
                ) {$engine}
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS match_history_goals (
                    id INTEGER PRIMARY KEY {$autoInc},
                    match_id INT NOT NULL,
                    player_id INT NULL,
                    player_name VARCHAR(100) NOT NULL,
                    team_id INT NULL,
                    team_name VARCHAR(100) NOT NULL,
                    is_own_goal {$boolType} NOT NULL DEFAULT 0,
                    match_minute INT NOT NULL DEFAULT 0,
                    match_second INT NOT NULL DEFAULT 0,
                    created_at {$nowDefault}
                ) {$engine}
            ");
        }
    } catch (Throwable $e) {
        // Non-blocking fallback
    }
}

/**
 * Auto-ensures match archive tables (matches, match_players, goals.match_id) exist across MySQL, PostgreSQL and SQLite.
 */
function ensureMatchArchiveTables(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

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

                CREATE TABLE IF NOT EXISTS match_players (
                    match_id INT NOT NULL REFERENCES matches(id) ON DELETE CASCADE,
                    player_id INT NOT NULL REFERENCES players(id) ON DELETE CASCADE,
                    team_id INT NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
                    PRIMARY KEY (match_id, player_id)
                );

                CREATE INDEX IF NOT EXISTS idx_mp_match ON match_players(match_id);
                CREATE INDEX IF NOT EXISTS idx_mp_player ON match_players(player_id);

                DO $$ 
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'goals' AND column_name = 'match_id') THEN
                        ALTER TABLE goals ADD COLUMN match_id INT NULL REFERENCES matches(id) ON DELETE CASCADE;
                        CREATE INDEX IF NOT EXISTS idx_goals_match_player ON goals(match_id, player_id);
                    END IF;
                END $$;
            ");
        } else {
            // MySQL and SQLite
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

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS match_players (
                    match_id INT NOT NULL,
                    player_id INT NOT NULL,
                    team_id INT NOT NULL,
                    PRIMARY KEY (match_id, player_id)
                ) {$engine}
            ");

            // Ensure goals.match_id column exists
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
                $pdo->exec("ALTER TABLE goals ADD COLUMN match_id INT NULL AFTER id");
                try {
                    $pdo->exec("CREATE INDEX idx_goals_match_player ON goals (match_id, player_id)");
                } catch (Throwable $e) {}
            }
        }

        // Ensure settings
        $settingsNeeded = [
            'next_match_date' => '',
            'active_match_id' => '',
        ];
        foreach ($settingsNeeded as $k => $v) {
            $check = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = ?");
            $check->execute([$k]);
            if ((int)$check->fetchColumn() === 0) {
                $ins = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)");
                $ins->execute([$k, $v]);
            }
        }
    } catch (Throwable $e) {
        // Non-blocking fallback
    }
}

/**
 * Returns current active match ID if any.
 */
function getActiveMatchId(PDO $pdo): ?int {
    ensureMatchArchiveTables($pdo);
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'active_match_id' LIMIT 1");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        return ($val !== false && is_numeric($val) && (int)$val > 0) ? (int)$val : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Sets current active match ID in settings.
 */
function setActiveMatchId(PDO $pdo, ?int $matchId): void {
    ensureMatchArchiveTables($pdo);
    try {
        $val = ($matchId !== null && $matchId > 0) ? (string)$matchId : '';
        $stmt = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'active_match_id'");
        $stmt->execute([$val]);
    } catch (Throwable $e) {
        // Non-blocking
    }
}

/**
 * Recomputes runda_score, makongeni_score, and winner for a match based on its goals.
 */
function recomputeMatchScores(PDO $pdo, int $matchId): array {
    ensureMatchArchiveTables($pdo);
    if ($matchId <= 0) {
        return ['runda_score' => 0, 'makongeni_score' => 0, 'winner' => 'Draw'];
    }

    try {
        // Fetch teams to identify team names & IDs
        $teamsStmt = $pdo->query("SELECT id, name FROM teams ORDER BY id ASC");
        $teams = $teamsStmt->fetchAll(PDO::FETCH_ASSOC);

        $rundaId = 1;
        $makoId = 2;
        foreach ($teams as $t) {
            if (stripos($t['name'], 'runda') !== false) $rundaId = (int)$t['id'];
            if (stripos($t['name'], 'makongeni') !== false) $makoId = (int)$t['id'];
        }

        // Count goals credited to each team
        $stmt = $pdo->prepare("SELECT team_id, COUNT(*) as score FROM goals WHERE match_id = ? GROUP BY team_id");
        $stmt->execute([$matchId]);
        $scoresByTeam = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $scoresByTeam[(int)$row['team_id']] = (int)$row['score'];
        }

        $rundaScore = $scoresByTeam[$rundaId] ?? 0;
        $makoScore = $scoresByTeam[$makoId] ?? 0;

        $winner = 'Draw';
        if ($rundaScore > $makoScore) {
            $winner = 'Runda FC';
        } elseif ($makoScore > $rundaScore) {
            $winner = 'Makongeni FC';
        }

        // Update match record
        $upd = $pdo->prepare("UPDATE matches SET runda_score = ?, makongeni_score = ?, winner = ? WHERE id = ?");
        $upd->execute([$rundaScore, $makoScore, $winner, $matchId]);

        return [
            'runda_score' => $rundaScore,
            'makongeni_score' => $makoScore,
            'winner' => $winner
        ];
    } catch (Throwable $e) {
        return ['runda_score' => 0, 'makongeni_score' => 0, 'winner' => 'Draw'];
    }
}

/**
 * Returns head-to-head summary across all finished matches.
 */
function getHeadToHeadSummary(PDO $pdo): array {
    ensureMatchArchiveTables($pdo);
    try {
        $stmt = $pdo->query("SELECT winner, runda_score, makongeni_score FROM matches WHERE status = 'finished'");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rundaWins = 0;
        $makoWins = 0;
        $draws = 0;
        $totalGoals = 0;

        foreach ($rows as $r) {
            $w = $r['winner'] ?? '';
            if (stripos($w, 'runda') !== false) {
                $rundaWins++;
            } elseif (stripos($w, 'makongeni') !== false) {
                $makoWins++;
            } else {
                $draws++;
            }
            $totalGoals += (int)$r['runda_score'] + (int)$r['makongeni_score'];
        }

        return [
            'total_matches' => count($rows),
            'runda_wins' => $rundaWins,
            'makongeni_wins' => $makoWins,
            'draws' => $draws,
            'total_goals' => $totalGoals
        ];
    } catch (Throwable $e) {
        return [
            'total_matches' => 0,
            'runda_wins' => 0,
            'makongeni_wins' => 0,
            'draws' => 0,
            'total_goals' => 0
        ];
    }
}

/**
 * Auto-ensures database supports draw engine settings.
 */
function ensureDrawSettings(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    try {
        $settings = [
            'teams_drawn'  => '0',
            'drawn_at'     => '',
            'redraw_count' => '0',
        ];
        foreach ($settings as $key => $defaultVal) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = ?");
            $stmt->execute([$key]);
            if ((int)$stmt->fetchColumn() === 0) {
                $ins = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)");
                $ins->execute([$key, $defaultVal]);
            }
        }
    } catch (Throwable $e) {
        // Non-blocking fallback
    }
}

/**
 * Returns current draw state from database.
 */
function getDrawState(PDO $pdo): array {
    ensureDrawSettings($pdo);
    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('teams_drawn', 'drawn_at', 'redraw_count')");
        $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: []) : [];
        return [
            'teams_drawn'  => (($rows['teams_drawn'] ?? '0') === '1'),
            'drawn_at'     => !empty($rows['drawn_at']) ? $rows['drawn_at'] : null,
            'redraw_count' => (int)($rows['redraw_count'] ?? 0),
        ];
    } catch (Throwable $e) {
        return [
            'teams_drawn'  => false,
            'drawn_at'     => null,
            'redraw_count' => 0,
        ];
    }
}

/**
 * Checks whether "Select Teams" draw can be executed.
 * Enabled only when:
 * 1. Exactly 18 players in total
 * 2. Exactly 8 Skilled and 10 Regular players
 * 3. Match state is 'setup' (not live or finished)
 * 4. Teams have not already been drawn
 */
function canDrawTeams(PDO $pdo, string &$reason = ''): bool {
    ensureDrawSettings($pdo);
    ensureDatabaseTeamSupport($pdo);

    // 1. Check match state
    try {
        $stateStmt = $pdo->query("SELECT state FROM match_state WHERE id = 1 LIMIT 1");
        $matchState = $stateStmt ? ($stateStmt->fetchColumn() ?: 'setup') : 'setup';
        if ($matchState !== 'setup') {
            $reason = "Match is currently {$matchState}. Teams cannot be drawn while match is live or finished.";
            return false;
        }
    } catch (Throwable $e) {
        // Assume setup
    }

    // 2. Check if already drawn
    $drawState = getDrawState($pdo);
    if ($drawState['teams_drawn']) {
        $reason = "Teams have already been drawn. Use 'Redraw Teams' if a fresh draw is needed.";
        return false;
    }

    // 3. Check player counts
    $skilledCount = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE tier = 'skilled'")->fetchColumn();
    $regularCount = (int)$pdo->query("SELECT COUNT(*) FROM players WHERE tier = 'regular'")->fetchColumn();
    $totalCount = $skilledCount + $regularCount;

    if ($skilledCount !== 8 || $regularCount !== 10 || $totalCount !== 18) {
        $reason = "Need 8 Skilled and 10 Regular players (Current: {$skilledCount} Skilled, {$regularCount} Regular, {$totalCount} Total).";
        return false;
    }

    // 4. Check active teams count
    $teamMode = getTeamMode($pdo);
    $caps = getTeamCaps($teamMode);
    $requiredTeams = $caps['team_count'];
    $dbTeams = (int)$pdo->query("SELECT COUNT(*) FROM teams")->fetchColumn();
    if ($dbTeams < $requiredTeams) {
        $reason = "Need at least {$requiredTeams} teams in database for {$teamMode} mode.";
        return false;
    }

    $reason = '';
    return true;
}

/**
 * Unbiased Fisher-Yates shuffle using cryptographically secure random_int().
 */
function fisherYatesShuffle(array &$items): void {
    $count = count($items);
    for ($i = $count - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        $temp = $items[$i];
        $items[$i] = $items[$j];
        $items[$j] = $temp;
    }
}

/**
 * Executes balanced random draw inside a single ACID database transaction.
 * Balanced algorithm supports both match modes:
 *
 * 1) 2 SQUADS (9 vs 9):
 *    - 8 Skilled players shuffled via Fisher-Yates with random_int -> 4 to each team.
 *    - 10 Regular players shuffled via Fisher-Yates with random_int -> 5 to each team.
 *    - Coin flip (random_int(0,1)) determines which team gets which half.
 *    - Result: exactly 4 Skilled + 5 Regular per team (9 per team).
 *
 * 2) 3 SQUADS (6 vs 6 vs 6):
 *    - 18 players divided into 3 squads of 6 players each.
 *    - 8 Skilled players shuffled via Fisher-Yates -> 3, 3, 2 across 3 packages.
 *    - 10 Regular players shuffled via Fisher-Yates -> 3, 3, 4 across 3 packages.
 *    - Package A: 3 Skilled + 3 Regular = 6 players
 *    - Package B: 3 Skilled + 3 Regular = 6 players
 *    - Package C: 2 Skilled + 4 Regular = 6 players
 *    - Packages shuffled via Fisher-Yates and randomly assigned to the 3 teams.
 *    - Result: every team gets exactly 6 players with fair, balanced skill distribution.
 *
 * Re-checks conditions inside transaction with row-level locks so double-clicks cannot run twice.
 */
function performTeamDraw(PDO $pdo, bool $isRedraw = false): array {
    ensureDrawSettings($pdo);
    ensureDatabaseTeamSupport($pdo);
    $pdo->beginTransaction();

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockClause = ($driver === 'sqlite') ? '' : 'FOR UPDATE';

        // 1. Verify match state
        $stateStmt = $pdo->query("SELECT state FROM match_state WHERE id = 1 {$lockClause}");
        $matchState = $stateStmt ? ($stateStmt->fetchColumn() ?: 'setup') : 'setup';
        if ($matchState !== 'setup') {
            throw new RuntimeException("Match is currently {$matchState}. Teams can only be drawn in 'setup' state.");
        }

        // 2. Verify draw state
        if (!$isRedraw) {
            $drawStmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'teams_drawn' {$lockClause}");
            $isDrawn = ($drawStmt ? $drawStmt->fetchColumn() : '0') === '1';
            if ($isDrawn) {
                throw new RuntimeException("Teams have already been drawn. Please use Redraw if you want to draw again.");
            }
        }

        // 3. Fetch and verify player counts
        $skilledStmt = $pdo->query("SELECT id, name, tier FROM players WHERE tier = 'skilled' ORDER BY id ASC");
        $skilled = $skilledStmt->fetchAll(PDO::FETCH_ASSOC);

        $regularStmt = $pdo->query("SELECT id, name, tier FROM players WHERE tier = 'regular' ORDER BY id ASC");
        $regular = $regularStmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($skilled) !== 8 || count($regular) !== 10) {
            throw new RuntimeException("Draw requires exactly 18 players: 8 Skilled and 10 Regular. Found " . count($skilled) . " Skilled and " . count($regular) . " Regular.");
        }

        $teamMode = getTeamMode($pdo);
        $caps = getTeamCaps($teamMode);
        $teamCount = $caps['team_count'];

        // 4. Fetch active teams (2 or 3 teams based on active mode)
        $teamsStmt = $pdo->prepare("SELECT id, name FROM teams ORDER BY id ASC LIMIT ?");
        $teamsStmt->bindValue(1, $teamCount, PDO::PARAM_INT);
        $teamsStmt->execute();
        $teams = $teamsStmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($teams) < $teamCount) {
            throw new RuntimeException("Expected at least {$teamCount} teams in the database for {$teamMode} mode.");
        }

        // 5. Fisher-Yates unbiased shuffle of both tiers
        fisherYatesShuffle($skilled);
        fisherYatesShuffle($regular);

        $assignedTeams = [];

        if ($teamMode === '3_teams') {
            // =========================================================================
            // 3 SQUADS (6 vs 6 vs 6)
            // Fair skill distribution:
            // 8 Skilled: 3, 3, 2
            // 10 Regular: 3, 3, 4
            // Package A: 3 Skilled + 3 Regular = 6 players
            // Package B: 3 Skilled + 3 Regular = 6 players
            // Package C: 2 Skilled + 4 Regular = 6 players
            // =========================================================================
            $pkgA = [
                'skilled' => array_slice($skilled, 0, 3),
                'regular' => array_slice($regular, 0, 3),
            ];
            $pkgB = [
                'skilled' => array_slice($skilled, 3, 3),
                'regular' => array_slice($regular, 3, 3),
            ];
            $pkgC = [
                'skilled' => array_slice($skilled, 6, 2),
                'regular' => array_slice($regular, 6, 4),
            ];

            $packages = [$pkgA, $pkgB, $pkgC];
            fisherYatesShuffle($packages);

            for ($i = 0; $i < 3; $i++) {
                $team = $teams[$i];
                $pkg = $packages[$i];
                $squad = array_merge($pkg['skilled'], $pkg['regular']);
                $assignedTeams[] = [
                    'id' => (int)$team['id'],
                    'name' => $team['name'],
                    'skilled' => $pkg['skilled'],
                    'regular' => $pkg['regular'],
                    'squad' => $squad,
                ];
            }
        } else {
            // =========================================================================
            // 2 SQUADS (9 vs 9)
            // Fair skill distribution:
            // 8 Skilled: 4 to Team 1, 4 to Team 2
            // 10 Regular: 5 to Team 1, 5 to Team 2
            // Coin flip determines which team gets which half
            // =========================================================================
            $team1GetsFirst = (random_int(0, 1) === 1);

            $t1Skilled = $team1GetsFirst ? array_slice($skilled, 0, 4) : array_slice($skilled, 4, 4);
            $t2Skilled = $team1GetsFirst ? array_slice($skilled, 4, 4) : array_slice($skilled, 0, 4);

            $t1Regular = $team1GetsFirst ? array_slice($regular, 0, 5) : array_slice($regular, 5, 5);
            $t2Regular = $team1GetsFirst ? array_slice($regular, 5, 5) : array_slice($regular, 0, 5);

            $assignedTeams[] = [
                'id' => (int)$teams[0]['id'],
                'name' => $teams[0]['name'],
                'skilled' => $t1Skilled,
                'regular' => $t1Regular,
                'squad' => array_merge($t1Skilled, $t1Regular),
            ];
            $assignedTeams[] = [
                'id' => (int)$teams[1]['id'],
                'name' => $teams[1]['name'],
                'skilled' => $t2Skilled,
                'regular' => $t2Regular,
                'squad' => array_merge($t2Skilled, $t2Regular),
            ];
        }

        // 6. Update players table inside transaction
        $now = date('Y-m-d H:i:s');
        $updPlayer = $pdo->prepare("UPDATE players SET team_id = ?, picked_at = ? WHERE id = ?");

        foreach ($assignedTeams as $aTeam) {
            foreach ($aTeam['squad'] as $p) {
                $updPlayer->execute([(int)$aTeam['id'], $now, (int)$p['id']]);
            }
        }

        // 7. Update settings table
        $drawnAtStr = date('Y-m-d H:i:s');
        $updSettings = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?");
        $updSettings->execute(['1', 'teams_drawn']);
        $updSettings->execute([$drawnAtStr, 'drawn_at']);

        // Redraw count increment
        $redrawStmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'redraw_count'");
        $currentRedraw = (int)($redrawStmt ? $redrawStmt->fetchColumn() : 0);
        $newRedrawCount = $isRedraw ? ($currentRedraw + 1) : 0;
        $updSettings->execute([(string)$newRedrawCount, 'redraw_count']);

        $pdo->commit();

        $formattedTeams = [];
        foreach ($assignedTeams as $aTeam) {
            $formattedTeams[] = [
                'id' => $aTeam['id'],
                'name' => $aTeam['name'],
                'skilled' => array_column($aTeam['skilled'], 'name'),
                'regular' => array_column($aTeam['regular'], 'name'),
                'total' => count($aTeam['squad']),
            ];
        }

        return [
            'success' => true,
            'team_mode' => $teamMode,
            'is_redraw' => $isRedraw,
            'redraw_count' => $newRedrawCount,
            'drawn_at' => $drawnAtStr,
            'teams' => $formattedTeams
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Swaps two players between opposing teams, strictly enforcing same-tier exchange.
 */
function performSwapPlayers(PDO $pdo, int $player1Id, int $player2Id): array {
    ensureDrawSettings($pdo);
    $pdo->beginTransaction();

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockClause = ($driver === 'sqlite') ? '' : 'FOR UPDATE';

        // 1. Match state check
        $stateStmt = $pdo->query("SELECT state FROM match_state WHERE id = 1 {$lockClause}");
        $matchState = $stateStmt ? ($stateStmt->fetchColumn() ?: 'setup') : 'setup';
        if ($matchState !== 'setup') {
            throw new RuntimeException("Cannot swap players while match is {$matchState}. Swapping is only allowed before match starts.");
        }

        // 2. Teams drawn check
        $drawStmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'teams_drawn' {$lockClause}");
        $isDrawn = ($drawStmt ? $drawStmt->fetchColumn() : '0') === '1';
        if (!$isDrawn) {
            throw new RuntimeException("Cannot swap players: teams have not been drawn yet.");
        }

        // 3. Fetch player 1 and player 2 with locks
        $pStmt = $pdo->prepare("SELECT id, name, tier, team_id FROM players WHERE id IN (?, ?) {$lockClause}");
        $pStmt->execute([$player1Id, $player2Id]);
        $players = $pStmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($players) !== 2) {
            throw new RuntimeException("Both players must exist to perform a swap.");
        }

        $p1 = ($players[0]['id'] == $player1Id) ? $players[0] : $players[1];
        $p2 = ($players[0]['id'] == $player2Id) ? $players[0] : $players[1];

        if (empty($p1['team_id']) || empty($p2['team_id'])) {
            throw new RuntimeException("Both players must already be assigned to a team to swap.");
        }

        // 4. Validate same tier
        if ($p1['tier'] !== $p2['tier']) {
            throw new RuntimeException("Cannot swap {$p1['name']} ({$p1['tier']}) with {$p2['name']} ({$p2['tier']}). Players must be in the SAME tier to keep fair balance.");
        }

        // 5. Validate different teams
        if ($p1['team_id'] === $p2['team_id']) {
            throw new RuntimeException("Players {$p1['name']} and {$p2['name']} are already on the same team.");
        }

        // 6. Swap team_id values
        $upd = $pdo->prepare("UPDATE players SET team_id = ? WHERE id = ?");
        $upd->execute([(int)$p2['team_id'], (int)$p1['id']]);
        $upd->execute([(int)$p1['team_id'], (int)$p2['id']]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => "Swapped {$p1['name']} and {$p2['name']} successfully.",
            'player1' => ['id' => (int)$p1['id'], 'name' => $p1['name'], 'tier' => $p1['tier'], 'new_team_id' => (int)$p2['team_id']],
            'player2' => ['id' => (int)$p2['id'], 'name' => $p2['name'], 'tier' => $p2['tier'], 'new_team_id' => (int)$p1['team_id']],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Resets team assignments back to waiting state.
 */
function performResetTeams(PDO $pdo): void {
    ensureDrawSettings($pdo);
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockClause = ($driver === 'sqlite') ? '' : 'FOR UPDATE';

        // 1. Match state check
        $stateStmt = $pdo->query("SELECT state FROM match_state WHERE id = 1 {$lockClause}");
        $matchState = $stateStmt ? ($stateStmt->fetchColumn() ?: 'setup') : 'setup';
        if ($matchState !== 'setup') {
            throw new RuntimeException("Cannot reset teams while match is {$matchState}. Reset match first.");
        }

        // 2. Clear player assignments
        $pdo->exec("UPDATE players SET team_id = NULL, picked_at = NULL");

        // 3. Reset settings
        $upd = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?");
        $upd->execute(['0', 'teams_drawn']);
        $upd->execute(['', 'drawn_at']);
        $upd->execute(['0', 'redraw_count']);

        if ($ownTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Head-to-Head rival pairing rules for skilled players based on official match sheet:
 * - Jimmy vs Oliver
 * - Jensen vs Eddie
 * - Maxy vs Kristian
 * - Spruu vs Marto
 * - Otis vs Maina
 */
function getPlayerRivalName(string $playerName): ?string {
    $pairs = [
        'jimmy'     => 'Oliver',
        'oliver'    => 'Jimmy',
        'olive'     => 'Jimmy',
        'jensen'    => 'Eddie',
        'eddie'     => 'Jensen',
        'eddy'      => 'Jensen',
        'maxy'      => 'Kristian',
        'max'       => 'Kristian',
        'kristian'  => 'Maxy',
        'christian' => 'Maxy',
        'spruu'     => 'Marto',
        'marto'     => 'Spruu',
        'otis'      => 'Maina',
        'maina'     => 'Otis',
    ];
    $clean = strtolower(trim($playerName));
    return $pairs[$clean] ?? null;
}

/**
 * Searches the database for the given player's paired rival opponent.
 */
function findRivalPlayer(PDO $pdo, string $playerName): ?array {
    $rivalName = getPlayerRivalName($playerName);
    if (!$rivalName) {
        return null;
    }

    $aliases = [$rivalName];
    $lower = strtolower($rivalName);
    if ($lower === 'oliver') $aliases[] = 'olive';
    if ($lower === 'olive') $aliases[] = 'oliver';
    if ($lower === 'eddie') $aliases[] = 'eddy';
    if ($lower === 'eddy') $aliases[] = 'eddie';
    if ($lower === 'kristian') $aliases[] = 'christian';
    if ($lower === 'christian') $aliases[] = 'kristian';
    if ($lower === 'maxy') $aliases[] = 'max';
    if ($lower === 'max') $aliases[] = 'maxy';

    $inClause = implode(',', array_fill(0, count($aliases), '?'));
    $params = array_map('strtolower', $aliases);

    $stmt = $pdo->prepare("SELECT id, name, team_id, tier, token FROM players WHERE LOWER(name) IN ($inClause) LIMIT 1");
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row ?: null;
}

// Admin Authentication
// Default Admin password is 'turf2026'
// Pre-calculated hash: password_hash('turf2026', PASSWORD_BCRYPT)
define('ADMIN_PASSWORD_HASH', '$2y$10$vKVf0gGKdsALFucdrgC.QeK3RigJU0okf7SoN4lQKKVrl9GlW2aYO');
define('ADMIN_SESSION_KEY', 'turf_admin_auth');

/**
 * Verifies admin password against default, env var, or bcrypt hash.
 */
function verifyAdminPassword(string $inputPassword): bool {
    $clean = trim($inputPassword);
    if (empty($clean)) {
        return false;
    }

    // 1. Default password match
    if (strtolower($clean) === 'turf2026') {
        return true;
    }

    // 2. Environment variable plain password match
    $envPass = getEnvVar('ADMIN_PASSWORD');
    if (!empty($envPass) && (hash_equals($envPass, $clean) || strtolower($envPass) === strtolower($clean))) {
        return true;
    }

    // 3. Bcrypt hash match
    $envHash = getEnvVar('ADMIN_PASSWORD_HASH') ?: ADMIN_PASSWORD_HASH;
    if (!empty($envHash) && password_verify($clean, $envHash)) {
        return true;
    }

    return false;
}

// Optional Base URL override (null = auto-detect from HTTP request)
define('APP_BASE_URL_OVERRIDE', getEnvVar('APP_BASE_URL'));

/**
 * Returns the current application base URL without trailing slash.
 */
function getAppBaseUrl(): string {
    if (defined('APP_BASE_URL_OVERRIDE') && !empty(APP_BASE_URL_OVERRIDE)) {
        return rtrim(APP_BASE_URL_OVERRIDE, '/');
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') 
        || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

    $protocol = $isHttps ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    
    // Determine path prefix (directory of index.php relative to document root)
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = dirname($scriptName);
    
    // Normalize if script is inside /admin subfolder
    if (substr($dir, -6) === '/admin' || substr($dir, -6) === '\\admin') {
        $dir = dirname($dir);
    }

    $path = trim(str_replace('\\', '/', $dir), '/');
    $baseUrl = $protocol . $host . ($path !== '' ? '/' . $path : '');
    
    return rtrim($baseUrl, '/');
}

/**
 * Helper to build player personalized pick URL.
 */
function getPlayerPickUrl(string $token): string {
    return getAppBaseUrl() . '/pick.php?t=' . urlencode($token);
}
