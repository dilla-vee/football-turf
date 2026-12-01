# Player Hub & Match Archives Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

Extend the existing Turf Teams app (PHP, MySQL/PostgreSQL, vanilla JS, XAMPP/Render) to add a permanent match archiving system and convert `pick.php` into a mobile-first **Player Hub** featuring sticky bottom tabs (My Team, Live, Top Scorers, History).

---

## 1. Database Schema & Architecture

### Tables
1. **`matches`**:
   - `id`: INT AUTO_INCREMENT PRIMARY KEY (or SERIAL for PostgreSQL)
   - `played_on`: DATE NOT NULL DEFAULT CURRENT_DATE
   - `started_at`: DATETIME NULL
   - `ended_at`: DATETIME NULL
   - `duration_seconds`: INT NOT NULL DEFAULT 0
   - `runda_score`: INT NOT NULL DEFAULT 0
   - `makongeni_score`: INT NOT NULL DEFAULT 0
   - `winner`: VARCHAR(50) NULL
   - `status`: ENUM('live', 'finished') NOT NULL DEFAULT 'finished'
   - `team_mode`: VARCHAR(16) NOT NULL DEFAULT '2_teams'
   - `created_at`: DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP

2. **`match_players`**:
   - `match_id`: INT NOT NULL REFERENCES `matches(id)` ON DELETE CASCADE
   - `player_id`: INT NOT NULL REFERENCES `players(id)` ON DELETE CASCADE
   - `team_id`: INT NOT NULL REFERENCES `teams(id)` ON DELETE CASCADE
   - PRIMARY KEY (`match_id`, `player_id`)
   - Captures snapshot of which squad each player was on for that match.

3. **`goals`**:
   - Add column `match_id`: INT NULL REFERENCES `matches(id)` ON DELETE CASCADE
   - Add index: `idx_goals_match_player (match_id, player_id)`

4. **`settings`**:
   - `next_match_date`: VARCHAR(100) NULL DEFAULT ''
   - `active_match_id`: VARCHAR(32) NULL DEFAULT ''

---

## Proposed File Map

- **`migration.sql`**: Full DDL and data migration script for MySQL.
- **`supabase_migration.sql`**: Dual-compatible PostgreSQL DDL and migration script.
- **`config.php`**: `ensureMatchArchiveTables()`, `recomputeMatchScore()`, `getHeadToHeadStats()`.
- **`api/match_state.php`**: Start match (create `matches` row & snapshot `match_players`), record goal (store `match_id`), end match (update `matches`), reset match / start new match (retain archive).
- **`api.php`**:
  - `action=status` (My Team tab data + viewer personal stats: goals, matches, win rate)
  - `action=live` (Live scoreboard, clock, goal feed, last match fallback, next match date)
  - `action=top_scorers` (Leaderboard with tied ranks, medals, personal highlight, scope toggle, own goal club)
  - `action=history` (Head-to-head summary, finished match cards with squads and side-by-side goal timeline)
- **`admin/api.php`**:
  - `action=matches`: List matches
  - `action=match_edit_goal`: Edit goal minute across any match
  - `action=match_delete_goal`: Delete goal from any match + recompute scores
  - `action=set_next_match`: Update next match date/time
  - `action=reset_all`: Strict typed-word verification (`confirm === 'RESET'`)
- **`admin/index.php`**: Admin Matches modal/tab, edit/delete goals across matches, next match date input, typed-word reset prompt.
- **`pick.php`**: Mobile-first Player Hub layout with sticky bottom tab bar (My Team, Live, Top Scorers, History), skeleton loaders, reconnecting banner.
- **`assets/js/app.js`**: Player Hub controller, tab navigation, tab-aware polling (5s on My Team, 3s on Live, lazy-load on Top Scorers / History), personal stats, live score flash.
- **`assets/css/style.css`**: Bottom tab navigation, medals styling, side-by-side timeline, mobile responsive polish.
- **`tests/test_archive_and_hub.php`**: Automated test playing 2 matches, verifying rankings, history, head-to-head, and retention after Start New Match.
- **`README.md`**: Updated documentation.

---

## Tasks

### Task 1: Database Migration & Dual-Compatibility
- [ ] Create `matches`, `match_players`, add `match_id` to `goals` in `migration.sql` and `supabase_migration.sql`.
- [ ] Add `ensureMatchArchiveTables(PDO $pdo)` to `config.php` ensuring auto-healing across MySQL and PostgreSQL.
- [ ] Migrate any existing goals / match history into `matches` and `match_players`.

### Task 2: Backend Match Lifecycle & Goal Derivation
- [ ] Update `handleStartMatch`: Creates a `matches` entry with `status='live'`, snapshots assigned players to `match_players`, sets `active_match_id`.
- [ ] Update `handleRecordGoal`: Associates new goal with `active_match_id`.
- [ ] Update `handleEndMatch`: Computes final `runda_score`, `makongeni_score`, and `winner` derived from `goals`, updates `matches`.
- [ ] Update `handleResetMatch` ("Start New Match"): Closes out previous match if not finished, clears active scoreboard, preserves all history in `matches` and `match_players`.
- [ ] Add `handleResetAll` typed-word confirmation: Only deletes matches and history if payload includes `confirm === 'RESET'`.

### Task 3: Player Hub API Endpoints in `api.php`
- [ ] `action=status`: Returns viewer player information, assigned squad, draw state, and personal stats (all-time goals, matches played, win rate percentage). Never returns tier badges.
- [ ] `action=live`: Returns live match status, server clock timestamps, live goals feed (newest first, OG tagged and credited to opponent), last match result fallback if not live, and `next_match_date`.
- [ ] `action=top_scorers`: Returns leaderboard ranked by total goals (excluding own goals), matches played, goals per match (G/M), shared rank for ties, medals for top 3, viewer row highlighted. Supports `scope=all_time` and `scope=last_match`. Returns "Own Goal Club" roster.
- [ ] `action=history`: Returns head-to-head summary (Runda wins, Makongeni wins, draws, total goals) and finished match cards with squad snapshots and side-by-side goal timelines.

### Task 4: Admin Matches Management & Next Match Date
- [ ] Add `admin/api.php?action=matches` returning all archived matches with their goals and squad snapshots.
- [ ] Add `admin/api.php?action=match_edit_goal` and `match_delete_goal`: Modifies/deletes a goal from any match and recomputes `matches.runda_score`, `makongeni_score`, and `winner`.
- [ ] Add `admin/api.php?action=set_next_match` to save `next_match_date`.
- [ ] Update Admin UI in `admin/index.php` and `assets/js/admin.js` to manage matches, edit/delete goals, set next match date, and require typing "RESET" to wipe everything.

### Task 5: Player Hub Frontend UI & Mobile Bottom Navigation
- [ ] Update `pick.php`: Add sticky bottom tab bar with 4 tabs:
  - 1. My Team (Icon: Users)
  - 2. Live (Icon: Radio with live pulsing dot)
  - 3. Top Scorers (Icon: Trophy)
  - 4. History (Icon: Clock)
- [ ] Implement Tab 1 (My Team): Waiting screen before draw; squad reveal after draw; viewer highlighted; personal stats card (Goals, Matches, Win Rate).
- [ ] Implement Tab 2 (Live): Server-synced clock, scoreboard, score flash on goal change, live goal feed (newest first, OG tagged), last match fallback, reconnecting banner on network failure, next match badge.
- [ ] Implement Tab 3 (Top Scorers): Medals for top 3, shared ranks for ties, matches played & goals per match, viewer row highlighted, All Time / Last Match pill toggle, Own Goal Club.
- [ ] Implement Tab 4 (History): Head-to-head summary cards on top, match cards with collapsible accordion showing squad snapshots and side-by-side team goal timelines with minutes.
- [ ] Implement tab-aware polling: Poll only active tab (5s on My Team if waiting, 3s on Live if live, static on other tabs).
- [ ] Add styling in `assets/css/style.css` for bottom navigation bar, medals, timeline, and score flashes.

### Task 6: Automated Verification & Documentation
- [ ] Write `tests/test_archive_and_hub.php`:
  - Plays Match 1 (records goals, ends match).
  - Verifies Match 1 is archived in `matches` and `match_players`.
  - Starts Match 2 (verifies Match 1 is preserved).
  - Records goals in Match 2 and ends match.
  - Verifies head-to-head stats, top scorers rankings, and personal player stats.
  - Tests editing/deleting a goal in an archived match and recomputing scores.
  - Tests "Reset everything" requires typing "RESET".
- [ ] Sync workspace files to `C:\xampp\htdocs\turf-teams\`.
- [ ] Update `README.md` with new features, API details, and test instructions.
- [ ] Push to `origin/main` for Render deployment.
