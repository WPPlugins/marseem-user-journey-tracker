
(function () {
    'use strict';

    if (typeof window.marseemAdminDashboard === 'undefined') {
        return;
    }

    var widgetClasses = [
        'marseem-active-users-widget',
        'marseem-overall-activity-widget',
        'marseem-latest-activity-widget'
    ];

    var widgets = widgetClasses.map(function (className) {
        return document.querySelector('.' + className);
    }).filter(Boolean);

    if (widgets.length) {
        var wrapper = document.createElement('div');
        wrapper.id = 'marseem-dashboard-widgets';
        wrapper.style.display = 'flex';
        wrapper.style.flexWrap = 'wrap';
        wrapper.style.gap = '20px';
        wrapper.style.width = '100%';
        wrapper.style.boxSizing = 'border-box';

        widgets[0].parentNode.insertBefore(wrapper, widgets[0]);

        var savedWidgetOrder =
            window.marseemAdminDashboard.savedWidgetOrder || [];

        if (Array.isArray(savedWidgetOrder)) {
            savedWidgetOrder.forEach(function (className) {
                if (widgetClasses.indexOf(className) !== -1) {
                    var savedWidget = document.querySelector('.' + className);

                    if (savedWidget && widgets.indexOf(savedWidget) !== -1) {
                        wrapper.appendChild(savedWidget);
                    }
                }
            });
        }

        widgets.forEach(function (widget) {
            if (widget.parentNode !== wrapper) {
                wrapper.appendChild(widget);
            }

            widget.style.flex = '1 1 280px';
            widget.style.minWidth = '0';
            widget.style.margin = '0';
            widget.draggable = true;
            widget.style.cursor = 'move';
        });

        var draggedWidget = null;

        function saveOrder() {
            var form = new FormData();

            form.append('action', 'marseem_save_widget_order');
            form.append('nonce', window.marseemAdminDashboard.nonce);

            form.append(
                'order',
                JSON.stringify(
                    Array.from(wrapper.children).map(function (widget) {
                        return widgetClasses.find(function (className) {
                            return widget.classList.contains(className);
                        });
                    }).filter(Boolean)
                )
            );

            fetch(window.marseemAdminDashboard.ajaxUrl, {
                method: 'POST',
                body: form,
                credentials: 'same-origin'
            });
        }

        widgets.forEach(function (widget) {
            widget.addEventListener('dragstart', function () {
                draggedWidget = this;
                this.style.opacity = '0.5';
            });

            widget.addEventListener('dragend', function () {
                this.style.opacity = '1';
                draggedWidget = null;
                saveOrder();
            });

            widget.addEventListener('dragover', function (event) {
                event.preventDefault();
            });

            widget.addEventListener('drop', function (event) {
                event.preventDefault();

                if (!draggedWidget || draggedWidget === this) {
                    return;
                }

                var rect = this.getBoundingClientRect();

                if (event.clientX < rect.left + rect.width / 2) {
                    wrapper.insertBefore(draggedWidget, this);
                } else {
                    wrapper.insertBefore(draggedWidget, this.nextSibling);
                }

                saveOrder();
            });
        });
    }

    var master = document.getElementById('marseem-select-all');

    if (master) {
        master.addEventListener('change', function () {
            document.querySelectorAll('input[name="log_ids[]"]').forEach(function (checkbox) {
                checkbox.checked = master.checked;
            });
        });
    }

    var activeToggle = document.getElementById('marseem-active-toggle');

    if (activeToggle) {
        var activeExpanded = false;

        activeToggle.addEventListener('click', function () {
            activeExpanded = !activeExpanded;

            document.querySelectorAll(
                '.marseem-active-users-widget > div[style*="border-top"] > div'
            ).forEach(function (item, index) {
                if (index > 0) {
                    item.style.display = activeExpanded ? 'block' : 'none';
                }
            });

            activeToggle.textContent = activeExpanded ? '▲' : '▼';
        });
    }

    var latestToggle = document.getElementById('marseem-latest-activity-toggle');

    if (latestToggle) {
        var latestExpanded = false;

        var latestActivities = document.querySelectorAll(
            '.marseem-latest-activity-widget > div'
        );

        latestToggle.addEventListener('click', function () {
            latestExpanded = !latestExpanded;

            latestActivities.forEach(function (item, index) {
                item.style.display =
                    latestExpanded || index === 1 ? 'block' : 'none';
            });

            latestToggle.textContent = latestExpanded ? '▲' : '▼';
        });
    }
})();


(function () {
    'use strict';

    if (
        typeof window.marseemAdminDashboard === 'undefined' ||
        !window.marseemAdminDashboard.ajaxUrl
    ) {
        return;
    }

    var ajaxUrl = window.marseemAdminDashboard.ajaxUrl;

    var widget = document.querySelector(
        '.marseem-latest-activity-widget'
    );

    if (!widget) {
        return;
    }

    var busy = false;
    var initialized = false;
    var lastSignature = '';

    function normalize(value) {
        return String(value || '').replace(/\s+/g, ' ').trim();
    }

    function getRowData(row) {
        var link = row.querySelector('.marseem-latest-user-link');

        return {
            name: link ? normalize(link.textContent) : '',
            ip: row.children[1]
                ? normalize(row.children[1].textContent) : '',
            action: row.children[2]
                ? normalize(row.children[2].textContent) : '',
            date: row.children[3]
                ? normalize(row.children[3].textContent) : ''
        };
    }

    function formatActiveDuration(value) {
        var seconds = Math.max(0, parseInt(value || 0, 10) || 0);
        var minutes = Math.floor(seconds / 60);
        var remaining = seconds % 60;

        if (minutes >= 60) {
            var hours = Math.floor(minutes / 60);
            minutes = minutes % 60;
            return hours + 'h ' + minutes + 'm ' + remaining + 's Active';
        }

        return minutes + 'm ' + remaining + 's Active';
    }

    function matches(row, item) {
        var current = getRowData(row);

        return current.name === normalize(item.user_name || 'Visitor') &&
            current.ip === normalize(item.ip_address || '') &&
            current.action === normalize(
                (item.action || '') + ' · ' +
                (item.page_title || 'Unknown Page') + ' · ' +
                formatActiveDuration(item.time_spent)
            ) &&
            current.date === normalize(item.created_at || '') &&
            row.getAttribute('data-visitor-active') ===
                (parseInt(item.visitor_is_active || 0, 10) === 1 ? '1' : '0');
    }

    function updateExistingRow(row, item) {
        row.setAttribute(
            'data-visitor-active',
            parseInt(item.visitor_is_active || 0, 10) === 1 ? '1' : '0'
        );

        row.setAttribute('data-active-status-updated', String(Date.now()));

        var link = row.querySelector('.marseem-latest-user-link');

        if (link) {
            link.textContent = item.user_name || 'Visitor';
            link.dataset.userName = item.user_name || '';
            link.dataset.ip = item.ip_address || '';

            var adminUrl = ajaxUrl.replace(
                'admin-ajax.php',
                'admin.php'
            );

            var params = new URLSearchParams();
            params.set('page', 'marseem-tracker');

            if (item.user_name) {
                params.set('visitor_filter', item.user_name);
            }

            link.href = adminUrl + '&' + params.toString();
        }

        if (row.children[1]) {
            row.children[1].textContent = item.ip_address || '';
        }

        if (row.children[2]) {
            row.children[2].textContent =
                (item.action || '') + ' · ' +
                (item.page_title || 'Unknown Page') + ' · ' +
                formatActiveDuration(item.time_spent);
        }

        if (row.children[3]) {
            row.children[3].textContent = item.created_at || '';
        }
    }

    function refresh() {
        if (busy) {
            return;
        }

        busy = true;

        fetch(
            ajaxUrl +
            '?action=marseem_tracker_get_latest_activity' +
'&nonce=' + encodeURIComponent(window.marseemAdminDashboard.nonce) +
'&_=' + Date.now(),            {
                cache: 'no-store',
                credentials: 'same-origin'
            }
        )
        .then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            return response.json();
        })
        .then(function (result) {
            if (
                !result ||
                !result.success ||
                !result.data ||
                !Array.isArray(result.data.activities)
            ) {
                return;
            }

            var activities = result.data.activities;
            var signature = JSON.stringify(activities);

            if (signature === lastSignature) {
                var currentRows = Array.from(widget.children).slice(1);

                activities.forEach(function (item, index) {
                    var currentRow = currentRows[index];

                    if (!currentRow) {
                        return;
                    }

                    currentRow.setAttribute(
                        'data-visitor-active',
                        parseInt(item.visitor_is_active || 0, 10) === 1 ? '1' : '0'
                    );

                    currentRow.setAttribute(
                        'data-active-status-updated',
                        String(Date.now())
                    );
                });

                return;
            }

            lastSignature = signature;

            var header = widget.children[0];

            if (!header) {
                return;
            }

            var rows = Array.from(widget.children).slice(1);

            if (!initialized) {
                initialized = true;

                if (
                    rows.length === activities.length &&
                    activities.every(function (item, index) {
                        return rows[index] && matches(rows[index], item);
                    })
                ) {
                    return;
                }
            }

            var count = Math.min(rows.length, activities.length);

            for (var i = 0; i < count; i++) {
                if (
                    normalize(rows[i].textContent) !==
                    'No recent activity.'
                ) {
                    updateExistingRow(rows[i], activities[i]);
                }
            }

            if (activities.length > rows.length && rows.length > 0) {
                var template = rows[0];

                for (var j = rows.length; j < activities.length; j++) {
                    var newRow = template.cloneNode(true);
                    newRow.style.display = 'none';

                    updateExistingRow(newRow, activities[j]);
                    widget.appendChild(newRow);
                }
            }
        })
        .catch(function (error) {
            console.error('Latest Activity refresh failed:', error);
        })
        .finally(function () {
            busy = false;
        });
    }

    refresh();
    window.setInterval(refresh, 60000);
})();


(function () {
    'use strict';

    if (
        typeof window.marseemAdminDashboard === 'undefined' ||
        !window.marseemAdminDashboard.ajaxUrl
    ) {
        return;
    }

    var overallAjaxUrl = window.marseemAdminDashboard.ajaxUrl;
    var widget = document.querySelector('.marseem-overall-activity-widget');

    if (!widget) {
        return;
    }

    var busy = false;

    function refreshOverallActivity() {
        if (busy) {
            return;
        }

        busy = true;

        fetch(
            overallAjaxUrl +
            '?action=marseem_tracker_get_overall_activity' +
'&nonce=' + encodeURIComponent(window.marseemAdminDashboard.nonce) +
'&_=' + Date.now(),
            {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'Cache-Control': 'no-cache' }
            }
        )
        .then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            return response.json();
        })
        .then(function (result) {
            if (!result || !result.success || !result.data) {
                throw new Error('Overall Activity returned an invalid response');
            }

            var data = result.data;

            var unique = document.getElementById('marseem-overall-unique');
            var views = document.getElementById('marseem-overall-views');
            var actions = document.getElementById('marseem-overall-actions');
            var time = document.getElementById('marseem-overall-time');

            if (unique) {
                unique.textContent = Number(data.unique_visitors || 0).toLocaleString();
            }

            if (views) {
                views.textContent = Number(data.page_views || 0).toLocaleString();
            }

            if (actions) {
                actions.textContent = Number(data.total_actions || 0).toLocaleString();
            }

            if (time) {
                time.textContent = (Number(data.average_time || 0) / 60).toFixed(1) + ' min';
            }
        })
        .catch(function (error) {
            console.error('Overall Activity refresh failed:', error);
        })
        .finally(function () {
            busy = false;
        });
    }

    refreshOverallActivity();
    window.setInterval(refreshOverallActivity, 60000);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            refreshOverallActivity();
        }
    });
})();


(function () {
    'use strict';

    if (
        typeof window.marseemAdminDashboard === 'undefined' ||
        !window.marseemAdminDashboard.ajaxUrl
    ) {
        return;
    }

    var ajaxUrl = window.marseemAdminDashboard.ajaxUrl;

    var activeRefreshInFlight = false;

    function activeRefresh() {
        if (activeRefreshInFlight) {
            return;
        }

        activeRefreshInFlight = true;

        var activeRefreshController =
            typeof AbortController !== 'undefined'
                ? new AbortController()
                : null;

        var activeRefreshTimeout = setTimeout(function () {
            if (activeRefreshController) {
                activeRefreshController.abort();
            }
            activeRefreshInFlight = false;
        }, 12000);

       fetch(
    ajaxUrl +
    '?action=marseem_tracker_get_active_users' +
    '&nonce=' + encodeURIComponent(window.marseemAdminDashboard.nonce) +
    '&_=' + Date.now(),
    {
        cache: 'no-store',
                credentials: 'same-origin',
                signal: activeRefreshController
                    ? activeRefreshController.signal
                    : undefined
            }
        )
        .then(function (response) {
            return response.json();
        })
        .then(function (data) {
            if (!data || !data.success || !data.data) {
                return;
            }

            var count = document.querySelector(
                '.marseem-active-users-number'
            );

            var users = data.data.users || [];

            
            if (count) {
                count.textContent = String(
                    typeof data.data.count !== 'undefined'
                        ? data.data.count
                        : users.length
                );
            }

            document.dispatchEvent(
                new CustomEvent('marseem-active-data', {
                    detail: users
                })
            );

            var activeList = document.querySelector(
                '.marseem-active-users-widget > div[style*="border-top"]'
            );

            if (!activeList) {
                return;
            }

            var toggle = document.getElementById('marseem-active-toggle');

            if (users.length > 1 && !toggle) {
                var activeHeader = document.querySelector(
                    '.marseem-active-users-widget > div:first-child'
                );

                if (activeHeader) {
                    toggle = document.createElement('button');
                    toggle.type = 'button';
                    toggle.id = 'marseem-active-toggle';
                    toggle.textContent = '▼';
                    toggle.style.border = '0';
                    toggle.style.background = 'none';
                    toggle.style.cursor = 'pointer';
                    toggle.style.fontSize = '14px';
                    toggle.style.color = '#646970';
                    toggle.style.padding = '0';

                    activeHeader.appendChild(toggle);

                    toggle.addEventListener('click', function () {
                        var expanded =
                            toggle.textContent.trim() === '▲';

                        var activeUsers = document.querySelectorAll(
                            '.marseem-active-users-widget > div[style*="border-top"] > div'
                        );

                        for (var i = 1; i < activeUsers.length; i++) {
                            activeUsers[i].style.display =
                                expanded ? 'none' : 'block';
                        }

                        toggle.textContent = expanded ? '▼' : '▲';
                    });
                }
            } else if (users.length <= 1 && toggle) {
                toggle.remove();
                toggle = null;
            }

            var expanded =
                toggle && toggle.textContent.trim() === '▲';

            activeList.innerHTML = '';

            for (var i = 0; i < users.length; i++) {
                var user = users[i];
                var name = user.user_name || 'Visitor';
                var ip = user.ip_address || 'Unknown IP';

                var row = document.createElement('div');
                row.style.marginBottom = '8px';

                if (i > 0 && !expanded) {
                    row.style.display = 'none';
                }

                var nameRow = document.createElement('div');
                nameRow.style.fontSize = '13px';
                nameRow.style.fontWeight = '600';

                var dot = document.createElement('span');
                dot.className = 'marseem-active-dot';

                var link = document.createElement('a');
                link.href =
                    ajaxUrl.replace('admin-ajax.php', 'admin.php') +
                    '?page=marseem-tracker' +
                    '&visitor_filter=' +
                    encodeURIComponent(name + '|' + ip);

                link.style.textDecoration = 'none';
                link.textContent = name;

                nameRow.appendChild(dot);
                nameRow.appendChild(link);

                var ipRow = document.createElement('div');
                ipRow.style.marginLeft = '16px';
                ipRow.style.marginTop = '2px';
                ipRow.style.fontSize = '11px';
                ipRow.style.color = '#8c8f94';
                ipRow.textContent = ip;

                row.appendChild(nameRow);
                row.appendChild(ipRow);
                activeList.appendChild(row);
            }
        })
        .catch(function () {})
        .finally(function () {
            clearTimeout(activeRefreshTimeout);
            activeRefreshInFlight = false;
        });
    }

    // Refresh active visitors every five seconds.
    activeRefresh();
    setInterval(activeRefresh, 5000);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            activeRefresh();
        }
    });
})();

(function(){

var activeBulbRefreshInFlight = false;

function refreshActiveBulbs(providedRows) {
    // Always target the main tracker log table, not any other table on the dashboard.
    var trackerTable = document.getElementById('marseem-tracker-logs');
    if (!trackerTable) {
        return;
    }

    var rows = trackerTable.querySelectorAll('tbody tr[data-log-id]');
    // Do not stop when the table has no rows yet: an active visit may be the first row.

    // The active-users widget passes its already-fetched rows here. That promise
    // resolves to parsed data, not a Fetch Response, so only call response.json()
    // for the standalone initial fetch. This is the key path that keeps table rows
    // synchronized with the widget without another recurring server request.
    var activeDataPromise;
    if (Array.isArray(providedRows)) {
        activeDataPromise = Promise.resolve({
            success: true,
            data: { users: providedRows }
        });
    } else {
        // Keep table fallback requests single-filed, but never let a stalled
        // request block all future heartbeat corrections.
        if (activeBulbRefreshInFlight) {
            return;
        }
        activeBulbRefreshInFlight = true;

        var bulbRefreshController = typeof AbortController !== 'undefined'
            ? new AbortController()
            : null;
        var bulbRefreshTimeout = setTimeout(function() {
            if (bulbRefreshController) {
                bulbRefreshController.abort();
            }
            activeBulbRefreshInFlight = false;
        }, 12000);

        activeDataPromise = fetch(
            window.marseemAdminDashboard.ajaxUrl +
            '?action=marseem_tracker_get_active_users' +
'&nonce=' + encodeURIComponent(window.marseemAdminDashboard.nonce) +
'&_=' + Date.now(),
            {
                cache: 'no-store',
                signal: bulbRefreshController ? bulbRefreshController.signal : undefined
            }
        ).then(function(response) {
            if (!response.ok) {
                throw new Error('Active-user refresh failed with HTTP ' + response.status);
            }
            return response.json();
        }).finally(function() {
            clearTimeout(bulbRefreshTimeout);
            activeBulbRefreshInFlight = false;
        });
    }

    activeDataPromise.then(
        function(data) {

            if (
                !data.success ||
                !data.data ||
                !data.data.users
            ) {
                return;
            }

            var activeUsers = {};
            var activeRows =
                data.data.users || [];

            /*
             * Build active visit list.
             */
            for (
                var i = 0;
                i < activeRows.length;
                i++
            ) {

                var activeRow =
                    activeRows[i];
// The endpoint already filters stale Page View rows, and the active widget
                // passes its fresh active list here. Do not re-parse server timestamps
                // in the browser; timezone parsing differences can suppress valid rows.
                var activeVisitId = String(activeRow.visit_id || '').trim();
                var activeDbId = String(parseInt(activeRow.id || '0', 10) || '');
                var activeUserName = String(activeRow.user_name || 'Visitor');
                var activeIpAddress = String(activeRow.ip_address || 'Unknown IP');
                var activeIdentityKey = 'identity:' + activeUserName + '|' + activeIpAddress; // metadata only; never used to mark rows active

                // Track the exact active database row first. This prevents old
                // historical rows for the same username/IP from inheriting the
                // green active animation just because another visit is active.
                if (activeDbId) {
                    activeUsers['row:' + activeDbId] = true;
                }
                if (activeVisitId) {
                    activeUsers[activeVisitId] = true;
                    activeUsers['visit:' + activeVisitId] = true;
                }

                /*
                 * Find the same visit using the database row ID first, then visit ID.
                 * The identity fallback supports older records that predate visit_id.
                 */
                var existingRow = activeDbId
                    ? trackerTable.querySelector('tbody tr[data-log-id="' + activeDbId + '"]')
                    : null;

                if (!existingRow && activeVisitId) {
                    existingRow = trackerTable.querySelector(
                        'tbody tr[data-visit-id="' + activeVisitId.replace(/"/g, '\\"') + '"]'
                    );
                }

                /*
                 * Create row if it does not exist.
                 */
                if (!existingRow) {

                    var newRow =
                        document.createElement(
                            'tr'
                        );

                    newRow.setAttribute(
                        'data-log-id',
                        String(
                            activeRow.id ||
                            ''
                        )
                    );

                    newRow.setAttribute(
                        'data-user-name',
                        activeRow.user_name ||
                        ''
                    );

                    newRow.setAttribute(
                        'data-ip',
                        activeRow.ip_address ||
                        ''
                    );

                    newRow.setAttribute(
                        'data-visit-id',
                        activeVisitId
                    );
                    newRow.setAttribute('data-identity-key', activeIdentityKey);

                    newRow.innerHTML =
                        '<td class="check-column">' +
                            '<input type="checkbox" ' +
                            'name="log_ids[]" value="' +
                            String(
                                activeRow.id ||
                                ''
                            ) +
                            '">' +
                        '</td>' +

                        '<td>' +
                            String(
                                activeRow.id ||
                                ''
                            ) +
                        '</td>' +

                        '<td data-column="ip">' +
                            String(
                                activeRow.ip_address ||
                                ''
                            ) +
                        '</td>' +

                        '<td data-column="email">' +
                            String(
                                activeRow.user_email ||
                                'No'
                            ) +
                        '</td>' +

                        '<td data-column="user">' +
    (
        activeRow.user_email &&
        activeRow.user_email !== 'No' &&
        activeRow.user_name &&
        activeRow.user_name !== 'Visitor'
            ? '<span class="marseem-user-name-text marseem-active-user-name">' +
                String(
                    activeRow.user_name
                ) +
              '</span>'
            : '<span class="marseem-user-name-text marseem-active-user-name">' +
                String(
                    activeRow.user_name ||
                    'Visitor'
                ) +
              '</span>'
    ) +
'</td>' +

                        '' +

                        '<td data-column="page-id">' +                            String(
                                activeRow.page_id ||
                                ''
                            ) +
                        '</td>' +

                        '<td data-column="page-title">' +
                            String(
                                activeRow.page_title ||
                                'Unknown'
                            ) +
                        '</td>' +

                        '' +

                        '' +

'' +

'' +

                        '' +

                        '<td data-column="time">' +
                            '00:00:01' +
                        '</td>' +

                        '<td data-column="date">' +
                            String(
                                activeRow.last_seen ||
                                ''
                            ) +
                        '</td>';

                    var tableBody = trackerTable.querySelector('tbody');

                    if (tableBody) {
                        tableBody.insertBefore(newRow, tableBody.firstChild);
                    } else {
                        // If the table's body has not been initialized yet, retry on
                        // the next shared active-user update rather than losing the row.
                        continue;
                    }

                    existingRow =
                        newRow;
                }

                existingRow.setAttribute('data-user-name', activeUserName);
                existingRow.setAttribute('data-ip', activeIpAddress);
                existingRow.setAttribute('data-visit-id', activeVisitId);
                existingRow.setAttribute('data-identity-key', activeIdentityKey);

                // The active status is valid only while successful server confirmations keep arriving.
                existingRow.setAttribute('data-tracker-active', '1');
                existingRow.setAttribute('data-tracker-active-confirmed-at', String(Date.now()));

/*
                 * Synchronize the server time.
                 */
                var serverSeconds =
    Math.max(
        1,
        parseInt(
            activeRow.time_spent ||
            1,
            10
        )
    );

var currentBase =
    parseInt(
        existingRow.getAttribute(
            'data-stopwatch-base'
        ) || '0',
        10
    );

if (!currentBase) {

    existingRow.setAttribute(
        'data-stopwatch-base',
        String(
            serverSeconds
        )
    );

    existingRow.setAttribute(
        'data-stopwatch-sync',
        String(
            Date.now()
        )
    );
}
                var timeCell =
    existingRow.querySelector(
        'td[data-column="time"]'
    );

if (
    timeCell &&
    !existingRow.getAttribute(
        'data-stopwatch-base'
    )
) {

    var hours =
        Math.floor(
            serverSeconds / 3600
        );

    var minutes =
        Math.floor(
            (
                serverSeconds %
                3600
            ) / 60
        );

    var seconds =
        serverSeconds % 60;

    timeCell.textContent =
        String(hours).padStart(2, '0') +
        ':' +
        String(minutes).padStart(2, '0') +
        ':' +
        String(seconds).padStart(2, '0');
}
            }

            /*
             * Update active bulbs.
             */
            var currentRows =
                trackerTable.querySelectorAll(
                    'tbody tr[data-log-id]'
                );

            for (
                var j = 0;
                j < currentRows.length;
                j++
            ) {

                var row =
                    currentRows[j];

                var rowId = String(row.getAttribute('data-log-id') || '').trim();
                var visitId = row.getAttribute('data-visit-id') || '';

                var userCell =
                    row.querySelector(
                        'td[data-column="user"]'
                    );

                if (!userCell) {
                    continue;
                }

                var nameText =
                    userCell.querySelector(
                        '.marseem-user-name-text'
                    );

                /* Remove any old table-only bulb left in previously rendered markup. */
                var oldDot = userCell.querySelector('.marseem-active-dot');
                if (oldDot) {
                    oldDot.remove();
                }

                // Match only this exact active page visit by database row ID or
                // unique visit_id. Never match by username/IP: one visitor can have
                // multiple page rows, and only the page they are currently viewing
                // should receive the green active indicator.
                var isActiveRow = false;
                if (rowId && activeUsers['row:' + rowId]) {
                    isActiveRow = true;
                } else if (visitId && (activeUsers[visitId] || activeUsers['visit:' + visitId])) {
                    isActiveRow = true;
                }

                if (isActiveRow) {
                    row.setAttribute('data-tracker-active', '1');
                    row.setAttribute('data-tracker-active-confirmed-at', String(Date.now()));
                    if (nameText) {
                        nameText.classList.add('marseem-active-user-name');
                        nameText.setAttribute('title', 'Active now');

                        // Match the normal activity-table text: dark grey, not bold.
                        nameText.style.setProperty('color', '#50575e', 'important');
                        nameText.style.setProperty('-webkit-text-fill-color', '#50575e', 'important');
                        nameText.style.setProperty('font-weight', '400', 'important');
                        nameText.style.setProperty('font-style', 'normal', 'important');
                        nameText.style.setProperty('text-shadow', 'none', 'important');
                        nameText.style.setProperty('animation', 'none', 'important');
                        nameText.style.setProperty('transition', 'none', 'important');
                    }
                } else {
                    row.setAttribute('data-tracker-active', '0');
                    if (nameText) {
                        nameText.classList.remove('marseem-active-user-name');
                        nameText.removeAttribute('title');
                    }
                }
            }
        }
    )
    .catch(
        function() {}
    );
}
document.addEventListener(
    'marseem-active-data',
    function(event) {
        refreshActiveBulbs(
            event.detail || []
        );
    }
);

setTimeout(
    refreshActiveBulbs,
    500
);

// The widget event is the primary update path. Also recheck active users
// periodically so the table can recover if an event is missed or table rows
// are replaced after the widget has already refreshed. This is deliberately
// limited to the active-user endpoint and does not alter visit recording.
setInterval(
    refreshActiveBulbs,
    5000
);

setInterval(
    function() {

        var activeRows =
            document.querySelectorAll(
                'tr[data-log-id][data-stopwatch-base]'
            );

        for (
            var i = 0;
            i < activeRows.length;
            i++
        ) {

            var row =
                activeRows[i];

            var userCell =
                row.querySelector(
                    'td[data-column="user"]'
                );

            /*
             * Only count the currently active page.
             */
            var confirmation = parseInt(row.getAttribute('data-tracker-active-confirmed-at') || '0', 10);
            var confirmedActive = row.getAttribute('data-tracker-active') === '1' &&
                confirmation > 0 && (Date.now() - confirmation) <= 150000;

            var activeNameText = userCell ? userCell.querySelector('.marseem-active-user-name') : null;
            if (!confirmedActive || !userCell || !activeNameText) {
                row.setAttribute('data-tracker-active', '0');
                if (activeNameText) {
                    activeNameText.classList.remove('marseem-active-user-name');
                    activeNameText.removeAttribute('title');
                }
                var staleDot = userCell ? userCell.querySelector('.marseem-active-dot') : null;
                if (staleDot) staleDot.remove();

                // Pause the stopwatch without counting the inactive gap. Preserve the last
                // displayed duration as the new base, then reset its local clock baseline.
                var pausedTimeCell = row.querySelector('td[data-column="time"]');
                if (pausedTimeCell) {
                    var pausedParts = (pausedTimeCell.textContent || '').trim().match(/^(\d+):(\d{2}):(\d{2})$/);
                    if (pausedParts) {
                        var pausedTotal = (parseInt(pausedParts[1], 10) || 0) * 3600 +
                            (parseInt(pausedParts[2], 10) || 0) * 60 +
                            (parseInt(pausedParts[3], 10) || 0);
                        row.setAttribute('data-stopwatch-base', String(pausedTotal));
                    }
                }
                row.setAttribute('data-stopwatch-sync', String(Date.now()));
                continue;
            }

            var base =
                parseInt(
                    row.getAttribute(
                        'data-stopwatch-base'
                    ) || '1',
                    10
                );

            var sync =
                parseInt(
                    row.getAttribute(
                        'data-stopwatch-sync'
                    ) || Date.now(),
                    10
                );

            var elapsed =
                Math.max(
                    0,
                    Math.floor(
                        (
                            Date.now() -
                            sync
                        ) / 1000
                    )
                );
            var total =
                base +
                elapsed;

            var hours =
                Math.floor(
                    total / 3600
                );

            var minutes =
                Math.floor(
                    (
                        total % 3600
                    ) / 60
                );

            var seconds =
                total % 60;

            var timeCell =
                row.querySelector(
                    'td[data-column="time"]'
                );

            if (timeCell) {

                timeCell.textContent =
                    String(hours).padStart(2, '0') +
                    ':' +
                    String(minutes).padStart(2, '0') +
                    ':' +
                    String(seconds).padStart(2, '0');
            }
        }

    },
    1000
);
})();


(function(){

    var retentionToggle =
        document.getElementById('marseem-data-retention-toggle');

    var retentionPanel =
        document.getElementById('marseem-data-retention-options');

    var retentionSelect =
        document.getElementById('marseem-data-retention-select');

    var retentionSave =
        document.getElementById('marseem-save-retention');

    var retentionRun =
        document.getElementById('marseem-run-retention');

    if (!retentionToggle || !retentionPanel) {
        return;
    }

    retentionToggle.addEventListener('click', function(){
        retentionPanel.style.display =
            retentionPanel.style.display === 'none' ? 'block' : 'none';
    });

    if (retentionSelect && retentionSave) {

        retentionSave.addEventListener('click', function(){

            var data = new FormData();

            data.append('action', 'marseem_save_retention');
            data.append('retention', retentionSelect.value);
            data.append('nonce', window.marseemAdminDashboard.retentionNonce);

            fetch(window.marseemAdminDashboard.ajaxUrl, {
                method: 'POST',
                body: data
            })
            .then(function(response){
                return response.json();
            })
            .then(function(result){
                if (result.success) {
                    alert('Data Retention settings saved.');
                } else {
                    alert(result.data || 'Could not save Data Retention settings.');
                }
            })
            .catch(function(){
                alert('Could not save Data Retention settings.');
            });

        });

    }

    if (retentionRun) {

        retentionRun.addEventListener('click', function(){

            if (!confirm('Run Data Retention cleanup now?')) {
                return;
            }

            retentionRun.disabled = true;

            fetch(window.marseemAdminDashboard.ajaxUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body:
                    'action=marseem_run_retention' +
                    '&nonce=' + encodeURIComponent(window.marseemAdminDashboard.retentionNonce)
            })
            .then(function(response){
                return response.json();
            })
            .then(function(result){

                retentionRun.disabled = false;

                if (result.success) {
                    alert('Data Retention cleanup completed.');
                    window.location.reload();
                } else {
                    alert(result.data || 'Could not run Data Retention cleanup.');
                }

            })
            .catch(function(){
                retentionRun.disabled = false;
                alert('Could not run Data Retention cleanup.');
            });

        });

    }

})();


(function () {

    var table =
        document.getElementById(
            'marseem-tracker-logs'
        );

    if (!table) {
        return;
    }

    var lastId = 0;

    table.querySelectorAll('tr[data-log-id]').forEach(
        function (row) {
            var id = parseInt(
                row.getAttribute('data-log-id') || '0',
                10
            );

            if (id > lastId) {
                lastId = id;
            }
        }
    );

    function refreshLatestActivity() {

        fetch(
            window.marseemAdminDashboard.ajaxUrl +
            '?action=marseem_tracker_get_latest_activity' +
'&nonce=' + encodeURIComponent(window.marseemAdminDashboard.nonce) +
'&_=' + Date.now(),
            {
                cache: 'no-store'
            }
        )
        .then(function (response) {
            return response.json();
        })
        .then(function (result) {

            if (
                !result.success ||
                !result.data ||
                !Array.isArray(result.data.activities)
            ) {
                return;
            }

            var tbody = table.querySelector('tbody');

            if (!tbody) {
                return;
            }

            result.data.activities
                .slice()
                .reverse()
                .forEach(function (activity) {

                    var id = parseInt(activity.id || '0', 10);

                    if (
                        !id ||
                        id <= lastId ||
                        table.querySelector(
                            'tr[data-log-id="' + id + '"]'
                        )
                    ) {
                        return;
                    }

                    var row = document.createElement('tr');

                    row.setAttribute('data-log-id', String(id));
                    row.setAttribute('data-user-name', activity.user_name || '');
                    row.setAttribute('data-ip', activity.ip_address || '');
                    row.setAttribute('data-visit-id', activity.visit_id || '');
                    row.setAttribute(
                        'data-marseem-action',
                        activity.action || ''
                    );

                    var values = [
                        '',
                        id,
                        activity.ip_address || '',
                        activity.user_email || 'No',
                        activity.user_name || 'Visitor',
                        activity.page_id || '',
                        activity.page_title || 'Unknown',
                        (function () {
                            var seconds = Math.max(0, parseInt(activity.time_spent || 0, 10) || 0);
                            var hours = Math.floor(seconds / 3600);
                            var minutes = Math.floor((seconds % 3600) / 60);
                            var remainingSeconds = seconds % 60;

                            return String(hours).padStart(2, '0') + ':' +
                                String(minutes).padStart(2, '0') + ':' +
                                String(remainingSeconds).padStart(2, '0');
                        })(),
                        activity.created_at || ''
                    ];

                    var liveColumnNames = [
                        '', '', 'ip', 'email', 'user',
                        'page-id', 'page-title', 'time', 'date'
                    ];

                    values.forEach(function (value, index) {

                        var cell = document.createElement('td');

                        if (liveColumnNames[index]) {
                            cell.setAttribute('data-column', liveColumnNames[index]);
                        }

                        if (index === 0) {
                            cell.className = 'check-column';

                            var checkbox = document.createElement('input');
                            checkbox.type = 'checkbox';
                            checkbox.name = 'log_ids[]';
                            checkbox.value = id;
                            cell.appendChild(checkbox);

                        } else if (index === 4) {
                            var userNameElement = document.createElement(
                                activity.user_email && activity.user_email !== 'No'
                                    ? 'span'
                                    : 'span'
                            );

                            userNameElement.className = 'marseem-user-name-text';
                            userNameElement.textContent = String(value || 'Visitor');
                            cell.appendChild(userNameElement);

                        } else {
                            cell.textContent = String(value);
                        }

                        row.appendChild(cell);
                    });

                    var selectedAction = document.querySelector(
                        'select[name="action_filter"]'
                    );

                    var filterValue = selectedAction
                        ? selectedAction.value.trim()
                        : '';

                    var selectedVisitor = document.querySelector(
                        'select[name="visitor_filter"]'
                    );

                    var visitorValue = selectedVisitor
                        ? selectedVisitor.value.trim()
                        : '';

                    var rowAction = (
                        activity.action || ''
                    ).trim();

                    if (
                        filterValue !== '' &&
                        rowAction !== filterValue
                    ) {
                        return;
                    }

                    if (visitorValue !== '') {
                        var visitorParts = visitorValue.split('|');
                        var visitorName = visitorParts[0] || '';
                        var visitorIp = visitorParts[1] || '';

                        if (
                            (activity.user_name || '') !== visitorName ||
                            (activity.ip_address || '') !== visitorIp
                        ) {
                            return;
                        }
                    }

                    tbody.insertBefore(row, tbody.firstChild);

                    if (id > lastId) {
                        lastId = id;
                    }
                });
        })
        .catch(function (error) {
            console.error(
                'Marseem activity refresh failed:',
                error
            );
        });
    }

    refreshLatestActivity();

    setInterval(
        refreshLatestActivity,
        5000
    );

})();


/*
 * Local-only activity timers.
 * This updates elapsed-time text in the browser once per second and does not
 * make network/database requests. Widget/table data polling stays at 60 sec.
 */
(function () {
    var engagedStates = new WeakMap();
    var latestStates = new WeakMap();

    function parseEngaged(text) {
        var match = String(text || '').match(/Time Spent:\s*(\d+)m\s*(\d+)s/i);
        if (!match) return null;
        return {
            seconds: (parseInt(match[1], 10) || 0) * 60 + (parseInt(match[2], 10) || 0),
            matchedText: match[0]
        };
    }

    function formatEngaged(seconds) {
        seconds = Math.max(0, Math.floor(seconds));
        return Math.floor(seconds / 60) + 'm ' + String(seconds % 60).padStart(2, '0') + 's';
    }

    function parseLatest(text) {
        var match = String(text || '').match(/(?:(\d+)h\s*)?(\d+)m\s*(\d+)s\s+Active\s*$/i);
        if (!match) return null;
        return {
            seconds: (parseInt(match[1] || '0', 10) * 3600) +
                (parseInt(match[2], 10) || 0) * 60 + (parseInt(match[3], 10) || 0),
            matchedText: match[0]
        };
    }

    function formatLatest(seconds) {
        seconds = Math.max(0, Math.floor(seconds));
        var minutes = Math.floor(seconds / 60);
        var remaining = seconds % 60;
        if (minutes >= 60) {
            var hours = Math.floor(minutes / 60);
            minutes = minutes % 60;
            return hours + 'h ' + minutes + 'm ' + remaining + 's Active';
        }
        return minutes + 'm ' + remaining + 's Active';
    }

    function hasFreshActiveStatus(row) {
        if (!row || row.getAttribute('data-visitor-active') !== '1') return false;
        var now = Date.now();
        var confirmedAt = parseInt(row.getAttribute('data-active-status-updated') || '0', 10);
        if (!confirmedAt) {
            row.setAttribute('data-active-status-updated', String(now));
            return true;
        }
        if (now - confirmedAt > 90000) {
            row.setAttribute('data-visitor-active', '0');
            return false;
        }
        return true;
    }

    function updateDuration(element, parsed, identity, stateMap, format, replaceText, visitorIsActive) {
        var now = Date.now();
        var state = stateMap.get(element);
        var currentText = element.textContent || '';
        visitorIsActive = visitorIsActive === true;

        if (!state || state.identity !== identity) {
            state = {
                identity: identity,
                seconds: parsed.seconds,
                lastTick: now,
                lastRendered: parsed.seconds,
                active: visitorIsActive
            };
        } else {
            var elapsed = Math.max(0, Math.floor((now - state.lastTick) / 1000));
            var activeElapsed = state.active ? elapsed : 0;
            if (parsed.seconds !== state.lastRendered) {
                state.seconds = Math.max(parsed.seconds, state.seconds + activeElapsed);
            } else if (activeElapsed > 0) {
                state.seconds += activeElapsed;
            } else {
                state.seconds = Math.max(state.seconds, parsed.seconds);
            }
            state.lastTick = now;
            state.active = visitorIsActive;
        }

        element.textContent = replaceText(currentText, parsed.matchedText, format(state.seconds));
        state.lastRendered = state.seconds;
        stateMap.set(element, state);
    }

    function updateMostEngaged() {
        document.querySelectorAll(' div').forEach(function (element) {
            if (element.children.length) return;
            var text = element.textContent || '';
            if (text.indexOf('Page Views:') === -1 || text.indexOf('Time Spent:') === -1) return;
            var parsed = parseEngaged(text);
            if (!parsed) return;

            var row = element.parentElement;
            var link = row ? row.querySelector('a') : null;
            var ip = row && row.children[1] ? row.children[1].textContent : '';
            var identity = (link ? link.textContent : '') + '|' + ip;
            var visitorIsActive = hasFreshActiveStatus(row);
            updateDuration(element, parsed, identity, engagedStates, formatEngaged, function (current, oldValue, newValue) {
                return current.replace(/Time Spent:\s*\d+m\s*\d+s/i, 'Time Spent: ' + newValue);
            }, visitorIsActive);
        });
    }

    function updateLatestActivity() {
        document.querySelectorAll('.marseem-latest-activity-widget > div').forEach(function (row) {
            if (!row.children || row.children.length < 4) return;
            var link = row.children[0] ? row.children[0].querySelector('a') : null;
            var actionElement = row.children[2];
            if (!actionElement) return;
            var text = actionElement.textContent || '';
            var parsed = parseLatest(text);
            if (!parsed) return;

            var actionPrefix = text.slice(0, text.length - parsed.matchedText.length).trim();
            var identity = [
                link ? link.textContent : '',
                row.children[1] ? row.children[1].textContent : '',
                row.children[3] ? row.children[3].textContent : '',
                actionPrefix
            ].join('|');

            var visitorIsActive = hasFreshActiveStatus(row);
            updateDuration(actionElement, parsed, identity, latestStates, formatLatest, function (current, oldValue, newValue) {
                return current.slice(0, current.length - oldValue.length) + newValue;
            }, visitorIsActive);
        });
    }

    function tickLocalDurations() {
        if (document.hidden) return;
        updateMostEngaged();
        updateLatestActivity();
    }

    tickLocalDurations();
    window.setInterval(tickLocalDurations, 1000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) tickLocalDurations();
    });
})();


(function(){

    var bubble = document.getElementById('recent-activity-bubble');
    var seenKey = 'recentActivitySeen';

    if (
        bubble &&
        !localStorage.getItem(seenKey)
    ) {
        bubble.style.display = 'inline-block';
        localStorage.setItem(seenKey, '1');

        setTimeout(function(){
            bubble.style.display = 'none';
        }, 5000);
    }

})();


(function(){

    var exportButton = document.getElementById('marseem-export-csv');
    var exportPanel = document.getElementById('marseem-export-csv-options');
    var exportSelect = document.getElementById('marseem-export-csv-select');
    var exportSelected = document.getElementById('marseem-export-csv-selected');

    if (!exportButton || !exportPanel || !exportSelect || !exportSelected) {
        return;
    }

    exportButton.addEventListener('click', function(){
        if (
            exportPanel.style.display === 'none' ||
            exportPanel.style.display === ''
        ) {
            exportPanel.style.display = 'flex';
        } else {
            exportPanel.style.display = 'none';
        }
    });

    exportSelected.addEventListener('click', function(){
        var url = exportSelect.value;

        if (!url) {
            return;
        }

        window.location.href = url;
    });

})();


(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var options = document.getElementById('marseem-column-options');
        var saveColumnsButton = document.getElementById('marseem-save-columns');
        var selectAllColumns = document.getElementById('marseem-select-all-columns');

        if (!options) {
            return;
        }

        var columnChecks = options.querySelectorAll('input[data-column]');

        var dashboardData = window.marseemAdminDashboard || {};
        var savedColumns = dashboardData.savedColumns || {};

        if (typeof savedColumns !== 'object' || Array.isArray(savedColumns)) {
            savedColumns = {};
        }

        function updateSelectAll() {
            if (!selectAllColumns) {
                return;
            }

            selectAllColumns.checked = Array.from(columnChecks).every(function (checkbox) {
                return checkbox.checked;
            });
        }

        function updateColumn(column, visible) {
            var cells = document.querySelectorAll(
                '#marseem-tracker-logs [data-column="' + column + '"]'
            );

            cells.forEach(function (cell) {
                cell.style.display = visible ? 'table-cell' : 'none';
            });
        }

        // Restore each user's saved column settings.
        columnChecks.forEach(function (checkbox) {
            var column = checkbox.getAttribute('data-column');

            if (Object.prototype.hasOwnProperty.call(savedColumns, column)) {
                checkbox.checked = parseInt(savedColumns[column], 10) === 1;
            }

            updateColumn(column, checkbox.checked);

            checkbox.addEventListener('change', function () {
                updateColumn(column, checkbox.checked);
                updateSelectAll();
            });
        });

        // Select or deselect all columns.
        if (selectAllColumns) {
            selectAllColumns.addEventListener('change', function () {
                columnChecks.forEach(function (checkbox) {
                    checkbox.checked = selectAllColumns.checked;
                    checkbox.dispatchEvent(new Event('change'));
                });

                updateSelectAll();
            });
        }

        updateSelectAll();

        // Save the selected columns.
        if (saveColumnsButton) {
            saveColumnsButton.addEventListener('click', function () {
                var columns = {};

                columnChecks.forEach(function (checkbox) {
                    var column = checkbox.getAttribute('data-column');
                    columns[column] = checkbox.checked ? 1 : 0;
                });

                var formData = new FormData();
                formData.append('action', 'marseem_save_columns');
                formData.append('columns', JSON.stringify(columns));
                formData.append('nonce', dashboardData.columnsNonce || '');

                saveColumnsButton.disabled = true;

                fetch(dashboardData.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                })
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    if (data && data.success) {
                        saveColumnsButton.textContent = 'Saved';
                        dashboardData.savedColumns = columns;

                        setTimeout(function () {
                            saveColumnsButton.textContent = 'Save Columns';
                        }, 1500);
                    } else {
                        alert('Could not save columns.');
                    }
                })
                .catch(function () {
                    alert('Could not save columns.');
                })
                .finally(function () {
                    saveColumnsButton.disabled = false;
                });
            });
        }
    });
})();


(function () {
    var toggle = document.getElementById('marseem-screen-options-toggle');
    var panel = document.getElementById('marseem-column-options');

    if (!toggle || !panel) {
        return;
    }

    toggle.addEventListener('click', function () {
        if (panel.style.display === 'none') {
            panel.style.display = 'flex';
        } else {
            panel.style.display = 'none';
        }
    });
})();
