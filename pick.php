<?php
/**
 * Turf Teams - Player Hub
 * Mobile-first player portal identified by personal token link.
 * Features 4 sticky bottom tabs: My Team, Live, Top Scorers, History.
 */

require_once __DIR__ . '/config.php';

$token = trim($_GET['t'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#080c14">
    <title>Turf Teams - Player Hub</title>
    <link rel="stylesheet" href="assets/css/style.css?v=20261201c">
    <script src="assets/js/icons.js?v=20261201c"></script>
</head>
<body>
    <!-- Reconnecting / Offline Banner -->
    <div id="reconnectingBanner" class="reconnecting-banner" style="display:none;" role="alert">
        <span id="reconnectBannerIcon"></span>
        <span>Reconnecting to match server...</span>
    </div>

    <!-- Toast Notification Container -->
    <div class="toast-container" id="toastContainer" aria-live="polite"></div>

    <div class="container has-bottom-nav">
        <!-- App Header -->
        <header class="app-header">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                <div class="brand-badge"><span class="badge-dot"></span> PLAYER HUB</div>
                <button type="button" class="theme-toggle-btn" onclick="TurfTheme.toggle()" aria-label="Toggle theme"></button>
            </div>
            <h1 class="app-title">TURF TEAMS</h1>
            <p class="app-subtitle">Balanced Squads • Live Scoreboard • Match Archives</p>
        </header>

        <!-- Initial Loading View -->
        <div id="loadingView" style="text-align:center; padding:3.5rem 1rem;">
            <div class="poll-dot" style="width:18px; height:18px; margin:0 auto 1.25rem; display:block;"></div>
            <p id="loadingStatusText" style="color:var(--text-secondary); font-size:0.95rem;">Checking your match pass...</p>
        </div>

        <!-- Friendly Error View (Invalid Token / Connection Issue) -->
        <div id="errorView" class="error-screen" style="display:none;">
            <div class="error-icon" id="errorIconBox"></div>
            <h2 class="error-title" id="errorTitle">Match Pass Invalid</h2>
            <p class="error-desc" id="errorDesc">
                This personal link is invalid, expired, or was altered. Please check the WhatsApp link sent by the match organizer.
            </p>
            <div style="display:flex; gap:0.75rem; justify-content:center; flex-wrap:wrap; margin-top:1.25rem;">
                <button type="button" id="retryLoadBtn" class="btn btn-primary" style="display:none; padding:0.6rem 1.25rem;">Try Again</button>
                <a href="index.php" class="btn btn-outline" style="padding:0.6rem 1.25rem;">Back to Home</a>
            </div>
        </div>

        <!-- Main Player App View -->
        <main id="appView" style="display:none;">
            <!-- Player Identification Bar -->
            <section class="player-welcome-card" style="margin-bottom:1.25rem;">
                <span class="welcome-label">Player Pass</span>
                <div class="player-name-display" id="playerNameDisplay">Loading...</div>
            </section>

            <!-- ==========================================
                 TAB 1: MY TEAM
                 ========================================== -->
            <div id="tabViewMyTeam" class="player-tab-view active">
                <!-- State 1: Before the Draw (Waiting Screen) -->
                <section id="waitingSection" class="admin-card" style="display:none; text-align:center; padding:2.75rem 1.25rem; margin-bottom:1.5rem; border:1px solid var(--border-pitch);">
                    <div style="display:flex; justify-content:center; align-items:center; margin-bottom:1.25rem;">
                        <div class="waiting-pulse-dot"></div>
                    </div>
                    <h2 style="font-size:1.35rem; font-weight:800; color:var(--text-primary); margin:0 0 0.5rem 0; letter-spacing:-0.02em;">
                        Teams have not been drawn yet
                    </h2>
                    <p style="color:var(--text-secondary); font-size:0.92rem; max-width:380px; margin:0 auto 1.25rem; line-height:1.5;">
                        The match organizer will draw balanced squads shortly. Check back soon.
                    </p>
                    <div class="polling-status" style="justify-content:center; margin:0;">
                        <span class="poll-dot"></span>
                        <span>Auto-checking every 5 seconds</span>
                    </div>
                </section>

                <!-- State 2: After the Draw (Reveal Screen) -->
                <section id="revealedSection" style="display:none;">
                    <!-- Reveal Banner: "You are on Runda FC" -->
                    <div id="revealBanner" class="reveal-banner">
                        <span style="font-size:0.8rem; font-weight:700; letter-spacing:0.06em; text-transform:uppercase; color:var(--text-secondary);">Your Assigned Squad</span>
                        <h2 class="reveal-team-title" id="revealTeamName">Runda FC</h2>
                        <p style="color:var(--text-secondary); font-size:0.85rem; margin:0.35rem 0 0 0;" id="revealSubtext">
                            Balanced draw confirmed. See your full squad below!
                        </p>
                    </div>

                    <!-- Personal Stats Card -->
                    <section class="personal-stats-grid" id="personalStatsContainer">
                        <div class="personal-stat-card">
                            <div class="personal-stat-val" id="myStatGoals">0</div>
                            <div class="personal-stat-label">Goals Scored</div>
                        </div>
                        <div class="personal-stat-card">
                            <div class="personal-stat-val" id="myStatMatches">0</div>
                            <div class="personal-stat-label">Matches</div>
                        </div>
                        <div class="personal-stat-card">
                            <div class="personal-stat-val" id="myStatWinRate">0%</div>
                            <div class="personal-stat-label">Win Rate</div>
                        </div>
                    </section>

                    <!-- Squads Grid: Both Full Team Lists (Names Only, Viewer Highlighted) -->
                    <div class="teams-grid" id="teamsGrid" style="margin-bottom:1.5rem;">
                        <!-- Injected dynamically via assets/js/app.js -->
                    </div>

                    <div class="polling-status" id="pollIndicator" style="justify-content:center; margin-bottom:1rem;">
                        <span class="poll-dot"></span>
                        <span>Live squad sync active • Auto-refreshes every 5s</span>
                    </div>
                </section>
            </div>

            <!-- ==========================================
                 TAB 2: LIVE
                 ========================================== -->
            <div id="tabViewLive" class="player-tab-view">
                <!-- Optional Scheduled Next Match Banner -->
                <div id="liveNextMatchBanner" class="admin-card" style="display:none; padding:0.75rem 1rem; margin-bottom:1rem; border-left:3px solid var(--grass-light); align-items:center; gap:0.5rem;">
                    <span id="liveNextMatchIcon"></span>
                    <div style="font-size:0.85rem;">
                        <span style="color:var(--text-secondary);">Next Match:</span> <strong id="liveNextMatchDateText" style="color:var(--text-primary);"></strong>
                    </div>
                </div>

                <!-- Live Scoreboard Card -->
                <div class="admin-card" id="liveScoreboardCard" style="margin-bottom:1.25rem; text-align:center; padding:1.5rem 1rem;">
                    <!-- Live / Final Status Chip -->
                    <div style="margin-bottom:0.75rem; display:flex; justify-content:center;">
                        <div id="liveStatusChip" class="tier-badge" style="background:#059669; color:#fff; font-weight:800; font-size:0.75rem; letter-spacing:0.06em; padding:0.3rem 0.75rem; display:inline-flex; align-items:center; gap:0.4rem;">
                            <span class="live-tab-dot" style="position:static; display:inline-block;"></span>
                            <span id="liveStatusText">LIVE MATCH</span>
                        </div>
                    </div>

                    <!-- Server Synced Clock -->
                    <div id="liveClockDisplay" style="font-size:2.2rem; font-weight:900; font-family:var(--font-mono); letter-spacing:0.04em; color:var(--text-primary); margin-bottom:1rem;">
                        00:00
                    </div>

                    <!-- Side-by-side Scores -->
                    <div id="liveScoresContainer" style="display:grid; grid-template-columns:1fr auto 1fr; align-items:center; gap:1rem; margin-bottom:0.5rem;">
                        <div style="text-align:right;">
                            <div id="liveTeam1Name" style="font-size:1.05rem; font-weight:800; color:#34d399;">Runda FC</div>
                            <div id="liveTeam1Score" style="font-size:3.5rem; font-weight:900; font-family:var(--font-mono); line-height:1; color:var(--text-primary);">0</div>
                        </div>
                        <div style="font-size:1.5rem; font-weight:800; color:var(--text-dim); padding:0 0.5rem;">-</div>
                        <div style="text-align:left;">
                            <div id="liveTeam2Name" style="font-size:1.05rem; font-weight:800; color:#60a5fa;">Makongeni FC</div>
                            <div id="liveTeam2Score" style="font-size:3.5rem; font-weight:900; font-family:var(--font-mono); line-height:1; color:var(--text-primary);">0</div>
                        </div>
                    </div>
                </div>

                <!-- Last Match Fallback Card (When no match is live) -->
                <div id="lastMatchFallbackCard" class="admin-card" style="display:none; padding:1.25rem; margin-bottom:1.25rem; text-align:center; border:1px solid var(--border-pitch);">
                    <div style="font-size:0.8rem; font-weight:800; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.4rem;">
                        Most Recent Result
                    </div>
                    <div id="lastMatchDetailsText" style="font-size:1.2rem; font-weight:900; margin-bottom:0.25rem;">
                        Runda FC 0 - 0 Makongeni FC
                    </div>
                    <div id="lastMatchSubtext" style="font-size:0.85rem; color:var(--text-secondary);"></div>
                </div>

                <!-- Live Goal Feed -->
                <div class="admin-card" style="padding:1.25rem;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                        <h3 style="font-size:1rem; font-weight:800; margin:0; display:flex; align-items:center; gap:0.4rem;">
                            <span id="liveFeedTitleIcon"></span> Live Goal Feed
                        </h3>
                        <span id="liveGoalCountBadge" class="tier-badge tier-regular" style="font-size:0.75rem;">0 Goals</span>
                    </div>

                    <div id="liveGoalsFeedList" style="display:flex; flex-direction:column; gap:0.5rem;">
                        <div style="text-align:center; padding:1.5rem; color:var(--text-dim); font-size:0.9rem;">
                            No goals scored yet in this match.
                        </div>
                    </div>
                </div>

                <div class="polling-status" style="justify-content:center; margin-top:1.25rem;">
                    <span class="poll-dot"></span>
                    <span>Live match feed active • Polling every 3s</span>
                </div>
            </div>

            <!-- ==========================================
                 TAB 3: TOP SCORERS
                 ========================================== -->
            <div id="tabViewTopScorers" class="player-tab-view">
                <!-- Scope Pill Toggle: All Time vs Last Match -->
                <div style="display:flex; justify-content:center; margin-bottom:1.25rem;">
                    <div class="scope-toggle-bar">
                        <button type="button" class="scope-toggle-btn active" id="btnScopeAllTime">All Time</button>
                        <button type="button" class="scope-toggle-btn" id="btnScopeLastMatch">Last Match</button>
                    </div>
                </div>

                <!-- Scorers Leaderboard List -->
                <div class="admin-card" style="padding:1.25rem; margin-bottom:1.5rem;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem; padding:0 0.5rem;">
                        <span style="font-size:0.75rem; font-weight:800; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.05em;">Rank & Player</span>
                        <span style="font-size:0.75rem; font-weight:800; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.05em;">Goals (G/M)</span>
                    </div>
                    <div id="topScorersList" class="leaderboard-list">
                        <div style="text-align:center; padding:1.5rem; color:var(--text-dim);">Loading top scorers...</div>
                    </div>
                </div>

                <!-- Own Goal Club -->
                <div class="admin-card" style="padding:1.25rem;">
                    <div style="display:flex; align-items:center; gap:0.4rem; margin-bottom:0.75rem;">
                        <span id="ownGoalClubIcon"></span>
                        <h3 style="font-size:0.95rem; font-weight:800; margin:0; color:#f87171;">Own Goal Club</h3>
                    </div>
                    <p style="color:var(--text-secondary); font-size:0.82rem; margin:0 0 0.75rem 0;">
                        Own goals do not count toward personal goal tallies, but the hall of infamy remembers.
                    </p>
                    <div id="ownGoalClubList" style="display:flex; flex-direction:column; gap:0.35rem;">
                        <div style="color:var(--text-dim); font-size:0.85rem; padding:0.5rem 0;">No own goals recorded yet.</div>
                    </div>
                </div>
            </div>

            <!-- ==========================================
                 TAB 4: HISTORY
                 ========================================== -->
            <div id="tabViewHistory" class="player-tab-view">
                <!-- Head to Head Summary Card -->
                <section class="h2h-summary-card">
                    <div style="font-size:0.75rem; font-weight:800; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.06em; text-align:center; margin-bottom:0.75rem;">
                        All-Time Head-to-Head
                    </div>
                    <div class="h2h-metrics-grid">
                        <div class="h2h-score-col">
                            <div class="h2h-team-name" style="color:#34d399;">Runda FC</div>
                            <div class="h2h-wins-val" id="h2hRundaWins">0</div>
                            <span style="font-size:0.75rem; color:var(--text-secondary);">Wins</span>
                        </div>
                        <div class="h2h-draws-col">
                            <div style="font-size:1.2rem; font-weight:900; font-family:var(--font-mono); color:var(--text-primary);" id="h2hDraws">0</div>
                            <span style="font-size:0.72rem; text-transform:uppercase; color:var(--text-dim);">Draws</span>
                        </div>
                        <div class="h2h-score-col">
                            <div class="h2h-team-name" style="color:#60a5fa;">Makongeni FC</div>
                            <div class="h2h-wins-val" id="h2hMakoWins">0</div>
                            <span style="font-size:0.75rem; color:var(--text-secondary);">Wins</span>
                        </div>
                    </div>
                    <div style="text-align:center; margin-top:0.75rem; font-size:0.8rem; color:var(--text-secondary); border-top:1px solid var(--border-pitch); padding-top:0.6rem;">
                        <span id="h2hTotalMatches">0</span> Matches Played • <span id="h2hTotalGoals">0</span> Goals Scored
                    </div>
                </section>

                <!-- Finished Match Cards -->
                <div style="font-size:0.9rem; font-weight:800; color:var(--text-primary); margin-bottom:0.75rem; display:flex; align-items:center; gap:0.4rem;">
                    <span id="historyMatchListIcon"></span> Archived Match Cards
                </div>
                <div id="historyMatchesList">
                    <div style="text-align:center; padding:1.5rem; color:var(--text-dim);">Loading match archives...</div>
                </div>
            </div>
        </main>
    </div>

    <!-- Sticky Bottom Navigation Bar -->
    <nav class="bottom-nav-bar" id="playerBottomNav" role="navigation" aria-label="Player Hub Navigation" style="display:none;">
        <button type="button" class="bottom-tab-btn active" data-tab="my_team" id="tabBtnMyTeam">
            <span class="bottom-tab-icon" id="tabIconMyTeam"></span>
            <span>My Team</span>
        </button>
        <button type="button" class="bottom-tab-btn" data-tab="live" id="tabBtnLive">
            <span class="bottom-tab-icon" id="tabIconLive">
                <span id="tabIconLiveSvg" style="display:inline-flex;"></span>
                <span class="live-tab-dot" id="liveTabDot" style="display:none;"></span>
            </span>
            <span>Live</span>
        </button>
        <button type="button" class="bottom-tab-btn" data-tab="top_scorers" id="tabBtnTopScorers">
            <span class="bottom-tab-icon" id="tabIconTopScorers"></span>
            <span>Top Scorers</span>
        </button>
        <button type="button" class="bottom-tab-btn" data-tab="history" id="tabBtnHistory">
            <span class="bottom-tab-icon" id="tabIconHistory"></span>
            <span>History</span>
        </button>
    </nav>

    <!-- Application Scripts -->
    <script src="assets/js/app.js?v=20261201c"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (window.TurfIcons) {
                const setIcon = (id, iconName, opts = {}) => {
                    const el = document.getElementById(id);
                    if (el) el.innerHTML = TurfIcons.icon(iconName, opts);
                };

                setIcon('errorIconBox', 'alert', { width: 48, height: 48 });
                setIcon('reconnectBannerIcon', 'alert', { width: 16, height: 16 });
                setIcon('liveNextMatchIcon', 'clock', { width: 16, height: 16 });
                setIcon('liveFeedTitleIcon', 'ball', { width: 16, height: 16 });
                setIcon('ownGoalClubIcon', 'alert', { width: 16, height: 16 });
                setIcon('historyMatchListIcon', 'trophy', { width: 16, height: 16 });

                // Bottom Tab Icons
                setIcon('tabIconMyTeam', 'users', { width: 19, height: 19 });
                setIcon('tabIconLiveSvg', 'radio', { width: 19, height: 19 });
                setIcon('tabIconTopScorers', 'trophy', { width: 19, height: 19 });
                setIcon('tabIconHistory', 'clock', { width: 19, height: 19 });
            }
        });
    </script>
</body>
</html>
