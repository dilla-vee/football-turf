/**
 * Turf Teams - Player Hub Frontend Application
 * Mobile-first controller for Player Hub with 4 sticky bottom tabs:
 * 1. My Team (squad assignments, draw status, personal stats, 5s polling)
 * 2. Live (live scoreboard, synced clock, live feed, score flash, 3s polling)
 * 3. Top Scorers (medals, tied ranks, G/M ratio, personal highlight, scope toggle, own goal club)
 * 4. History (head-to-head summary, match cards, squad snapshots, side-by-side goal timeline)
 */

(function () {
    'use strict';

    // State
    const state = {
        token: '',
        activeTab: 'my_team',
        viewer: null,
        teams: [],
        teamsDrawn: false,
        drawnAt: null,
        hasPlayedReveal: false,
        
        // Polling & Timing
        pollIntervalId: null,
        clockIntervalId: null,
        clockOffsetMs: 0,
        liveMatchStartedAt: null,
        liveMatchState: 'setup',
        lastScores: { runda: 0, makongeni: 0 },
        lastGoalCount: 0,

        // Tab Specific
        scorersScope: 'all_time',
        expandedMatchIds: new Set(),
        isOffline: false
    };

    let initialRetryCount = 0;
    const MAX_INITIAL_RETRIES = 3;

    // DOM Elements Cache
    const el = {
        // App Containers
        loadingView: document.getElementById('loadingView'),
        loadingStatusText: document.getElementById('loadingStatusText'),
        errorView: document.getElementById('errorView'),
        retryLoadBtn: document.getElementById('retryLoadBtn'),
        appView: document.getElementById('appView'),
        reconnectingBanner: document.getElementById('reconnectingBanner'),
        toastContainer: document.getElementById('toastContainer'),
        playerNameDisplay: document.getElementById('playerNameDisplay'),

        // Tab Views
        tabViewMyTeam: document.getElementById('tabViewMyTeam'),
        tabViewLive: document.getElementById('tabViewLive'),
        tabViewTopScorers: document.getElementById('tabViewTopScorers'),
        tabViewHistory: document.getElementById('tabViewHistory'),

        // Bottom Navigation Buttons
        playerBottomNav: document.getElementById('playerBottomNav'),
        tabBtnMyTeam: document.getElementById('tabBtnMyTeam'),
        tabBtnLive: document.getElementById('tabBtnLive'),
        tabBtnTopScorers: document.getElementById('tabBtnTopScorers'),
        tabBtnHistory: document.getElementById('tabBtnHistory'),
        liveTabDot: document.getElementById('liveTabDot'),

        // Tab 1: My Team
        waitingSection: document.getElementById('waitingSection'),
        revealedSection: document.getElementById('revealedSection'),
        revealBanner: document.getElementById('revealBanner'),
        revealTeamName: document.getElementById('revealTeamName'),
        revealSubtext: document.getElementById('revealSubtext'),
        teamsGrid: document.getElementById('teamsGrid'),
        myStatGoals: document.getElementById('myStatGoals'),
        myStatMatches: document.getElementById('myStatMatches'),
        myStatWinRate: document.getElementById('myStatWinRate'),

        // Tab 2: Live
        liveNextMatchBanner: document.getElementById('liveNextMatchBanner'),
        liveNextMatchDateText: document.getElementById('liveNextMatchDateText'),
        liveScoreboardCard: document.getElementById('liveScoreboardCard'),
        liveStatusChip: document.getElementById('liveStatusChip'),
        liveStatusText: document.getElementById('liveStatusText'),
        liveClockDisplay: document.getElementById('liveClockDisplay'),
        liveScoresContainer: document.getElementById('liveScoresContainer'),
        liveTeam1Name: document.getElementById('liveTeam1Name'),
        liveTeam1Score: document.getElementById('liveTeam1Score'),
        liveTeam2Name: document.getElementById('liveTeam2Name'),
        liveTeam2Score: document.getElementById('liveTeam2Score'),
        lastMatchFallbackCard: document.getElementById('lastMatchFallbackCard'),
        lastMatchDetailsText: document.getElementById('lastMatchDetailsText'),
        lastMatchSubtext: document.getElementById('lastMatchSubtext'),
        liveGoalsFeedList: document.getElementById('liveGoalsFeedList'),
        liveGoalCountBadge: document.getElementById('liveGoalCountBadge'),

        // Tab 3: Top Scorers
        btnScopeAllTime: document.getElementById('btnScopeAllTime'),
        btnScopeLastMatch: document.getElementById('btnScopeLastMatch'),
        topScorersList: document.getElementById('topScorersList'),
        ownGoalClubList: document.getElementById('ownGoalClubList'),

        // Tab 4: History
        h2hRundaWins: document.getElementById('h2hRundaWins'),
        h2hDraws: document.getElementById('h2hDraws'),
        h2hMakoWins: document.getElementById('h2hMakoWins'),
        h2hTotalMatches: document.getElementById('h2hTotalMatches'),
        h2hTotalGoals: document.getElementById('h2hTotalGoals'),
        historyMatchesList: document.getElementById('historyMatchesList')
    };

    // Initialize Application
    function init() {
        const urlParams = new URLSearchParams(window.location.search);
        state.token = urlParams.get('t') || '';

        if (!state.token) {
            showError('Missing Player Pass', 'No player token was found in the link. Please open your personal link sent by the match organizer.');
            return;
        }

        bindEvents();
        setupNetworkListeners();

        // Initial Load on My Team tab
        switchTab('my_team');
    }

    // Setup Network Connectivity Listeners
    function setupNetworkListeners() {
        window.addEventListener('online', () => {
            state.isOffline = false;
            if (el.reconnectingBanner) el.reconnectingBanner.style.display = 'none';
            // Resume polling
            triggerActiveTabRefresh();
        });

        window.addEventListener('offline', () => {
            state.isOffline = true;
            if (el.reconnectingBanner) el.reconnectingBanner.style.display = 'flex';
        });
    }

    // Bind UI Events
    function bindEvents() {
        // Tab Navigation
        const tabs = [
            { btn: el.tabBtnMyTeam, tab: 'my_team' },
            { btn: el.tabBtnLive, tab: 'live' },
            { btn: el.tabBtnTopScorers, tab: 'top_scorers' },
            { btn: el.tabBtnHistory, tab: 'history' }
        ];

        tabs.forEach(({ btn, tab }) => {
            if (btn) {
                btn.addEventListener('click', () => switchTab(tab));
            }
        });

        // Top Scorers Scope Toggle
        if (el.btnScopeAllTime) {
            el.btnScopeAllTime.addEventListener('click', () => {
                if (state.scorersScope === 'all_time') return;
                state.scorersScope = 'all_time';
                el.btnScopeAllTime.classList.add('active');
                if (el.btnScopeLastMatch) el.btnScopeLastMatch.classList.remove('active');
                fetchTopScorers();
            });
        }

        if (el.btnScopeLastMatch) {
            el.btnScopeLastMatch.addEventListener('click', () => {
                if (state.scorersScope === 'last_match') return;
                state.scorersScope = 'last_match';
                el.btnScopeLastMatch.classList.add('active');
                if (el.btnScopeAllTime) el.btnScopeAllTime.classList.remove('active');
                fetchTopScorers();
            });
        }

        // Error Retry
        if (el.retryLoadBtn) {
            el.retryLoadBtn.addEventListener('click', () => {
                initialRetryCount = 0;
                if (el.errorView) el.errorView.style.display = 'none';
                if (el.loadingView) el.loadingView.style.display = 'block';
                triggerActiveTabRefresh();
            });
        }
    }

    // Switch Tab View & Manage Polling Efficiency
    function switchTab(tabId) {
        state.activeTab = tabId;

        // Update Bottom Nav Button Classes
        const tabBtns = [
            { btn: el.tabBtnMyTeam, id: 'my_team' },
            { btn: el.tabBtnLive, id: 'live' },
            { btn: el.tabBtnTopScorers, id: 'top_scorers' },
            { btn: el.tabBtnHistory, id: 'history' }
        ];
        tabBtns.forEach(({ btn, id }) => {
            if (btn) btn.classList.toggle('active', id === tabId);
        });

        // Update View Containers Visibility
        const views = [
            { view: el.tabViewMyTeam, id: 'my_team' },
            { view: el.tabViewLive, id: 'live' },
            { view: el.tabViewTopScorers, id: 'top_scorers' },
            { view: el.tabViewHistory, id: 'history' }
        ];
        views.forEach(({ view, id }) => {
            if (view) view.classList.toggle('active', id === tabId);
        });

        // Clear existing polling & clocks
        clearPolling();

        // Trigger active tab loader & set up tab-aware polling
        if (tabId === 'my_team') {
            fetchMyTeamStatus(true);
            startPolling(() => fetchMyTeamStatus(false), 5000);
        } else if (tabId === 'live') {
            fetchLiveMatch(true);
            startPolling(() => fetchLiveMatch(false), 3000);
            startClockTicker();
        } else if (tabId === 'top_scorers') {
            fetchTopScorers();
        } else if (tabId === 'history') {
            fetchHistory();
        }
    }

    function triggerActiveTabRefresh() {
        switchTab(state.activeTab);
    }

    function startPolling(fn, intervalMs) {
        clearPolling();
        state.pollIntervalId = setInterval(fn, intervalMs);
    }

    function clearPolling() {
        if (state.pollIntervalId) {
            clearInterval(state.pollIntervalId);
            state.pollIntervalId = null;
        }
        if (state.clockIntervalId) {
            clearInterval(state.clockIntervalId);
            state.clockIntervalId = null;
        }
    }

    // ==========================================
    // TAB 1: MY TEAM (5s Polling)
    // ==========================================
    async function fetchMyTeamStatus(isInitialLoad = false) {
        try {
            const res = await fetch(`api.php?action=status&t=${encodeURIComponent(state.token)}`);
            const data = await res.json();

            if (!res.ok || !data.success) {
                if (res.status === 400 || res.status === 404) {
                    showError(data.error || 'Match Pass Invalid', 'This personal pass link is invalid or expired.', false);
                    return;
                }
                if (isInitialLoad) {
                    handleInitialRetry(() => fetchMyTeamStatus(true));
                }
                return;
            }

            hideReconnectBanner();
            hideErrorAndLoading();
            initialRetryCount = 0;
            state.viewer = data.player;
            state.teams = data.teams || [];
            state.teamsDrawn = Boolean(data.teams_drawn);
            state.drawnAt = data.drawn_at;
            updateLiveTabDot(Boolean(data.is_live));

            renderMyTeamView();
        } catch (err) {
            if (isInitialLoad) {
                handleInitialRetry(() => fetchMyTeamStatus(true));
            } else {
                showReconnectBanner();
            }
        }
    }

    function renderMyTeamView() {
        if (!state.viewer) return;

        // Player Name
        if (el.playerNameDisplay) {
            el.playerNameDisplay.textContent = state.viewer.name;
        }

        // Personal Stats
        const stats = state.viewer.stats || {};
        if (el.myStatGoals) el.myStatGoals.textContent = stats.goals ?? 0;
        if (el.myStatMatches) el.myStatMatches.textContent = stats.matches ?? 0;
        if (el.myStatWinRate) el.myStatWinRate.textContent = `${stats.win_rate ?? 0}%`;

        const isDrawn = (state.teamsDrawn && state.viewer.has_picked);

        if (!isDrawn) {
            // Before draw: Waiting screen
            if (el.waitingSection) el.waitingSection.style.display = 'block';
            if (el.revealedSection) el.revealedSection.style.display = 'none';
        } else {
            // After draw: Reveal banner & Squad rosters
            if (el.waitingSection) el.waitingSection.style.display = 'none';
            if (el.revealedSection) el.revealedSection.style.display = 'block';

            renderRevealBanner();
            renderSquadRosters();
        }
    }

    function renderRevealBanner() {
        if (!el.revealBanner || !state.viewer) return;

        const teamName = state.viewer.team_name || 'Your Squad';
        const teamId = state.viewer.team_id;
        const nameLower = teamName.toLowerCase();
        let teamClass = 'runda';
        if (teamId === 2 || nameLower.includes('makongeni')) {
            teamClass = 'makongeni';
        } else if (teamId === 3 || nameLower.includes('hostel') || nameLower.includes('parklands')) {
            teamClass = 'team-3';
        }

        el.revealBanner.className = `reveal-banner ${teamClass}`;

        if (el.revealTeamName) {
            el.revealTeamName.textContent = `You are on ${teamName}`;
        }

        if (el.revealSubtext) {
            el.revealSubtext.textContent = 'Balanced squads drawn! See your full lineup below.';
        }

        if (!state.hasPlayedReveal) {
            state.hasPlayedReveal = true;
            el.revealBanner.style.animation = 'none';
            void el.revealBanner.offsetHeight;
            el.revealBanner.style.animation = 'revealPop 0.8s cubic-bezier(0.16, 1, 0.3, 1)';
        }
    }

    function renderSquadRosters() {
        if (!el.teamsGrid || !state.teams) return;

        const html = state.teams.map(team => {
            const isViewerTeam = (state.viewer && state.viewer.team_id === team.id);
            const badgeSvg = window.TurfIcons 
                ? TurfIcons.teamBadge(team.name, 34)
                : `<span class="club-crest-pill">${escapeHtml(team.name.substring(0, 3).toUpperCase())}</span>`;

            let rosterItemsHtml = '';
            if (team.roster && team.roster.length > 0) {
                rosterItemsHtml = team.roster.map((member, idx) => {
                    const isYou = Boolean(member.is_you || (state.viewer && member.name === state.viewer.name));
                    return `
                        <li class="roster-item ${isYou ? 'roster-item-user' : ''}" style="padding:0.5rem 0.75rem; border-radius:var(--radius-sm); margin-bottom:0.35rem; display:flex; justify-content:space-between; align-items:center; background:rgba(255,255,255,0.025); font-size:0.9rem;">
                            <span class="roster-item-name" style="display:flex; align-items:center; gap:0.5rem;">
                                <span style="color:var(--text-dim); font-size:0.75rem; min-width:20px;">#${idx + 1}</span>
                                <span style="font-weight:${isYou ? '800' : '600'}; color:var(--text-primary);">${escapeHtml(member.name)}</span>
                            </span>
                            ${isYou ? '<span class="tier-badge" style="background:var(--btn-primary-bg); color:var(--btn-primary-text); font-weight:800; font-size:0.7rem; padding:0.15rem 0.5rem;">YOU</span>' : ''}
                        </li>
                    `;
                }).join('');
            } else {
                rosterItemsHtml = '<li class="roster-empty" style="padding:1rem; text-align:center; color:var(--text-dim); font-size:0.85rem;">No players assigned yet.</li>';
            }

            return `
                <div class="player-squad-card ${isViewerTeam ? 'is-viewer-team' : ''}">
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; padding-bottom:0.75rem; border-bottom:1px solid var(--border-pitch);">
                        <div style="display:flex; align-items:center; gap:0.65rem;">
                            <div class="team-crest">${badgeSvg}</div>
                            <div>
                                <h3 style="margin:0; font-size:1.15rem; font-weight:800; letter-spacing:-0.02em; color:var(--text-primary);">${escapeHtml(team.name)}</h3>
                                <div style="font-size:0.78rem; color:var(--text-secondary); margin-top:0.15rem;">${team.total_players} players</div>
                            </div>
                        </div>
                        ${isViewerTeam ? '<span class="tier-badge" style="background:rgba(16,185,129,0.18); color:#34d399; border:1px solid rgba(16,185,129,0.35); font-weight:800; font-size:0.72rem;">YOUR SQUAD</span>' : ''}
                    </div>

                    <ul class="roster-list" style="list-style:none; padding:0; margin:0;">
                        ${rosterItemsHtml}
                    </ul>
                </div>
            `;
        }).join('');

        el.teamsGrid.innerHTML = html;
    }

    // ==========================================
    // TAB 2: LIVE SCOREBOARD & FEED (3s Polling)
    // ==========================================
    async function fetchLiveMatch(isFirstLoad = false) {
        try {
            const clientFetchTime = Date.now();
            const res = await fetch(`api.php?action=live&t=${encodeURIComponent(state.token)}`);
            const data = await res.json();

            if (!res.ok || !data.success) {
                if (res.status === 400 || res.status === 404) {
                    showError(data.error || 'Match Pass Invalid', 'Invalid token.', false);
                    return;
                }
                showReconnectBanner();
                return;
            }

            hideReconnectBanner();
            hideErrorAndLoading();

            // Synchronize clock difference
            if (data.server_time) {
                state.clockOffsetMs = (data.server_time * 1000) - clientFetchTime;
            }
            state.liveMatchState = data.state || 'setup';
            state.liveMatchStartedAt = data.started_at_ts ? (data.started_at_ts * 1000) : (data.started_at ? new Date(data.started_at.replace(' ', 'T')).getTime() : null);
            updateLiveTabDot(Boolean(data.is_live));

            // Score Flash Detection
            const prevScores = { ...state.lastScores };
            const prevGoalCount = state.lastGoalCount;
            const newScores = {
                runda: data.scores?.runda || 0,
                makongeni: data.scores?.makongeni || 0
            };
            const newGoalCount = (data.goals_feed || []).length;

            state.lastScores = newScores;
            state.lastGoalCount = newGoalCount;

            if (!isFirstLoad && (newScores.runda !== prevScores.runda || newScores.makongeni !== prevScores.makongeni || newGoalCount > prevGoalCount)) {
                triggerScoreFlash();
            }

            renderLiveView(data);
        } catch (err) {
            showReconnectBanner();
        }
    }

    function renderLiveView(d) {
        // Next Match Date Banner
        if (el.liveNextMatchBanner && el.liveNextMatchDateText) {
            if (d.next_match_date) {
                el.liveNextMatchDateText.textContent = d.next_match_date;
                el.liveNextMatchBanner.style.display = 'flex';
            } else {
                el.liveNextMatchBanner.style.display = 'none';
            }
        }

        // Live Status Chip
        if (el.liveStatusChip && el.liveStatusText) {
            if (d.state === 'live') {
                el.liveStatusChip.style.background = '#059669';
                el.liveStatusText.textContent = 'LIVE MATCH';
            } else if (d.state === 'finished') {
                el.liveStatusChip.style.background = '#374151';
                el.liveStatusText.textContent = 'MATCH FINISHED';
            } else {
                el.liveStatusChip.style.background = '#1f2937';
                el.liveStatusText.textContent = 'MATCH SETUP';
            }
        }

        // Clock Display
        if (el.liveClockDisplay) {
            el.liveClockDisplay.textContent = d.elapsed_formatted || '00:00';
        }

        // Team Names & Scores
        const teams = d.teams || [];
        if (teams.length >= 2) {
            if (el.liveTeam1Name) el.liveTeam1Name.textContent = teams[0].name;
            if (el.liveTeam1Score) el.liveTeam1Score.textContent = teams[0].score;
            if (el.liveTeam2Name) el.liveTeam2Name.textContent = teams[1].name;
            if (el.liveTeam2Score) el.liveTeam2Score.textContent = teams[1].score;
        }

        // Last Match Fallback
        if (el.lastMatchFallbackCard) {
            if (d.state !== 'live' && d.last_match) {
                el.lastMatchFallbackCard.style.display = 'block';
                if (el.lastMatchDetailsText) {
                    el.lastMatchDetailsText.textContent = `Runda FC ${d.last_match.runda_score} - ${d.last_match.makongeni_score} Makongeni FC`;
                }
                if (el.lastMatchSubtext) {
                    el.lastMatchSubtext.textContent = `Played on ${d.last_match.played_on_formatted} (${d.last_match.duration_formatted}) • Winner: ${escapeHtml(d.last_match.winner)}`;
                }
            } else {
                el.lastMatchFallbackCard.style.display = 'none';
            }
        }

        // Live Goal Feed (Newest first)
        if (el.liveGoalsFeedList) {
            const feed = d.goals_feed || [];
            if (el.liveGoalCountBadge) el.liveGoalCountBadge.textContent = `${feed.length} Goals`;

            if (feed.length === 0) {
                el.liveGoalsFeedList.innerHTML = `
                    <div style="text-align:center; padding:1.5rem; color:var(--text-dim); font-size:0.88rem;">
                        No goals scored yet in this match.
                    </div>
                `;
            } else {
                el.liveGoalsFeedList.innerHTML = feed.map(g => {
                    const isOG = Boolean(g.is_own_goal);
                    return `
                        <div style="display:flex; justify-content:space-between; align-items:center; padding:0.5rem 0.75rem; background:rgba(255,255,255,0.03); border:1px solid var(--border-pitch); border-radius:var(--radius-sm); font-size:0.88rem;">
                            <div style="display:flex; align-items:center; gap:0.5rem;">
                                <span style="font-weight:900; font-family:var(--font-mono); color:var(--grass-light);">${g.match_minute}'</span>
                                <span style="font-weight:700;">${escapeHtml(g.player_name)}</span>
                                ${isOG ? '<span style="color:#f87171; font-weight:800; font-size:0.75rem;">(OG)</span>' : ''}
                            </div>
                            <span style="font-size:0.78rem; color:var(--text-secondary); font-weight:600;">
                                credited to ${escapeHtml(g.credited_team_name)}
                            </span>
                        </div>
                    `;
                }).join('');
            }
        }
    }

    function startClockTicker() {
        if (state.clockIntervalId) clearInterval(state.clockIntervalId);
        state.clockIntervalId = setInterval(() => {
            if (state.liveMatchState !== 'live' || !state.liveMatchStartedAt || !el.liveClockDisplay) return;
            const nowServer = Date.now() + state.clockOffsetMs;
            const elapsedSec = Math.max(0, Math.floor((nowServer - state.liveMatchStartedAt) / 1000));
            const mm = Math.floor(elapsedSec / 60);
            const ss = elapsedSec % 60;
            el.liveClockDisplay.textContent = `${String(mm).padStart(2, '0')}:${String(ss).padStart(2, '0')}`;
        }, 1000);
    }

    function triggerScoreFlash() {
        if (!el.liveScoresContainer) return;
        el.liveScoresContainer.classList.remove('score-flash-active');
        void el.liveScoresContainer.offsetHeight;
        el.liveScoresContainer.classList.add('score-flash-active');
        showToast('GOAL SCORED! Scoreboard updated.', 'success');
    }

    // ==========================================
    // TAB 3: TOP SCORERS
    // ==========================================
    async function fetchTopScorers() {
        if (!el.topScorersList) return;
        el.topScorersList.innerHTML = renderSkeletonRows(5);

        try {
            const res = await fetch(`api.php?action=top_scorers&t=${encodeURIComponent(state.token)}&scope=${state.scorersScope}`);
            const data = await res.json();

            if (!res.ok || !data.success) {
                el.topScorersList.innerHTML = `<div style="text-align:center; padding:1.5rem; color:#f87171;">${escapeHtml(data.error || 'Failed to load rankings.')}</div>`;
                return;
            }

            hideReconnectBanner();
            renderTopScorersView(data);
        } catch (err) {
            showReconnectBanner();
            el.topScorersList.innerHTML = '<div style="text-align:center; padding:1.5rem; color:#f87171;">Network error loading rankings.</div>';
        }
    }

    function renderTopScorersView(d) {
        const scorers = d.scorers || [];

        if (scorers.length === 0) {
            el.topScorersList.innerHTML = '<div style="text-align:center; padding:1.5rem; color:var(--text-dim);">No player rankings recorded yet.</div>';
        } else {
            el.topScorersList.innerHTML = scorers.map(s => {
                const isYou = Boolean(s.is_you);
                const medalOrRank = s.medal ? s.medal : `#${s.rank}`;
                let rankClass = '';
                if (s.rank === 1) rankClass = 'top-1';
                else if (s.rank === 2) rankClass = 'top-2';
                else if (s.rank === 3) rankClass = 'top-3';

                return `
                    <div class="leaderboard-row ${isYou ? 'is-viewer' : ''}">
                        <div class="scorer-rank ${rankClass}">${medalOrRank}</div>
                        <div class="scorer-info">
                            <span class="scorer-name">${escapeHtml(s.name)}</span>
                            ${isYou ? '<span class="you-tag">YOU</span>' : ''}
                        </div>
                        <div class="scorer-metrics">
                            <span class="scorer-gpm">${s.matches_played}M (${s.goals_per_match} G/M)</span>
                            <span class="scorer-goals">${s.goals}</span>
                        </div>
                    </div>
                `;
            }).join('');
        }

        // Own Goal Club
        if (el.ownGoalClubList) {
            const ogClub = d.own_goal_club || [];
            if (ogClub.length === 0) {
                el.ownGoalClubList.innerHTML = '<div style="color:var(--text-dim); font-size:0.85rem; padding:0.5rem 0;">No own goals recorded yet. Clean sheet!</div>';
            } else {
                el.ownGoalClubList.innerHTML = ogClub.map(og => {
                    const isYou = Boolean(og.is_you);
                    return `
                        <div style="display:flex; justify-content:space-between; align-items:center; padding:0.35rem 0.6rem; border-radius:var(--radius-sm); background:rgba(239,68,68,0.06); border:1px solid rgba(239,68,68,0.15); font-size:0.85rem;">
                            <div style="display:flex; align-items:center; gap:0.4rem;">
                                <span style="font-weight:700;">${escapeHtml(og.name)}</span>
                                ${isYou ? '<span class="you-tag" style="background:#dc2626; color:#fff;">YOU</span>' : ''}
                            </div>
                            <span style="font-weight:900; color:#f87171; font-family:var(--font-mono);">${og.own_goals} OG</span>
                        </div>
                    `;
                }).join('');
            }
        }
    }

    // ==========================================
    // TAB 4: HISTORY
    // ==========================================
    async function fetchHistory() {
        if (!el.historyMatchesList) return;
        el.historyMatchesList.innerHTML = renderSkeletonRows(3, 72);

        try {
            const res = await fetch(`api.php?action=history&t=${encodeURIComponent(state.token)}`);
            const data = await res.json();

            if (!res.ok || !data.success) {
                el.historyMatchesList.innerHTML = `<div style="text-align:center; padding:1.5rem; color:#f87171;">${escapeHtml(data.error || 'Failed to load history.')}</div>`;
                return;
            }

            hideReconnectBanner();
            renderHistoryView(data);
        } catch (err) {
            showReconnectBanner();
            el.historyMatchesList.innerHTML = '<div style="text-align:center; padding:1.5rem; color:#f87171;">Network error loading history.</div>';
        }
    }

    function renderHistoryView(d) {
        // Head-to-Head Summary
        const h2h = d.head_to_head || {};
        if (el.h2hRundaWins) el.h2hRundaWins.textContent = h2h.runda_wins ?? 0;
        if (el.h2hDraws) el.h2hDraws.textContent = h2h.draws ?? 0;
        if (el.h2hMakoWins) el.h2hMakoWins.textContent = h2h.makongeni_wins ?? 0;
        if (el.h2hTotalMatches) el.h2hTotalMatches.textContent = h2h.total_matches ?? 0;
        if (el.h2hTotalGoals) el.h2hTotalGoals.textContent = h2h.total_goals ?? 0;

        // Match Cards
        const matches = d.matches || [];
        if (matches.length === 0) {
            el.historyMatchesList.innerHTML = `
                <div class="roster-empty" style="padding:2rem 1rem; text-align:center;">
                    <div style="font-size:1.1rem; font-weight:700; margin-bottom:0.25rem;">No Finished Matches Yet</div>
                    <div style="font-size:0.85rem; color:var(--text-secondary);">When matches are completed, full timelines and squad archives will appear here.</div>
                </div>
            `;
            return;
        }

        el.historyMatchesList.innerHTML = matches.map(m => {
            const isExpanded = state.expandedMatchIds.has(m.id);

            // Timeline items
            const rundaGoals = (m.timeline?.runda || []).map(g => `
                <div class="timeline-goal-item">
                    <span class="timeline-min">${g.minute}'</span>
                    <span style="font-weight:${g.is_you ? '800' : '600'};">${escapeHtml(g.player_name)}</span>
                    ${g.is_own_goal ? '<span style="color:#f87171; font-size:0.75rem;">(OG)</span>' : ''}
                </div>
            `).join('') || '<div style="font-size:0.75rem; color:var(--text-dim); padding:0.25rem 0;">No goals</div>';

            const makoGoals = (m.timeline?.makongeni || []).map(g => `
                <div class="timeline-goal-item">
                    <span class="timeline-min">${g.minute}'</span>
                    <span style="font-weight:${g.is_you ? '800' : '600'};">${escapeHtml(g.player_name)}</span>
                    ${g.is_own_goal ? '<span style="color:#f87171; font-size:0.75rem;">(OG)</span>' : ''}
                </div>
            `).join('') || '<div style="font-size:0.75rem; color:var(--text-dim); padding:0.25rem 0;">No goals</div>';

            // Squads items
            const rundaSquad = (m.squads?.runda || []).map(p => `
                <span style="font-size:0.78rem; font-weight:${p.is_you ? '800' : '500'}; color:${p.is_you ? 'var(--text-primary)' : 'var(--text-secondary)'};">
                    ${escapeHtml(p.name)}${p.is_you ? ' (YOU)' : ''}
                </span>
            `).join(', ') || 'No roster snapshot';

            const makoSquad = (m.squads?.makongeni || []).map(p => `
                <span style="font-size:0.78rem; font-weight:${p.is_you ? '800' : '500'}; color:${p.is_you ? 'var(--text-primary)' : 'var(--text-secondary)'};">
                    ${escapeHtml(p.name)}${p.is_you ? ' (YOU)' : ''}
                </span>
            `).join(', ') || 'No roster snapshot';

            return `
                <div class="match-card">
                    <div class="match-card-header" data-id="${m.id}">
                        <div>
                            <div style="font-size:0.8rem; color:var(--text-secondary); font-weight:700;">
                                ${escapeHtml(m.played_on_formatted)} • ${m.duration_formatted}
                            </div>
                            <div style="font-size:1.15rem; font-weight:900; margin-top:0.2rem; color:var(--text-primary);">
                                Runda <span style="font-family:var(--font-mono);">${m.runda_score} - ${m.makongeni_score}</span> Makongeni
                            </div>
                            <div style="font-size:0.78rem; color:var(--grass-light); font-weight:700; margin-top:0.15rem;">
                                Winner: ${escapeHtml(m.winner)}
                            </div>
                        </div>
                        <div style="font-size:0.8rem; font-weight:700; color:var(--text-secondary);">
                            ${isExpanded ? '▲ Hide' : '▼ Details'}
                        </div>
                    </div>

                    <div class="match-card-body" id="matchBody_${m.id}" style="display:${isExpanded ? 'block' : 'none'};">
                        <!-- Side-by-side Goal Timeline -->
                        <div style="font-size:0.78rem; font-weight:800; color:var(--text-secondary); text-transform:uppercase; margin-bottom:0.35rem;">
                            Goal Timeline
                        </div>
                        <div class="match-timeline-grid">
                            <div class="timeline-team-col">
                                <div class="timeline-team-title" style="color:#34d399;">Runda FC</div>
                                ${rundaGoals}
                            </div>
                            <div class="timeline-team-col">
                                <div class="timeline-team-title" style="color:#60a5fa;">Makongeni FC</div>
                                ${makoGoals}
                            </div>
                        </div>

                        <!-- Squad Snapshots -->
                        <div style="margin-top:1rem; border-top:1px solid var(--border-pitch); padding-top:0.75rem;">
                            <div style="font-size:0.78rem; font-weight:800; color:var(--text-secondary); text-transform:uppercase; margin-bottom:0.35rem;">
                                Squad Rosters
                            </div>
                            <div style="font-size:0.8rem; margin-bottom:0.35rem;">
                                <strong style="color:#34d399;">Runda FC:</strong> ${rundaSquad}
                            </div>
                            <div style="font-size:0.8rem;">
                                <strong style="color:#60a5fa;">Makongeni FC:</strong> ${makoSquad}
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        // Attach accordion click listeners
        el.historyMatchesList.querySelectorAll('.match-card-header').forEach(header => {
            header.addEventListener('click', function () {
                const mid = parseInt(this.getAttribute('data-id'), 10);
                const body = document.getElementById(`matchBody_${mid}`);
                if (state.expandedMatchIds.has(mid)) {
                    state.expandedMatchIds.delete(mid);
                    if (body) body.style.display = 'none';
                    this.querySelector('div:last-child').textContent = '▼ Details';
                } else {
                    state.expandedMatchIds.add(mid);
                    if (body) body.style.display = 'block';
                    this.querySelector('div:last-child').textContent = '▲ Hide';
                }
            });
        });
    }

    // ==========================================
    // UTILITIES & NOTIFICATIONS
    // ==========================================
    function updateLiveTabDot(isLive) {
        if (el.liveTabDot) {
            el.liveTabDot.style.display = isLive ? 'block' : 'none';
        }
    }

    function renderSkeletonRows(count = 4, heightPx = 46) {
        let html = '<div style="display:flex; flex-direction:column; gap:0.5rem;">';
        for (let i = 0; i < count; i++) {
            html += `<div class="skeleton-box" style="height:${heightPx}px; width:100%;"></div>`;
        }
        html += '</div>';
        return html;
    }

    function showReconnectBanner() {
        if (el.reconnectingBanner) el.reconnectingBanner.style.display = 'flex';
    }

    function hideReconnectBanner() {
        if (el.reconnectingBanner) el.reconnectingBanner.style.display = 'none';
    }

    function hideErrorAndLoading() {
        if (el.loadingView) el.loadingView.style.display = 'none';
        if (el.errorView) el.errorView.style.display = 'none';
        if (el.appView) el.appView.style.display = 'block';
        if (el.playerBottomNav) el.playerBottomNav.style.display = 'grid';
    }

    function handleInitialRetry(retryFn) {
        if (initialRetryCount < MAX_INITIAL_RETRIES) {
            initialRetryCount++;
            if (el.loadingStatusText) {
                el.loadingStatusText.textContent = `Connecting to match server (attempt ${initialRetryCount}/${MAX_INITIAL_RETRIES})...`;
            }
            setTimeout(retryFn, 2500);
            return;
        }
        showError('Connection Error', 'Unable to reach the match server. Please check your connection and tap Try Again.', true);
    }

    function showError(title, message, showRetry = false) {
        if (el.loadingView) el.loadingView.style.display = 'none';
        if (el.appView) el.appView.style.display = 'none';
        if (el.playerBottomNav) el.playerBottomNav.style.display = 'none';
        if (el.errorView) {
            el.errorView.style.display = 'block';
            const errorTitle = document.getElementById('errorTitle');
            const errorDesc = document.getElementById('errorDesc');
            if (errorTitle) errorTitle.textContent = title;
            if (errorDesc) errorDesc.textContent = message;
            if (el.retryLoadBtn) el.retryLoadBtn.style.display = showRetry ? 'inline-block' : 'none';
        }
    }

    function showToast(message, type = 'info') {
        if (!el.toastContainer) return;
        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        let icon = (type === 'success') ? '✓' : '!';
        if (window.TurfIcons) {
            if (type === 'success') icon = TurfIcons.icon('check', { width: 16, height: 16 });
            else if (type === 'error') icon = TurfIcons.icon('alert', { width: 16, height: 16 });
            else icon = TurfIcons.icon('ball', { width: 16, height: 16 });
        }
        toast.innerHTML = `<span style="display:inline-flex; align-items:center;">${icon}</span> <span>${escapeHtml(message)}</span>`;
        el.toastContainer.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(-10px)';
            setTimeout(() => {
                if (toast.parentNode) toast.parentNode.removeChild(toast);
            }, 300);
        }, 3500);
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // Run when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
