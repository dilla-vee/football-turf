/**
 * Turf Teams - Player Frontend Application
 * Displays player match pass, automatic 5s live polling, friendly waiting screen,
 * and balanced squad reveal with live match scoreboard.
 */

(function () {
    'use strict';

    // State
    const state = {
        token: '',
        player: null,
        teams: [],
        teamsDrawn: false,
        drawnAt: null,
        hasPlayedReveal: false,
        pollIntervalId: null
    };

    let initialRetryCount = 0;
    const MAX_INITIAL_RETRIES = 3;

    // DOM Elements
    const elements = {
        loadingView: document.getElementById('loadingView'),
        loadingStatusText: document.getElementById('loadingStatusText'),
        errorView: document.getElementById('errorView'),
        retryLoadBtn: document.getElementById('retryLoadBtn'),
        appView: document.getElementById('appView'),
        playerNameDisplay: document.getElementById('playerNameDisplay'),
        waitingSection: document.getElementById('waitingSection'),
        revealedSection: document.getElementById('revealedSection'),
        revealBanner: document.getElementById('revealBanner'),
        revealTeamName: document.getElementById('revealTeamName'),
        revealSubtext: document.getElementById('revealSubtext'),
        teamsGrid: document.getElementById('teamsGrid'),
        toastContainer: document.getElementById('toastContainer'),
        pollIndicator: document.getElementById('pollIndicator')
    };

    // Initialize
    function init() {
        const urlParams = new URLSearchParams(window.location.search);
        state.token = urlParams.get('t') || '';

        if (!state.token) {
            showError('Missing Player Pass', 'No player token was found in the link. Please open your personal link sent by the match organizer.');
            return;
        }

        if (elements.retryLoadBtn) {
            elements.retryLoadBtn.addEventListener('click', function () {
                initialRetryCount = 0;
                if (elements.errorView) elements.errorView.style.display = 'none';
                if (elements.loadingView) elements.loadingView.style.display = 'block';
                if (elements.loadingStatusText) {
                    elements.loadingStatusText.textContent = 'Reconnecting to match server...';
                }
                fetchStatus(true);
            });
        }

        fetchStatus(true);
        startPolling();
    }

    // Start 5-second polling
    function startPolling() {
        if (state.pollIntervalId) {
            clearInterval(state.pollIntervalId);
        }
        state.pollIntervalId = setInterval(function () {
            fetchStatus(false);
        }, 5000);
    }

    // Fetch live status from backend
    async function fetchStatus(isInitialLoad = false) {
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 12000);

        try {
            const response = await fetch(`api.php?action=status&t=${encodeURIComponent(state.token)}`, {
                headers: { 'Accept': 'application/json' },
                signal: controller.signal
            });
            clearTimeout(timeoutId);

            let data;
            try {
                data = await response.json();
            } catch (jsonErr) {
                if (isInitialLoad) {
                    if (initialRetryCount < MAX_INITIAL_RETRIES) {
                        initialRetryCount++;
                        if (elements.loadingStatusText) {
                            elements.loadingStatusText.textContent = `Connecting to match server (attempt ${initialRetryCount}/${MAX_INITIAL_RETRIES})...`;
                        }
                        setTimeout(() => fetchStatus(true), 2500);
                        return;
                    }
                    showError('Server Error', 'The match server returned an unexpected response. Please tap Try Again or contact the organizer.', true);
                }
                return;
            }

            if (!response.ok || !data.success) {
                // If invalid token (400 or 404), show token error (no retry needed)
                if (response.status === 400 || response.status === 404) {
                    showError(
                        data.error || 'Match Pass Invalid',
                        'This personal link is invalid, expired, or was altered. Please check the WhatsApp link sent by the match organizer.',
                        false
                    );
                    return;
                }

                // If 5xx server issue during cold start, retry or show with retry button
                if (isInitialLoad) {
                    if (initialRetryCount < MAX_INITIAL_RETRIES) {
                        initialRetryCount++;
                        if (elements.loadingStatusText) {
                            elements.loadingStatusText.textContent = `Waking up turf server (attempt ${initialRetryCount}/${MAX_INITIAL_RETRIES})...`;
                        }
                        setTimeout(() => fetchStatus(true), 2500);
                        return;
                    }
                    showError(
                        data.error || 'Server Error',
                        'Unable to connect to the match server. If the server was idle, it may be waking up. Please tap Try Again.',
                        true
                    );
                }
                return;
            }

            // Successfully received status
            initialRetryCount = 0;
            const wasDrawnBefore = state.teamsDrawn;
            state.player = data.player;
            state.teams = data.teams || [];
            state.teamsDrawn = Boolean(data.teams_drawn);
            state.drawnAt = data.drawn_at;

            try {
                renderApp();
            } catch (renderErr) {
                console.error('Error rendering player view:', renderErr);
            }

            // Always ensure error & loading views are hidden and app view is visible
            if (elements.loadingView) elements.loadingView.style.display = 'none';
            if (elements.errorView) elements.errorView.style.display = 'none';
            if (elements.appView) elements.appView.style.display = 'block';

            if (!wasDrawnBefore && state.teamsDrawn && state.player && state.player.has_picked && !isInitialLoad) {
                showToast(`Teams have been drawn! You are on ${state.player.team_name}!`, 'success');
            }
        } catch (err) {
            clearTimeout(timeoutId);
            console.error('Fetch error during status check:', err);

            if (isInitialLoad) {
                if (initialRetryCount < MAX_INITIAL_RETRIES) {
                    initialRetryCount++;
                    if (elements.loadingStatusText) {
                        elements.loadingStatusText.textContent = `Connecting to match server (attempt ${initialRetryCount}/${MAX_INITIAL_RETRIES})...`;
                    }
                    setTimeout(() => fetchStatus(true), 2500);
                    return;
                }
                showError(
                    'Connection Error',
                    'Unable to reach the server. If this service was idle, it may be waking up. Please tap Try Again.',
                    true
                );
            }
        }
    }

    // Render App State
    function renderApp() {
        if (!state.player) return;

        // Player Name
        if (elements.playerNameDisplay) {
            elements.playerNameDisplay.textContent = state.player.name;
        }

        const isDrawn = (state.teamsDrawn && state.player.has_picked);

        if (!isDrawn) {
            // State 1: Before the Draw (Waiting Screen)
            if (elements.waitingSection) elements.waitingSection.style.display = 'block';
            if (elements.revealedSection) elements.revealedSection.style.display = 'none';
        } else {
            // State 2: After the Draw (Reveal Screen & Squad Rosters)
            if (elements.waitingSection) elements.waitingSection.style.display = 'none';
            if (elements.revealedSection) elements.revealedSection.style.display = 'block';

            renderRevealBanner();
            renderSquadRosters();
        }
    }

    // Render Reveal Banner: "You are on Runda FC"
    function renderRevealBanner() {
        if (!elements.revealBanner || !state.player) return;

        const teamName = state.player.team_name || 'Your Squad';
        const teamId = state.player.team_id;
        const nameLower = teamName.toLowerCase();
        let teamClass = 'runda';
        if (teamId === 2 || nameLower.includes('makongeni')) {
            teamClass = 'makongeni';
        } else if (teamId === 3 || nameLower.includes('hostel') || nameLower.includes('parklands')) {
            teamClass = 'team-3';
        } else if (teamId === 1 || nameLower.includes('runda')) {
            teamClass = 'runda';
        }

        // Assign team class for styling & colored glow
        elements.revealBanner.className = `reveal-banner ${teamClass}`;

        if (elements.revealTeamName) {
            elements.revealTeamName.textContent = `You are on ${teamName}`;
        }

        if (elements.revealSubtext) {
            elements.revealSubtext.textContent = `Squad balanced & confirmed. See full team lineups and match scoreboard below.`;
        }

        if (!state.hasPlayedReveal) {
            state.hasPlayedReveal = true;
            elements.revealBanner.style.animation = 'none';
            void elements.revealBanner.offsetHeight; // trigger reflow
            elements.revealBanner.style.animation = 'revealPop 0.8s cubic-bezier(0.16, 1, 0.3, 1)';
        }
    }

    // Render Full Squad Rosters (Names ONLY - strictly no tier information revealed)
    function renderSquadRosters() {
        if (!elements.teamsGrid || !state.teams) return;

        const html = state.teams.map(team => {
            const isViewerTeam = (state.player && state.player.team_id === team.id);
            const badgeSvg = window.TurfIcons 
                ? TurfIcons.teamBadge(team.name, 34)
                : `<span class="club-crest-pill">${escapeHtml(team.name.substring(0, 3).toUpperCase())}</span>`;

            let rosterItemsHtml = '';
            if (team.roster && team.roster.length > 0) {
                rosterItemsHtml = team.roster.map((member, index) => {
                    const isCurrentPlayer = (member.name === state.player.name);
                    return `
                        <li class="roster-item ${isCurrentPlayer ? 'roster-item-user' : ''}" style="padding:0.5rem 0.75rem; border-radius:var(--radius-sm); margin-bottom:0.35rem; display:flex; justify-content:space-between; align-items:center; background:rgba(255,255,255,0.025); font-size:0.9rem;">
                            <span class="roster-item-name" style="display:flex; align-items:center; gap:0.5rem;">
                                <span style="color:var(--text-dim); font-size:0.75rem; min-width:22px;">#${index + 1}</span>
                                <span style="font-weight:${isCurrentPlayer ? '800' : '600'}; color:var(--text-primary);">${escapeHtml(member.name)}</span>
                            </span>
                            ${isCurrentPlayer ? '<span class="tier-badge" style="background:var(--btn-primary-bg); color:var(--btn-primary-text); font-weight:800; font-size:0.7rem; padding:0.15rem 0.5rem;">YOU</span>' : ''}
                        </li>
                    `;
                }).join('');
            } else {
                rosterItemsHtml = `<li class="roster-empty" style="padding:1rem; text-align:center; color:var(--text-dim); font-size:0.85rem;">No players assigned yet.</li>`;
            }

            return `
                <div class="player-squad-card ${isViewerTeam ? 'is-viewer-team' : ''}" id="playerTeamCard-${team.id}">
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

        elements.teamsGrid.innerHTML = html;
    }

    // Helper: case-insensitive substring
    function stripos(haystack, needle) {
        return (haystack || '').toLowerCase().indexOf((needle || '').toLowerCase()) !== -1;
    }

    // Toast Message System
    function showToast(message, type = 'info') {
        if (!elements.toastContainer) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;

        let icon = '';
        if (window.TurfIcons) {
            if (type === 'success') icon = TurfIcons.icon('check', { width: 16, height: 16 });
            else if (type === 'error') icon = TurfIcons.icon('alert', { width: 16, height: 16 });
            else icon = TurfIcons.icon('ball', { width: 16, height: 16 });
        } else {
            icon = type === 'success' ? '✓' : '!';
        }
        toast.innerHTML = `<span style="display:inline-flex;align-items:center;">${icon}</span> <span>${escapeHtml(message)}</span>`;

        elements.toastContainer.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(-10px)';
            setTimeout(() => {
                if (toast.parentNode) {
                    toast.parentNode.removeChild(toast);
                }
            }, 300);
        }, 4000);
    }

    // Show friendly error page
    function showError(title, message, showRetry = false) {
        if (elements.loadingView) elements.loadingView.style.display = 'none';
        if (elements.appView) elements.appView.style.display = 'none';
        if (elements.errorView) {
            elements.errorView.style.display = 'block';
            const errorTitle = document.getElementById('errorTitle');
            const errorDesc = document.getElementById('errorDesc');
            if (errorTitle) errorTitle.textContent = title;
            if (errorDesc) errorDesc.textContent = message;
            if (elements.retryLoadBtn) {
                elements.retryLoadBtn.style.display = showRetry ? 'inline-block' : 'none';
            }
        }
    }

    // Safe string escape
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
