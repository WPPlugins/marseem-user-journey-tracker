
(function () {
    'use strict';

    if (
        typeof window.marseemPageView === 'undefined' ||
        !window.marseemPageView.ajaxUrl ||
        !window.marseemPageView.nonce
    ) {
        return;
    }

    if (window.__marseemPageViewTrackerInitialized) {
        return;
    }

    if (window.top !== window.self) {
        return;
    }

    window.__marseemPageViewTrackerInitialized = true;

    var pageId = Number(window.marseemPageView.pageId || 0);
    var pageTitle = window.marseemPageView.pageTitle || '';
    var ajaxUrl = window.marseemPageView.ajaxUrl;
    var nonce = window.marseemPageView.nonce;

    if (pageId < 0) {
        return;
    }

    function createPageViewId() {
        if (
            window.crypto &&
            typeof window.crypto.randomUUID === 'function'
        ) {
            return window.crypto.randomUUID();
        }

        return 'pv_' + Date.now() + '_' +
            Math.random().toString(36).substring(2) + '_' +
            Math.random().toString(36).substring(2);
    }

    var pageViewId = createPageViewId();
    var activeVisitsKey = 'marseem_tracker_active_visits_v1';

    function readActiveVisits() {
        try {
            var stored = JSON.parse(
                localStorage.getItem(activeVisitsKey) || '{}'
            );
            return stored && typeof stored === 'object' ? stored : {};
        } catch (e) {
            return {};
        }
    }

    function registerThisVisit() {
        try {
            var visits = readActiveVisits();
            visits[pageViewId] = Date.now();
            localStorage.setItem(activeVisitsKey, JSON.stringify(visits));
        } catch (e) {}
    }

    function removeThisVisit() {
        try {
            var visits = readActiveVisits();
            delete visits[pageViewId];
            localStorage.setItem(activeVisitsKey, JSON.stringify(visits));
        } catch (e) {}
    }

    function post(data, useBeacon) {
        if (useBeacon && navigator.sendBeacon) {
            try {
                if (navigator.sendBeacon(ajaxUrl, data)) {
                    return true;
                }
            } catch (e) {}
        }

        try {
            fetch(ajaxUrl, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                keepalive: true
            });
            return true;
        } catch (e) {
            return false;
        }
    }

    function sendBulkHeartbeat() {
        registerThisVisit();

        var now = Date.now();
        var visits = readActiveVisits();
        var liveIds = [];

        Object.keys(visits).forEach(function (id) {
            var seen = Number(visits[id] || 0);

            if (seen > 0 && now - seen <= 90000) {
                liveIds.push(id);
            } else {
                delete visits[id];
            }
        });

        try {
            localStorage.setItem(activeVisitsKey, JSON.stringify(visits));
        } catch (e) {}

        if (!liveIds.length) {
            return;
        }

        var bulkData = new FormData();
        bulkData.append('action', 'marseem_tracker_bulk_heartbeat');
        bulkData.append('nonce', nonce);
        bulkData.append('visit_ids', JSON.stringify(liveIds.slice(0, 30)));

        post(bulkData, false);
    }

    registerThisVisit();

    var sessionId = '';
    var sessionStorageKey = 'marseem_tracker_session_v1';
    var sessionNow = Date.now();

    try {
        var storedSession = JSON.parse(
            localStorage.getItem(sessionStorageKey) || 'null'
        );

        if (
            storedSession &&
            storedSession.id &&
            storedSession.lastActivity &&
            (sessionNow - Number(storedSession.lastActivity)) < 1800000
        ) {
            sessionId = String(storedSession.id).substring(0, 64);
        } else {
            sessionId = 'ss_' + sessionNow + '_' +
                Math.random().toString(36).substring(2, 18);
        }

        localStorage.setItem(
            sessionStorageKey,
            JSON.stringify({
                id: sessionId,
                lastActivity: sessionNow
            })
        );
    } catch (sessionStorageError) {
        sessionId = 'ss_' + sessionNow + '_' +
            Math.random().toString(36).substring(2, 18);
    }

    function touchTrackerSession() {
        try {
            localStorage.setItem(
                sessionStorageKey,
                JSON.stringify({
                    id: sessionId,
                    lastActivity: Date.now()
                })
            );
        } catch (sessionStorageError) {}
    }

    var finalSent = false;
    var activeStartedAt = Date.now();

    function activeSeconds() {
        return Math.max(
            1,
            Math.floor((Date.now() - activeStartedAt) / 1000) + 1
        );
    }

    function sendUpdate(isFinal) {
        touchTrackerSession();

        if (finalSent) {
            return;
        }

        if (isFinal) {
            finalSent = true;
            removeThisVisit();
        }

        var data = new FormData();

        data.append('action', 'marseem_track_time_spent');
        data.append('nonce', nonce);
        data.append('visit_id', pageViewId);
        data.append('session_id', sessionId);
        data.append('page_id', String(pageId));
        data.append('page_title', pageTitle);
        data.append('time_spent', String(activeSeconds()));
        data.append('is_final', isFinal ? '1' : '0');

        post(data, isFinal);
    }

    function finish() {
        if (finalSent) {
            return;
        }

        sendUpdate(true);
    }

    sendUpdate(false);
    setTimeout(sendBulkHeartbeat, 1200);

    setInterval(function () {
        if (!finalSent) {
            sendUpdate(false);
            sendBulkHeartbeat();
        }
    }, 15000);

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && !finalSent) {
            sendUpdate(false);
            sendBulkHeartbeat();
        }
    });

    window.addEventListener('pageshow', function (event) {
        if (event && event.persisted) {
            pageViewId = createPageViewId();
        }

        finalSent = false;
        sendUpdate(false);
    });

    window.addEventListener('pagehide', finish, false);
})();
