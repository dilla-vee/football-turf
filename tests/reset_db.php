<?php
require_once __DIR__ . '/../db.php';
$pdo = getDb();
ensureDatabaseTeamSupport($pdo);
ensureDrawSettings($pdo);
$pdo->exec("UPDATE players SET team_id = NULL, picked_at = NULL");
$pdo->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'teams_drawn'");
$pdo->exec("UPDATE settings SET setting_value = '' WHERE setting_key = 'drawn_at'");
$pdo->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'redraw_count'");
$pdo->exec("UPDATE match_state SET state = 'setup', started_at = NULL, ended_at = NULL WHERE id = 1");
$pdo->exec("DELETE FROM goals");
echo "DB successfully reset to clean setup state.\n";
