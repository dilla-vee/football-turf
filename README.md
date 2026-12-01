# ⚽ Turf Teams - Balanced Squad Selection & Matchday Operations

**Turf Teams** is a mobile-first web app designed for weekend football matches. Players no longer choose their own sides; instead, the admin clicks **"Select Teams"** and the system randomly and fairly assigns all 18 players into **Runda FC** and **Makongeni FC**, keeping the skill balance strictly fair (**4 Skilled + 5 Regular** on each squad).

Built with **PHP (no framework)**, **MySQL (InnoDB with row-level locking)**, and **vanilla HTML/CSS/JavaScript**, designed to run on **XAMPP** (`htdocs/turf-teams`).

---

## 🏆 New Matchday Flow

The application follows a streamlined matchday flow:

```
[1. Manage Roster]  -->  [2. Select Teams (Draw)]  -->  [3. Share Passes]  -->  [4. Players See Team]  -->  [5. Start Match]  -->  [6. Record Goals]  -->  [7. End Match]
  18 Players total         4 Skilled + 5 Regular           Personal Token         Reveal animation            Live server timer        Tap scorer/OG            MOTM & Ballon d'Or
  (8 Skilled, 10 Regular)  Fisher-Yates random draw        WhatsApp links         Names only (no tiers)       Locks team redraws       Auto minute sync         Match History
```

1. **Add / Review Players**:
   - Exactly 18 players: **8 Skilled** and **10 Regular**.
   - Admin manages names and skill tiers from the dashboard.
2. **Select Teams (The Draw)**:
   - Admin clicks the prominent **"Select Teams"** button.
   - Server runs an unbiased Fisher-Yates shuffle with cryptographic `random_int()` inside a single database transaction.
   - Guarantees exactly **4 Skilled + 5 Regular** (9 players total) on Runda FC and Makongeni FC every single time.
   - Includes a 5-second reveal animation modal (with skip option) showing players drawn into columns.
3. **Share Links**:
   - Each player has a unique, secure link (e.g. `/pick.php?t=...`).
   - Admin shares links via WhatsApp individually or uses **"Copy All Player Passes"**.
4. **Player Hub (`pick.php`, Mobile-First Sticky Bottom Tabs)**:
   - **Tab 1 — My Team**: Waiting screen before the draw (5s poll); reveal banner + full squads (names only, no tiers) + personal stats (Goals, Matches, Win Rate) after the draw.
   - **Tab 2 — Live**: Live scoreboard, server-synced clock (`MM:SS`), pulsing `LIVE` chip, newest-first goal feed with `(OG)` tags, score flash on goal, and automatic fallback to last match result when offline/idle. Shows optional Next Match date banner. Polls active tab every 3s.
   - **Tab 3 — Top Scorers**: Leaderboard ranked by total goals (own goals excluded), matches played, and goals per match (`G/M`), shared rank on ties, top-3 medals (🥇, 🥈, 🥉), viewer highlighted, **All Time / Last Match** toggle, and an **Own Goal Club** list.
   - **Tab 4 — History**: All-time Head-to-Head summary (`Runda Wins`, `Draws`, `Makongeni Wins`, `Total Goals`) and collapsible finished match cards with squad snapshots and side-by-side team goal timelines.
5. **Match Archives & Admin Goal Editor**:
   - **Start Match** creates a persistent row in `matches` and snapshots active squads into `match_players`.
   - **End Match** freezes duration and stores final scores/winner derived directly from `goals`.
   - **Start New Match** preserves all match history and goals while clearing the active scoreboard for the next game.
   - **Admin Matches & Goal Editor**: Edit or delete goals in any historical match (scores and Head-to-Head automatically recompute) and configure the **Next Match Date**.
   - **Protected Wipe**: Only **"Reset Everything"** (guarded by typed-word confirmation `RESET`) deletes archived matches and history.
6. **Post-Draw Controls (Admin in Setup State)**:
   - **Redraw Teams**: Clears assignments and runs a fresh balanced draw with the same 4 Skilled + 5 Regular rules. Tracks redraw count (*"Redraw Teams (3)"*).
   - **Swap Two Players**: Admin can exchange two players between teams, but **strictly within the same tier** (Skilled ↔ Skilled, Regular ↔ Regular). Server validates and blocks any cross-tier swaps.
   - **Reset Teams**: Clears team assignments and returns all player passes back to the waiting screen.
   - **Copy Teams for WhatsApp**: Outputs a clean, ready-to-paste text block (e.g. `Runda FC: Jimmy, Jensen... \nMakongeni FC: Oliver, Eddie...`).
   - **Lock on Player Edits**: Adding, editing, or deleting players is automatically blocked once teams are drawn until teams are reset.
6. **Start Match (`live`)**:
   - Enabled only after teams have been drawn.
   - Starting the match locks team assignments; Redraw and Swap are disabled once the match is live.
   - Server timestamp syncs the live clock (`MM:SS`) across all devices.
7. **Record Goals**:
   - Admin taps player card to log Goal (+1) or Own Goal (+1 for opponent).
   - Real-time score updates and goal feed with minute/second tracking.
8. **End Match (`finished`)**:
   - Freezes match clock and presents the full-time results banner, top scorer, and Ballon d'Or / MOTM Hall of Fame archives.

---

## 🎲 Draw Algorithm & Fairness

- **Skilled Pool**: 8 Skilled players shuffled using unbiased Fisher-Yates with `random_int(0, $i)`.
- **Regular Pool**: 10 Regular players shuffled using the same unbiased Fisher-Yates algorithm.
- **Fair Allocation**: A coin flip (`random_int(0, 1)`) determines which team receives which half.
- **ACID Transaction**: Executed in a single database transaction with row locks (`FOR UPDATE`). Re-checks match state and draw state so double-clicks cannot run duplicate draws.

---

## 🧪 Quick Test Checklist

To verify the balanced draw engine, player privacy, and match flow:

1. **Run Balanced Draw 20x Test Suite**:
   ```powershell
   C:\xampp\php\php.exe tests\test_draw_system.php
   ```
   *Confirms 20 consecutive random draws, verifying that EVERY single draw produces exactly 4 Skilled + 5 Regular per team, tests same-tier swap vs cross-tier rejection, reset teams, and live match locks (21/21 PASS).*

2. **Run Player API & Privacy Test Suite**:
   ```powershell
   C:\xampp\php\php.exe tests\test_player_api.php
   ```
   *Confirms that `api.php?action=pick` returns HTTP 403 Forbidden, and that player tiers are NEVER leaked to the player client (7/7 PASS).*

3. **Run Live Scoreboard Test Suite**:
   ```powershell
   C:\xampp\php\php.exe tests\test_match.php
   ```
   *Confirms 48 integration tests for start match, timer, goal recording, own goals, undo, delete, and match resets (48/48 PASS).*

4. **Run Match History & Ballon d'Or Test Suite**:
   ```powershell
   C:\xampp\php\php.exe tests\test_match_history.php
   ```
   *Confirms 22 integration tests for match archiving, top scorers, and MOTM awards (22/22 PASS).*

5. **Run Match Archives & Player Hub Test Suite**:
   ```powershell
   C:\xampp\php\php.exe tests\test_archive_and_hub.php
   ```
   *Simulates playing 2 full matches, verifies `Start New Match` preserves Match 1, validates Player Hub (`status`, `live`, `top_scorers` ties/medals/OG club, `history` head-to-head & timelines), tests admin goal edit/delete score recomputation, and verifies typed-word `RESET` confirmation (35/35 PASS).*

---

## 📁 Architecture

```text
turf-teams/
├── config.php                  # Database connection, draw engine (Fisher-Yates, swap, reset), caps
├── db.php                      # PDO singleton connection helper with auto-table sync & UTF8mb4
├── schema.sql                  # Complete database schema + seed data (18 players: 8 Skilled, 10 Regular)
├── migration.sql               # Incremental migration SQL for phpMyAdmin (draw settings & 18-player seed)
├── index.php                   # Welcome page with player pass jump & admin link
├── pick.php                    # Mobile-first player pass (waiting screen, reveal banner, live scoreboard)
├── api.php                     # Player API (status polling; self-pick blocked with HTTP 403)
├── api/
│   ├── match_state.php         # Dedicated match API (public state polling & admin match lifecycle/goals)
│   └── match_history.php       # Ballon d'Or & match history records API
├── admin/
│   ├── index.php               # Admin dashboard, Select Teams hero, draw reveal modal, live match board
│   └── api.php                 # Admin API (draw, redraw, swap, reset, CRUD, auth)
├── assets/
│   ├── css/
│   │   └── style.css           # Pitch-green/pure black theme, waiting pulse, reveal glow, scoreboard
│   └── js/
│       ├── app.js              # Player frontend (5s polling, waiting screen, team reveal)
│       ├── match.js            # Live scoreboard client module (3s polling, clock sync, goal feed)
│       ├── admin.js            # Admin dashboard (Select Teams, Redraw, Swap modal, WhatsApp export)
│       ├── admin_match.js      # Admin live match manager (tap goals, undo, edit, match lifecycle)
│       └── history.js          # Ballon d'Or & match archives UI
├── tests/
│   ├── test_draw_system.php    # 21 tests: 20x balanced draw, same-tier swap, security
│   ├── test_player_api.php     # 7 tests: 403 pick block & player tier privacy verification
│   ├── test_match.php          # 48 tests: match lifecycle, clock sync, goal management
│   └── test_match_history.php  # 22 tests: Ballon d'Or archives and MOTM
└── README.md                   # Setup guide, new flow documentation, and test checklist
```

---

## 🚀 Setup on XAMPP

### Step 1: Start XAMPP Services
1. Open the **XAMPP Control Panel**.
2. Click **Start** for **Apache** and **MySQL**.

### Step 2: Database Setup (Fresh Install OR Migration)

#### Option A: Fresh Database Install
1. Open your browser and go to **[http://localhost/phpmyadmin](http://localhost/phpmyadmin)**.
2. Click on the **Import** tab at the top.
3. Click **Choose File** and select `schema.sql` located inside `C:\xampp\htdocs\turf-teams\schema.sql`.
4. Click **Import** (or **Go**) at the bottom.

#### Option B: Upgrading an Existing Database (Migration for phpMyAdmin)
If you already have `turf_teams` running and want to add the scoreboard without losing existing players or picks:
1. Open **[http://localhost/phpmyadmin](http://localhost/phpmyadmin)** and click on the **turf_teams** database.
2. Click on the **Import** tab.
3. Choose `migration.sql` from `C:\xampp\htdocs\turf-teams\migration.sql`.
4. Click **Go** / **Import**. This creates the `match_state` and `goals` tables.

*(Alternatively, run from Windows command prompt:*
```powershell
C:\xampp\mysql\bin\mysql.exe -u root turf_teams < C:\xampp\htdocs\turf-teams\migration.sql
```
*)*

### Step 3: Match Flow (How to Test Live Scoreboard)

1. **Setup State (`setup`)**:
   - Players open their WhatsApp links (`pick.php?t=...`) and select their teams.
   - At the top of `pick.php`, the scoreboard displays `0 - 0` with the status `"Match not started"`.
   - In the Admin Dashboard (`admin/`), the **"Start Match"** button is disabled until 18 players have picked, showing *"Start Match (X players still to pick)"*.
2. **Start Match (`live`)**:
   - Once all 18 players have joined a team, the admin clicks **"⚽ Start Match"** (with confirm dialog).
   - The match transitions to `live`.
   - The server timestamp is saved as `started_at`, and the match clock begins ticking (`MM:SS`) on all phones.
   - Player picking is automatically locked to prevent changes during the game.
3. **Record Goals**:
   - On the admin live screen, tap any player's card from the Runda FC or Makongeni FC roster.
   - Select **"⚽ Goal (+1 for their team)"** or **"🔴 Own Goal (+1 for opponent, marked OG)"**.
   - The server automatically calculates and records the match minute from the live clock.
   - The score on all players' phones flashes/pulses and updates live every 3 seconds via `api/match_state.php`.
   - Admin can undo the most recent goal, edit a goal's minute, or delete an accidental entry.
4. **End Match (`finished`)**:
   - At full time, the admin clicks **"🏁 End Match"** (with confirm dialog).
   - The timer freezes at the final duration and no more goals can be added.
   - The **Final Results Screen** appears on both admin and player phones:
     - Big final score and FT duration.
     - Winner banner (*"🏆 Runda FC Win!"* or *"🤝 Match Drawn!"*).
     - Two-column scorer list with goal minutes and `(OG)` tags.
     - Golden Boot top scorer highlight.
   - Admin can click **"📋 Copy Result for WhatsApp"** to copy a clean formatted match report.
5. **Start New Match / Reset**:
   - Click **"🔄 Start New Match (Reset Scoreboard)"** to clear goals and reset the match state to `setup` while **preserving player team picks**.
   - Or click **"⚠️ Reset All Picks"** to reset everything from scratch.

### Step 4: Verify Installation
Open **[http://localhost/turf-teams/](http://localhost/turf-teams/)** in your browser.

- **Admin Dashboard**: `http://localhost/turf-teams/admin/`
  - Default Password: **`turf2026`**
- **Sample Skilled Player Link**:
  `http://localhost/turf-teams/pick.php?t=291c9104b29acd1934f2b669771c13ba` (Jimmy)
- **Sample Regular Player Link**:
  `http://localhost/turf-teams/pick.php?t=3622253a346bf02104f96b34f9193e8a` (Josee)

---

## 📱 How to Make Links Reachable by Friends on Their Phones

Since friends will open their links from WhatsApp on their phones, `localhost` will not work on their mobile devices. Choose either of the two easy options below:

### Option A: Local Wi-Fi Network (Same Wi-Fi Router)

1. Find your computer's local IP address on Windows:
   - Open PowerShell and run:
     ```powershell
     ipconfig
     ```
   - Look for **IPv4 Address** (e.g. `192.168.1.50`).
2. Connect your phone to the **same Wi-Fi network**.
3. Open the Admin Dashboard: `http://localhost/turf-teams/admin/`
4. In the **"Shareable Base URL"** bar, enter:
   ```text
   http://192.168.1.50/turf-teams
   ```
   and click **Save URL**.
5. All "Copy Link" and "Share on WhatsApp" buttons will immediately use this IP address.

### Option B: Free Public Tunnel (Ngrok or Cloudflare)

To share links across mobile data (4G/5G) or when friends are not on your Wi-Fi:

1. Download and run **Ngrok**:
   ```bash
   ngrok http 80
   ```
2. Ngrok provides a public HTTPS forwarding address (e.g. `https://a1b2c3d4.ngrok-free.app`).
3. In the Admin Dashboard (`admin/`), set the **Shareable Base URL** to:
   ```text
   https://a1b2c3d4.ngrok-free.app/turf-teams
   ```
   and click **Save URL**.
4. Now, any link shared to WhatsApp can be opened by anyone from anywhere in the world!

---

## 💬 WhatsApp Integration Features

- **Share on WhatsApp (`wa.me`)**:
  Clicking "Share" next to any player opens WhatsApp with a pre-filled message:
  ```text
  Hey Brian Ochieng, pick your side for Saturday: http://192.168.1.50/turf-teams/pick.php?t=a1b2c3d4e5f678901234567890abcdef
  ```
- **Copy All Links**:
  Outputs a formatted list of all 18 players and links:
  ```text
  Brian Ochieng - http://.../pick.php?t=...
  Kevin Mwangi - http://.../pick.php?t=...
  ...
  ```
- **Export Final Match Squad**:
  Formats the rosters into a WhatsApp group announcement:
  ```text
  ⚽ *TURF TEAMS - SATURDAY MATCH SQUADS* ⚽
  📅 Saturday Match | Balanced Squads

  🟢 *RUNDA FC* (9/9)
  1. Brian Ochieng (Skilled)
  2. Kevin Mwangi (Skilled)
  3. Dennis Kipchumba (Skilled)
  4. Eric Otieno (Skilled)
  5. Samuel Karanja (Regular)
  6. David Njoroge (Regular)
  7. George Maina (Regular)
  8. Joseph Kamau (Regular)
  9. Peter Omondi (Regular)

  🔵 *MAKONGENI FC* (9/9)
  1. Alex Kimani (Skilled)
  2. Victor Wanyama (Skilled)
  3. Collins Kiprop (Skilled)
  4. Michael Olunga (Skilled)
  5. Evans Mutua (Regular)
  6. Antony Wekesa (Regular)
  7. Daniel Gitau (Regular)
  8. Francis Kibet (Regular)
  9. James Baraza (Regular)

  🔥 *Game on! Please be at the turf 15 minutes before kickoff.*
  ```

---

## 🧪 Running the Automated Test Suite

Run the test suite from PowerShell:
```powershell
& "C:\xampp\php\php.exe" tests/test_suite.php
& "C:\xampp\php\php.exe" tests/test_concurrency.php
```

Both tests verify:
- Clean database seeding
- Tier privacy (no tier badges leaked to player API)
- Correct viewer spot calculations (4 skilled / 5 regular)
- Invalid token 404 response
- Single choice lock permanence
- Hard caps enforcement (5th skilled player rejected; 6th regular player rejected)
- Auto-selection of single remaining option
- Admin lock toggle & reset functions
- Admin player CRUD
- Concurrent row-locking mutual exclusion (`SELECT ... FOR UPDATE`)
