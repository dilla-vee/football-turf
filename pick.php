<?php
/**
 * Turf Teams - Player Selection Page
 * Personalized player team picker identified by URL token.
 */

require_once __DIR__ . '/config.php';

$token = trim($_GET['t'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="theme-color" content="#080c14">
    <title>Turf Teams - Squad Selection</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <script src="assets/js/icons.js"></script>
</head>
<body>
    <!-- Toast Notification Container -->
    <div class="toast-container" id="toastContainer" aria-live="polite"></div>

    <div class="container">
        <!-- App Header -->
        <header class="app-header">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                <div class="brand-badge"><span class="badge-dot"></span> MATCHDAY SQUAD SELECTION</div>
                <button type="button" class="theme-toggle-btn" onclick="TurfTheme.toggle()" aria-label="Toggle theme"></button>
            </div>
            <h1 class="app-title">TURF TEAMS</h1>
            <p class="app-subtitle">Balanced Squads • Fair Competition</p>
        </header>

        <!-- Initial Loading State -->
        <div id="loadingView" style="text-align:center; padding:3rem 1rem;">
            <div class="poll-dot" style="width:16px; height:16px; margin:0 auto 1rem; display:block;"></div>
            <p id="loadingStatusText" style="color:var(--text-secondary); font-size:0.95rem;">Checking your match pass...</p>
        </div>

        <!-- Friendly Error State (Invalid Token / Connection Issue) -->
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
            <!-- Player Identification Card -->
            <section class="player-welcome-card" style="margin-bottom:1.5rem;">
                <span class="welcome-label">Player Pass</span>
                <div class="player-name-display" id="playerNameDisplay">Loading...</div>
            </section>

            <!-- State 1: Before the Draw (Waiting Screen) -->
            <section id="waitingSection" class="admin-card" style="display:none; text-align:center; padding:2.5rem 1.25rem; margin-bottom:1.5rem; border:1px solid var(--border-pitch);">
                <div style="display:flex; justify-content:center; align-items:center; margin-bottom:1.25rem;">
                    <div class="waiting-pulse-dot"></div>
                </div>
                <h2 style="font-size:1.3rem; font-weight:800; color:var(--text-primary); margin:0 0 0.5rem 0; letter-spacing:-0.02em;">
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

                <!-- Squads Grid: Both Full Team Lists (Names Only) -->
                <div class="teams-grid" id="teamsGrid" style="margin-bottom:1.5rem;">
                    <!-- Injected dynamically via assets/js/app.js -->
                </div>

                <!-- Live Match Scoreboard & Goal Feed Container -->
                <div id="matchScoreboardContainer" style="margin-bottom:1.5rem;"></div>
            </section>

            <!-- Live Auto-refresh Indicator -->
            <div class="polling-status" id="pollIndicator">
                <span class="poll-dot"></span>
                <span>Live squad sync active • Auto-refreshes every 5s</span>
            </div>

            <!-- Ballon d'Or & Match History Hall of Fame -->
            <section style="margin-top:2rem; border-top:1px solid var(--border-pitch); padding-top:1.5rem;">
                <details style="cursor:pointer;" id="playerHofDetails">
                    <summary style="font-weight:800; font-size:1.05rem; display:flex; align-items:center; gap:0.5rem; color:var(--text-primary); outline:none; user-select:none;">
                        <span id="playerHofIcon"></span> Ballon d'Or & Match History Hall of Fame
                    </summary>
                    <div style="margin-top:1.25rem;">
                        <div id="hallOfFamePodiumContainer"></div>
                        <div id="archivedMatchesContainer" style="margin-top:1rem;"></div>
                    </div>
                </details>
            </section>
        </main>
    </div>

    <!-- Application Scripts -->
    <script src="assets/js/match.js"></script>
    <script src="assets/js/app.js"></script>
    <script src="assets/js/history.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (window.TurfIcons) {
                const errBox = document.getElementById('errorIconBox');
                if (errBox) errBox.innerHTML = TurfIcons.icon('alert', { width: 48, height: 48 });
                const hofIconBox = document.getElementById('playerHofIcon');
                if (hofIconBox) hofIconBox.innerHTML = TurfIcons.icon('trophy', { width: 18, height: 18 });
            }
        });
    </script>
</body>
</html>
