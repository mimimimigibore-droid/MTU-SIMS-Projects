/**
 * MTU-SIMS dashboard (dashboard.html)
 *
 * One script for both the student portal and the staff/admin console. Every
 * screen is fed by the PHP API; there is no demo data in this file.
 */

'use strict';

/* =========================================================================
 * State and API
 * ====================================================================== */

const state = {
    user: null,
    csrf: null,
    notifications: [],
    notificationFilter: 'all',
    adminTab: 'stats',
    dormitories: [],
    loaded: {}
};

const API = {
    root: 'api/',
    csrf: null,

    async request(path, options = {}) {
        const opts = Object.assign({ method: 'GET', headers: {}, credentials: 'same-origin' }, options);

        if (opts.body && typeof opts.body !== 'string' && !(opts.body instanceof FormData)) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(opts.body);
        }

        const method = (opts.method || 'GET').toUpperCase();
        if (this.csrf && method !== 'GET' && method !== 'HEAD') {
            opts.headers['X-CSRF-Token'] = this.csrf;
        }

        const response = await fetch(this.root + path, opts);
        let payload = null;

        try {
            payload = await response.json();
        } catch (error) {
            payload = null;
        }

        if (!payload) {
            throw new Error('The server returned an unreadable response. Is PHP running?');
        }

        if (!response.ok || payload.success === false) {
            const failure = new Error(payload.message || 'Request failed.');
            failure.status = response.status;
            failure.errors = payload.errors || {};
            throw failure;
        }

        return payload;
    },

    get(path) {
        return this.request(path);
    },

    post(path, body) {
        return this.request(path, { method: 'POST', body });
    },

    patch(path, body) {
        return this.request(path, { method: 'PATCH', body });
    },

    del(path, body) {
        return this.request(path, { method: 'DELETE', body });
    }
};

/* =========================================================================
 * Helpers
 * ====================================================================== */

const $ = (selector, scope = document) => scope.querySelector(selector);
const $$ = (selector, scope = document) => Array.from(scope.querySelectorAll(selector));

function escapeHtml(value) {
    return String(value === null || value === undefined ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function showToast(message, type = 'info') {
    const container = $('#toast-container');
    if (!container) {
        return;
    }

    const icons = {
        success: 'fa-check-circle',
        error: 'fa-exclamation-circle',
        warning: 'fa-exclamation-triangle',
        info: 'fa-info-circle'
    };

    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    toast.innerHTML = `<i class="fas ${icons[type] || icons.info}"></i><span>${escapeHtml(message)}</span>`;
    container.appendChild(toast);
    setTimeout(() => toast.remove(), 5200);
}

function initials(name) {
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    return (parts[0] ? parts[0][0] : '') + (parts[1] ? parts[1][0] : '') || '--';
}

function formatDate(value) {
    if (!value) {
        return '—';
    }

    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
}

function formatDateTime(value) {
    if (!value) {
        return '—';
    }

    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

function timeAgo(value) {
    if (!value) {
        return '';
    }

    const date = new Date(String(value).replace(' ', 'T'));
    const seconds = Math.round((Date.now() - date.getTime()) / 1000);

    if (seconds < 60) {
        return 'just now';
    }

    const minutes = Math.round(seconds / 60);
    if (minutes < 60) {
        return `${minutes} min ago`;
    }

    const hours = Math.round(minutes / 60);
    if (hours < 24) {
        return `${hours} h ago`;
    }

    const days = Math.round(hours / 24);
    if (days < 7) {
        return `${days} d ago`;
    }

    return formatDate(value);
}

function money(value) {
    return Number(value || 0).toLocaleString('en-US') + ' MMK';
}

function statusBadge(status) {
    const map = {
        pending: 'pending',
        approved: 'active',
        confirmed: 'active',
        active: 'active',
        rejected: 'danger',
        cancelled: 'danger',
        completed: 'completed',
        returned: 'completed',
        dropped: 'danger',
        late: 'pending',
        submitted: 'active',
        graded: 'completed'
    };

    const label = String(status || 'unknown');
    return `<span class="status-badge ${map[label] || 'pending'}">${escapeHtml(label)}</span>`;
}

function setBusy(button, busy, label = 'Working…') {
    if (!button) {
        return;
    }

    if (busy) {
        button.dataset.label = button.innerHTML;
        button.disabled = true;
        button.innerHTML = `<i class="fas fa-spinner fa-spin"></i> ${escapeHtml(label)}`;
    } else {
        button.disabled = false;
        if (button.dataset.label) {
            button.innerHTML = button.dataset.label;
        }
    }
}

function emptyRow(columns, message) {
    return `<tr><td colspan="${columns}" class="empty-state">${escapeHtml(message)}</td></tr>`;
}

/* =========================================================================
 * Navigation chrome
 * ====================================================================== */

function showSection(id) {
    $$('.dashboard-section').forEach((section) => {
        section.classList.toggle('active', section.id === id);
    });

    $$('.sidebar-nav a').forEach((link) => {
        const parent = link.closest('li');
        const active = link.getAttribute('href') === `#${id}`;
        if (parent) {
            parent.classList.toggle('active', active);
        }
    });

    if (window.innerWidth <= 768) {
        $('#dashboardSidebar').classList.remove('open');
    }

    const loaders = {
        overview: loadOverview,
        profile: loadProfile,
        registrations: loadRegistrations,
        bookings: loadBookings,
        library: loadLibrary,
        notifications: loadNotifications,
        settings: loadPreferences,
        admin: loadAdminTab
    };

    if (loaders[id]) {
        loaders[id]();
    }

    window.location.hash = id;
}

function toggleSidebar() {
    const sidebar = $('#dashboardSidebar');
    if (sidebar) {
        sidebar.classList.toggle('open');
    }
}

function toggleUserMenu() {
    const menu = $('#userDropdown');
    const notifications = $('#notificationDropdown');

    if (notifications) {
        notifications.classList.add('hidden');
    }

    if (menu) {
        menu.classList.toggle('hidden');
    }
}

function toggleNotifications() {
    const menu = $('#notificationDropdown');
    const userMenu = $('#userDropdown');

    if (userMenu) {
        userMenu.classList.add('hidden');
    }

    if (menu) {
        menu.classList.toggle('hidden');
        if (!menu.classList.contains('hidden')) {
            loadNotifications();
        }
    }
}

document.addEventListener('click', (event) => {
    if (!event.target.closest('.user-menu') && !event.target.closest('#userDropdown')) {
        const menu = $('#userDropdown');
        if (menu) {
            menu.classList.add('hidden');
        }
    }

    if (!event.target.closest('.notification-btn') && !event.target.closest('#notificationDropdown')) {
        const dropdown = $('#notificationDropdown');
        if (dropdown) {
            dropdown.classList.add('hidden');
        }
    }
});

/* =========================================================================
 * Session
 * ====================================================================== */

async function boot() {
    try {
        const payload = await API.get('check_session.php');

        if (!payload.is_logged_in) {
            window.location.replace('index.html?login=1');
            return;
        }

        state.user = payload.user;
        API.csrf = payload.user.csrf_token;
    } catch (error) {
        showToast(error.message, 'error');
        return;
    }

    applyUser();
    await loadNotifications();

    const hash = window.location.hash.replace('#', '') || 'overview';
    showSection(document.getElementById(hash) ? hash : 'overview');
}

function applyUser() {
    const user = state.user;
    const position = user.role === 'admin' ? 'Administrator' : (user.role === 'staff' ? 'Staff' : 'Student');

    $('#dashboardUserName').textContent = user.full_name;
    $('#sidebarRole').textContent = position;
    $('#headerAvatar').textContent = initials(user.full_name);
    $('#dropdownAvatar').textContent = initials(user.full_name);
    $('#dropdownUserName').textContent = user.full_name;
    $('#dropdownUserEmail').textContent = user.email;
    $('#overviewGreeting').textContent = `Welcome back, ${user.first_name}`;

    const subtitle = $('#overviewSubtitle');
    if (subtitle) {
        subtitle.textContent = user.student_id
            ? `Student number ${user.student_id} · ${position}`
            : `Signed in as ${position}`;
    }

    const isStaff = user.role === 'admin' || user.role === 'staff';
    const isAdmin = user.role === 'admin';

    $$('.admin-only').forEach((element) => {
        element.hidden = !isStaff;
        element.classList.toggle('is-admin', isAdmin);
    });

    $$('.student-only').forEach((element) => {
        element.hidden = isStaff;
    });

    const usersTab = $('[data-tab="users"]');
    if (usersTab) {
        usersTab.hidden = !isAdmin;
    }

    if (isStaff) {
        ['registrations', 'bookings'].forEach((id) => {
            const navItem = $(`.sidebar-nav a[href="#${id}"]`);
            if (navItem && navItem.closest('li')) {
                navItem.closest('li').hidden = true;
            }
        });
    }
}

async function logout() {
    try {
        await API.post('logout.php', {});
    } catch (error) {
        // Even if the request fails the user expects to leave.
    }

    window.location.replace('index.html');
}

/* =========================================================================
 * Overview
 * ====================================================================== */

async function loadOverview() {
    if (!state.user) {
        return;
    }

    if (state.user.role === 'admin' || state.user.role === 'staff') {
        return loadStaffOverview();
    }

    try {
        const [registrations, bookings, loans] = await Promise.all([
            API.get('my_registrations.php'),
            API.get('my_bookings.php'),
            API.get('library.php?mine=1')
        ]);

        const regs = registrations.data || [];
        const bookRows = bookings.data || [];
        const loanRows = loans.data || [];

        $('#statRegistrations').textContent = regs.length;
        $('#statBookings').textContent = bookRows.filter((row) => row.status !== 'cancelled').length;
        $('#statNotifications').textContent = state.notifications.filter((item) => !item.is_read).length;
        $('#statLoans').textContent = loanRows.filter((row) => row.status === 'active').length;

        const regList = $('#overviewRegistrations');
        regList.innerHTML = regs.length
            ? regs.slice(0, 4).map((row) => `
                <div class="schedule-item">
                    <div class="time">${escapeHtml(row.semester ? `S${row.semester}` : '—')}</div>
                    <div class="details">
                        <h4>${escapeHtml(row.program_name)}</h4>
                        <p>${escapeHtml(row.department_code)} · ${escapeHtml(row.academic_year)} · ${statusBadge(row.status)}</p>
                    </div>
                </div>`).join('')
            : '<p class="empty-state">No registrations yet.</p>';

        renderOverviewNotifications();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function loadStaffOverview() {
    try {
        const payload = await API.get('admin/stats.php');
        const stats = payload.data;

        $('#statRegistrations').textContent = stats.registrations.total;
        $('#statBookings').textContent = stats.bookings.total;
        $('#statNotifications').textContent = `${stats.registrations.pending} pending`;
        $('#statLoans').textContent = `${stats.rooms.occupancy_rate}%`;

        const regList = $('#overviewRegistrations');
        regList.innerHTML = stats.recent_registrations.length
            ? stats.recent_registrations.map((row) => `
                <div class="schedule-item">
                    <div class="time">${escapeHtml(row.semester ? `S${row.semester}` : '—')}</div>
                    <div class="details">
                        <h4>${escapeHtml(row.first_name + ' ' + row.last_name)}</h4>
                        <p>${escapeHtml(row.program_name)} · ${statusBadge(row.status)}</p>
                    </div>
                </div>`).join('')
            : '<p class="empty-state">No registrations yet.</p>';

        renderOverviewNotifications();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

function renderOverviewNotifications() {
    const list = $('#overviewNotifications');
    if (!list) {
        return;
    }

    list.innerHTML = state.notifications.length
        ? state.notifications.slice(0, 4).map((item) => `
            <div class="announcement-item">
                <span class="date">${escapeHtml(timeAgo(item.created_at))}</span>
                <h4>${escapeHtml(item.title)}</h4>
                <p>${escapeHtml(item.message || '')}</p>
            </div>`).join('')
        : '<p class="empty-state">No notifications yet.</p>';
}

/* =========================================================================
 * Profile
 * ====================================================================== */

async function loadProfile() {
    try {
        const payload = await API.get('profile.php');
        const account = payload.data.account;
        const student = payload.data.student || {};

        $('#profileFullName').textContent = account.full_name;
        $('#profileAvatar').textContent = initials(account.full_name);
        $('#profileStudentId').textContent = account.student_id
            ? `Student ID: ${account.student_id}`
            : 'Staff account';
        $('#profileRole').textContent = account.role.charAt(0).toUpperCase() + account.role.slice(1);

        $('#firstName').value = account.first_name || '';
        $('#lastName').value = account.last_name || '';
        $('#profileEmail').value = account.email || '';
        $('#profilePhone').value = student.phone || '';
        $('#profileDob').value = student.date_of_birth || '';
        $('#profileGender').value = student.gender || '';
        $('#profileAddress').value = student.address || '';
        $('#profileEmergency').value = student.emergency_contact || '';

        const studentOnly = $('#profileDob').closest('.form-row');
        const addressGroup = $('#profileAddress').closest('.form-group');
        const emergencyGroup = $('#profileEmergency').closest('.form-group');
        [studentOnly, addressGroup, emergencyGroup].forEach((element) => {
            if (element) {
                element.classList.toggle('hidden', !account.student_record_id);
            }
        });
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function submitProfile(event) {
    event.preventDefault();

    const button = $('#profileSaveBtn');
    const payload = {
        first_name: $('#firstName').value.trim(),
        last_name: $('#lastName').value.trim(),
        phone: $('#profilePhone').value.trim()
    };

    if (state.user.student_id) {
        payload.date_of_birth = $('#profileDob').value || null;
        payload.gender = $('#profileGender').value || null;
        payload.address = $('#profileAddress').value.trim() || null;
        payload.emergency_contact = $('#profileEmergency').value.trim() || null;
    }

    setBusy(button, true, 'Saving…');

    try {
        const result = await API.patch('profile.php', payload);
        showToast(result.message || 'Profile updated.', 'success');

        if (payload.first_name && payload.last_name) {
            state.user.first_name = payload.first_name;
            state.user.last_name = payload.last_name;
            state.user.full_name = `${payload.first_name} ${payload.last_name}`;
            applyUser();
        }
    } catch (error) {
        showToast(error.message, 'error');
    } finally {
        setBusy(button, false);
    }
}

/* =========================================================================
 * Registrations and bookings (students)
 * ====================================================================== */

async function loadRegistrations() {
    if (state.user.role !== 'student') {
        return;
    }

    const table = $('#registrationsTable');

    try {
        const payload = await API.get('my_registrations.php');
        const rows = payload.data || [];

        table.innerHTML = rows.length
            ? rows.map((row) => `
                <tr>
                    <td>#${row.id}</td>
                    <td>${escapeHtml(row.program_name)}<br><small>${escapeHtml(row.program_code)}</small></td>
                    <td>${escapeHtml(row.level)}</td>
                    <td>${escapeHtml(row.academic_year)} · S${escapeHtml(row.semester)}</td>
                    <td>${formatDate(row.registration_date)}</td>
                    <td>${statusBadge(row.status)}${row.note ? `<br><small>${escapeHtml(row.note)}</small>` : ''}</td>
                </tr>`).join('')
            : emptyRow(6, 'You have not registered for a semester yet.');
    } catch (error) {
        table.innerHTML = emptyRow(6, error.message);
    }
}

async function loadBookings() {
    if (state.user.role !== 'student') {
        return;
    }

    try {
        const payload = await API.get('my_bookings.php');
        const rows = payload.data || [];
        const active = rows.find((row) => row.status === 'pending' || row.status === 'confirmed');

        const card = $('#currentBooking');
        if (active) {
            card.innerHTML = `
                <div class="booking-card">
                    <div class="booking-icon"><i class="fas fa-building"></i></div>
                    <div class="booking-details">
                        <h4>${escapeHtml(active.dormitory_name)} — Room ${escapeHtml(active.room_number)}</h4>
                        <p><strong>Type:</strong> ${escapeHtml(active.room_type || 'Shared')}</p>
                        <p><strong>Capacity:</strong> ${escapeHtml(active.capacity)} students</p>
                        <p><strong>Semester:</strong> ${escapeHtml(active.semester)}</p>
                        <p><strong>Reference:</strong> ${escapeHtml(active.booking_reference)}</p>
                        <p><strong>Status:</strong> ${statusBadge(active.status)}</p>
                    </div>
                    <div class="booking-actions">
                        <button class="btn-danger" onclick="cancelBooking(${active.id})">
                            <i class="fas fa-times"></i> Cancel booking
                        </button>
                    </div>
                </div>`;
        } else {
            card.innerHTML = '<p class="empty-state">You do not have an active room booking. Apply through the <a href="index.html#registration">registration form</a>.</p>';
        }

        const table = $('#bookingHistory');
        table.innerHTML = rows.length
            ? rows.map((row) => `
                <tr>
                    <td>${escapeHtml(row.booking_reference)}</td>
                    <td>${escapeHtml(row.dormitory_name)}</td>
                    <td>${escapeHtml(row.room_number)}</td>
                    <td>${escapeHtml(row.semester)}</td>
                    <td>${statusBadge(row.status)}</td>
                    <td>${row.status === 'pending' || row.status === 'confirmed'
                        ? `<button class="action-btn edit" onclick="cancelBooking(${row.id})" title="Cancel"><i class="fas fa-times"></i></button>`
                        : '—'}</td>
                </tr>`).join('')
            : emptyRow(6, 'No booking history.');
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function cancelBooking(id) {
    if (!confirm('Cancel this room booking? The bed is released immediately.')) {
        return;
    }

    try {
        const result = await API.post('my_bookings.php', { action: 'cancel', booking_id: id });
        showToast(result.message || 'Booking cancelled.', 'success');
        loadBookings();
        loadOverview();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

/* =========================================================================
 * Library
 * ====================================================================== */

let libraryLoaded = false;

async function loadLibrary() {
    if (!libraryLoaded) {
        libraryLoaded = true;
        await Promise.all([loadLoans(), loadCatalogue()]);
        return;
    }

    await loadLoans();
}

async function loadLoans() {
    const table = $('#loansTable');

    try {
        const payload = await API.get('library.php?mine=1');
        const rows = payload.data || [];

        table.innerHTML = rows.length
            ? rows.map((row) => `
                <tr>
                    <td>${escapeHtml(row.title)}<br><small>${escapeHtml(row.author || '')}</small></td>
                    <td>${formatDate(row.borrowed_at)}</td>
                    <td>${formatDate(row.due_at)}${Number(row.is_overdue) ? '<br><small class="text-danger">Overdue</small>' : ''}</td>
                    <td>${statusBadge(row.status)}</td>
                    <td>${row.status === 'active'
                        ? `<button class="action-btn edit" onclick="returnLoan(${row.id})" title="Return"><i class="fas fa-undo"></i></button>`
                        : '—'}</td>
                </tr>`).join('')
            : emptyRow(5, 'You have no loans.');
    } catch (error) {
        table.innerHTML = emptyRow(5, error.message);
    }
}

async function loadCatalogue() {
    const table = $('#catalogueTable');
    const term = $('#librarySearch') ? $('#librarySearch').value.trim() : '';

    try {
        const payload = await API.get(`library.php?q=${encodeURIComponent(term)}`);
        const rows = payload.data || [];

        table.innerHTML = rows.length
            ? rows.map((row) => `
                <tr>
                    <td>${escapeHtml(row.title)}</td>
                    <td>${escapeHtml(row.author || '—')}</td>
                    <td>${escapeHtml(row.category || '—')}</td>
                    <td>${escapeHtml(row.available_copies)} / ${escapeHtml(row.total_copies)}</td>
                    <td>${Number(row.available_copies) > 0
                        ? `<button class="action-btn view" onclick="borrowBook(${row.id})" title="Borrow"><i class="fas fa-book"></i></button>`
                        : '—'}</td>
                </tr>`).join('')
            : emptyRow(5, 'No books matched your search.');
    } catch (error) {
        table.innerHTML = emptyRow(5, error.message);
    }
}

async function borrowBook(bookId) {
    try {
        const result = await API.post('library.php', { action: 'borrow', book_id: bookId });
        showToast(result.message || 'Book borrowed.', 'success');
        await Promise.all([loadLoans(), loadCatalogue()]);
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function returnLoan(loanId) {
    try {
        const result = await API.post('library.php', { action: 'return', loan_id: loanId });
        showToast(result.message || 'Book returned.', 'success');
        await Promise.all([loadLoans(), loadCatalogue()]);
    } catch (error) {
        showToast(error.message, 'error');
    }
}

/* =========================================================================
 * Notifications
 * ====================================================================== */

async function loadNotifications() {
    try {
        const payload = await API.get('notifications.php');
        state.notifications = payload.data || [];
        updateNotificationBadges(payload.unread || 0);
        renderNotifications();
        renderNotificationDropdown();
        renderOverviewNotifications();
    } catch (error) {
        // Notification failures should never break the page.
    }
}

function updateNotificationBadges(count) {
    const badge = $('#notificationCount');
    const header = $('#headerNotificationBadge');

    if (badge) {
        badge.textContent = count;
        badge.style.display = count > 0 ? '' : 'none';
    }

    if (header) {
        header.textContent = count;
        header.style.display = count > 0 ? '' : 'none';
    }

    const stat = $('#statNotifications');
    if (stat && state.user && state.user.role === 'student') {
        stat.textContent = count;
    }
}

function notificationIcon(type) {
    const icons = {
        account: 'fa-user-check',
        registration: 'fa-clipboard-check',
        booking: 'fa-bed',
        library: 'fa-book',
        grade: 'fa-award'
    };

    return icons[type] || 'fa-bell';
}

function renderNotifications() {
    const list = $('#notificationList');
    if (!list) {
        return;
    }

    const rows = state.notificationFilter === 'unread'
        ? state.notifications.filter((item) => !item.is_read)
        : state.notifications;

    list.innerHTML = rows.length
        ? rows.map((item) => `
            <div class="notification-item ${item.is_read ? '' : 'unread'}" data-id="${item.id}">
                <div class="notification-icon"><i class="fas ${notificationIcon(item.type)}"></i></div>
                <div class="notification-content">
                    <h4 class="notification-title">${escapeHtml(item.title)}</h4>
                    <p class="notification-text">${escapeHtml(item.message || '')}</p>
                    <span class="notification-time">${escapeHtml(timeAgo(item.created_at))}</span>
                </div>
                ${item.is_read ? '' : `<button class="mark-read-btn" onclick="markNotificationRead(${item.id})" title="Mark read"><i class="fas fa-check"></i></button>`}
            </div>`).join('')
        : '<p class="empty-state">Nothing to show.</p>';
}

function renderNotificationDropdown() {
    const list = $('#notificationDropdownList');
    if (!list) {
        return;
    }

    list.innerHTML = state.notifications.length
        ? state.notifications.slice(0, 6).map((item) => `
            <div class="notification-item ${item.is_read ? '' : 'unread'}">
                <div class="notification-icon"><i class="fas ${notificationIcon(item.type)}"></i></div>
                <div class="notification-content">
                    <h4 class="notification-title">${escapeHtml(item.title)}</h4>
                    <p class="notification-text">${escapeHtml(item.message || '')}</p>
                    <span class="notification-time">${escapeHtml(timeAgo(item.created_at))}</span>
                </div>
            </div>`).join('')
        : '<p class="empty-state">You are all caught up.</p>';
}

function filterNotifications(filter) {
    state.notificationFilter = filter;

    $$('.notification-filters .filter-btn').forEach((button) => {
        button.classList.toggle('active', button.dataset.filter === filter);
    });

    renderNotifications();
}

async function markNotificationRead(id) {
    try {
        const payload = await API.post('notifications.php', { id });
        const item = state.notifications.find((row) => Number(row.id) === Number(id));
        if (item) {
            item.is_read = 1;
        }
        updateNotificationBadges(payload.data.unread);
        renderNotifications();
        renderNotificationDropdown();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function markAllNotificationsRead() {
    try {
        const payload = await API.post('notifications.php', { all: true });
        state.notifications.forEach((item) => {
            item.is_read = 1;
        });
        updateNotificationBadges(payload.data.unread);
        renderNotifications();
        renderNotificationDropdown();
        showToast('All notifications marked as read.', 'success');
    } catch (error) {
        showToast(error.message, 'error');
    }
}

/* =========================================================================
 * Settings
 * ====================================================================== */

function loadPreferences() {
    const prefs = {
        email_notifications: localStorage.getItem('mtu.pref.email') === '1',
        deadline_reminders: localStorage.getItem('mtu.pref.reminders') === '1',
        compact_tables: localStorage.getItem('mtu.pref.compact') === '1'
    };

    $('#prefEmail').checked = prefs.email_notifications;
    $('#prefReminders').checked = prefs.deadline_reminders;
    $('#prefCompact').checked = prefs.compact_tables;

    document.body.classList.toggle('compact-tables', prefs.compact_tables);
}

function savePreference(key, value) {
    const map = {
        email_notifications: 'mtu.pref.email',
        deadline_reminders: 'mtu.pref.reminders',
        compact_tables: 'mtu.pref.compact'
    };

    if (map[key]) {
        localStorage.setItem(map[key], value ? '1' : '0');
    }

    if (key === 'compact_tables') {
        document.body.classList.toggle('compact-tables', value);
    }

    showToast('Preferences saved.', 'success');
}

async function submitPassword(event) {
    event.preventDefault();

    const button = $('#passwordSaveBtn');
    const current = $('#currentPassword').value;
    const next = $('#newPassword').value;
    const confirm = $('#confirmPassword').value;

    if (next !== confirm) {
        showToast('The new passwords do not match.', 'warning');
        return;
    }

    setBusy(button, true, 'Updating…');

    try {
        const result = await API.post('change_password.php', {
            current_password: current,
            new_password: next,
            confirm_password: confirm
        });

        showToast(result.message || 'Password updated.', 'success');
        $('#passwordForm').reset();
    } catch (error) {
        showToast(error.message, 'error');
    } finally {
        setBusy(button, false);
    }
}

/* =========================================================================
 * Admin console
 * ====================================================================== */

function showAdminTab(tab) {
    state.adminTab = tab;

    $$('#adminTabs .filter-btn').forEach((button) => {
        button.classList.toggle('active', button.dataset.tab === tab);
    });

    $$('.admin-panel').forEach((panel) => {
        panel.classList.toggle('active', panel.id === `admin-${tab}`);
    });

    loadAdminTab();
}

function loadAdminTab() {
    const loaders = {
        stats: loadAdminStats,
        students: loadAdminStudents,
        registrations: loadAdminRegistrations,
        bookings: loadAdminBookings,
        rooms: loadAdminRooms,
        dormitories: loadAdminDormitories,
        users: loadAdminUsers
    };

    const loader = loaders[state.adminTab];
    if (loader) {
        loader();
    }
}

function searchTerm() {
    const input = $('#globalSearch');
    return input ? input.value.trim() : '';
}

async function loadAdminStats() {
    try {
        const payload = await API.get('admin/stats.php');
        const stats = payload.data;

        const cards = [
            { icon: 'fa-user-graduate', colour: 'blue', value: stats.students.total, label: 'Students' },
            { icon: 'fa-clipboard-list', colour: 'orange', value: stats.registrations.pending, label: 'Pending registrations' },
            { icon: 'fa-bed', colour: 'green', value: `${stats.rooms.occupancy_rate}%`, label: 'Bed occupancy' },
            { icon: 'fa-building', colour: 'purple', value: stats.bookings.confirmed, label: 'Confirmed bookings' }
        ];

        $('#adminStatsGrid').innerHTML = cards.map((card) => `
            <div class="stat-card dashboard-stat">
                <div class="stat-icon ${card.colour}"><i class="fas ${card.icon}"></i></div>
                <div class="stat-info">
                    <h3>${escapeHtml(card.value)}</h3>
                    <p>${escapeHtml(card.label)}</p>
                </div>
            </div>`).join('');

        $('#adminRecentRegistrations').innerHTML = stats.recent_registrations.length
            ? stats.recent_registrations.map((row) => `
                <tr>
                    <td>${escapeHtml(row.first_name + ' ' + row.last_name)}<br><small>${escapeHtml(row.student_number)}</small></td>
                    <td>${escapeHtml(row.program_name)}</td>
                    <td>${escapeHtml(row.academic_year)} · S${escapeHtml(row.semester)}</td>
                    <td>${statusBadge(row.status)}</td>
                </tr>`).join('')
            : emptyRow(4, 'No registrations yet.');

        $('#adminRecentBookings').innerHTML = stats.recent_bookings.length
            ? stats.recent_bookings.map((row) => `
                <tr>
                    <td>${escapeHtml(row.first_name + ' ' + row.last_name)}</td>
                    <td>${escapeHtml(row.dormitory_name)} · ${escapeHtml(row.room_number)}</td>
                    <td>${statusBadge(row.status)}</td>
                </tr>`).join('')
            : emptyRow(3, 'No bookings yet.');
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function loadAdminStudents() {
    const table = $('#adminStudentsTable');
    const status = $('#studentStatusFilter') ? $('#studentStatusFilter').value : '';
    const term = searchTerm();

    table.innerHTML = emptyRow(7, 'Loading…');

    try {
        const payload = await API.get(`admin/students.php?q=${encodeURIComponent(term)}&status=${encodeURIComponent(status)}`);

        table.innerHTML = payload.data.length
            ? payload.data.map((row) => `
                <tr>
                    <td>${escapeHtml(row.first_name + ' ' + row.last_name)}<br><small>${escapeHtml(row.email)}</small></td>
                    <td>${escapeHtml(row.student_number || '—')}</td>
                    <td>${escapeHtml(row.phone || '—')}</td>
                    <td>${escapeHtml(row.registration_count)}</td>
                    <td>${escapeHtml(row.active_bookings)}</td>
                    <td>${statusBadge(row.status)}</td>
                    <td>
                        <button class="action-btn edit" title="Approve" onclick="setStudentStatus(${row.id}, 'approved')"><i class="fas fa-check"></i></button>
                        <button class="action-btn view" title="Reject" onclick="setStudentStatus(${row.id}, 'rejected')"><i class="fas fa-times"></i></button>
                    </td>
                </tr>`).join('')
            : emptyRow(7, 'No students matched the filter.');
    } catch (error) {
        table.innerHTML = emptyRow(7, error.message);
    }
}

async function setStudentStatus(id, status) {
    try {
        const result = await API.patch('admin/students.php', { id, status });
        showToast(result.message || 'Student updated.', 'success');
        loadAdminStudents();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function loadAdminRegistrations() {
    const table = $('#adminRegistrationsTable');
    const status = $('#registrationStatusFilter') ? $('#registrationStatusFilter').value : '';
    const term = searchTerm();

    table.innerHTML = emptyRow(7, 'Loading…');

    try {
        const payload = await API.get(`admin/registrations.php?q=${encodeURIComponent(term)}&status=${encodeURIComponent(status)}`);

        table.innerHTML = payload.data.length
            ? payload.data.map((row) => `
                <tr>
                    <td>${escapeHtml(row.first_name + ' ' + row.last_name)}<br><small>${escapeHtml(row.student_number)}</small></td>
                    <td>${escapeHtml(row.program_name)}</td>
                    <td>${escapeHtml(row.department_code)}</td>
                    <td>${escapeHtml(row.level)}</td>
                    <td>${escapeHtml(row.academic_year)} · S${escapeHtml(row.semester)}</td>
                    <td>${statusBadge(row.status)}</td>
                    <td>
                        <button class="action-btn edit" title="Approve" onclick="setRegistrationStatus(${row.id}, 'approved')"><i class="fas fa-check"></i></button>
                        <button class="action-btn view" title="Reject" onclick="setRegistrationStatus(${row.id}, 'rejected')"><i class="fas fa-times"></i></button>
                    </td>
                </tr>`).join('')
            : emptyRow(7, 'No registrations matched the filter.');
    } catch (error) {
        table.innerHTML = emptyRow(7, error.message);
    }
}

async function setRegistrationStatus(id, status) {
    try {
        const result = await API.patch('admin/registrations.php', { id, status });
        showToast(result.message || 'Registration updated.', 'success');
        loadAdminRegistrations();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function loadAdminBookings() {
    const table = $('#adminBookingsTable');
    const status = $('#bookingStatusFilter') ? $('#bookingStatusFilter').value : '';
    const term = searchTerm();

    table.innerHTML = emptyRow(7, 'Loading…');

    try {
        const payload = await API.get(`admin/bookings.php?q=${encodeURIComponent(term)}&status=${encodeURIComponent(status)}`);

        table.innerHTML = payload.data.length
            ? payload.data.map((row) => `
                <tr>
                    <td>${escapeHtml(row.booking_reference)}</td>
                    <td>${escapeHtml(row.first_name + ' ' + row.last_name)}<br><small>${escapeHtml(row.student_number)}</small></td>
                    <td>${escapeHtml(row.dormitory_name)}</td>
                    <td>${escapeHtml(row.room_number)}</td>
                    <td>${escapeHtml(row.semester)}</td>
                    <td>${statusBadge(row.status)}</td>
                    <td>
                        <button class="action-btn edit" title="Confirm" onclick="setBookingStatus(${row.id}, 'confirmed')"><i class="fas fa-check"></i></button>
                        <button class="action-btn view" title="Cancel" onclick="setBookingStatus(${row.id}, 'cancelled')"><i class="fas fa-times"></i></button>
                    </td>
                </tr>`).join('')
            : emptyRow(7, 'No bookings matched the filter.');
    } catch (error) {
        table.innerHTML = emptyRow(7, error.message);
    }
}

async function setBookingStatus(id, status) {
    try {
        const result = await API.patch('admin/bookings.php', { id, status });
        showToast(result.message || 'Booking updated.', 'success');
        loadAdminBookings();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function loadAdminRooms() {
    const table = $('#adminRoomsTable');
    const filter = $('#roomDormFilter');

    try {
        if (!state.dormitories.length) {
            const dormitories = await API.get('admin/dormitories.php');
            state.dormitories = dormitories.data || [];

            if (filter) {
                filter.innerHTML = '<option value="">All dormitories</option>' + state.dormitories.map((dorm) =>
                    `<option value="${dorm.id}">${escapeHtml(dorm.name)}</option>`
                ).join('');
            }
        }

        const dormitoryId = filter ? filter.value : '';
        const payload = await API.get(`admin/rooms.php?dormitory_id=${encodeURIComponent(dormitoryId)}&q=${encodeURIComponent(searchTerm())}`);

        table.innerHTML = payload.data.length
            ? payload.data.map((row) => `
                <tr>
                    <td>${escapeHtml(row.dormitory_name)}</td>
                    <td>${escapeHtml(row.room_number)}</td>
                    <td>${escapeHtml(row.room_type || '—')}</td>
                    <td>${escapeHtml(row.current_occupancy)} / ${escapeHtml(row.capacity)}</td>
                    <td>${Number(row.is_available) ? '<span class="status-badge active">Open</span>' : '<span class="status-badge danger">Closed</span>'}</td>
                    <td>
                        <button class="action-btn edit" title="Toggle availability" onclick="toggleRoom(${row.id}, ${Number(row.is_available) ? 'false' : 'true'})">
                            <i class="fas ${Number(row.is_available) ? 'fa-lock' : 'fa-unlock'}"></i>
                        </button>
                        <button class="action-btn view" title="Delete" onclick="deleteRoom(${row.id})"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>`).join('')
            : emptyRow(6, 'No rooms found.');
    } catch (error) {
        table.innerHTML = emptyRow(6, error.message);
    }
}

async function toggleRoom(id, available) {
    try {
        const result = await API.patch('admin/rooms.php', { id, is_available: available });
        showToast(result.message || 'Room updated.', 'success');
        loadAdminRooms();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function deleteRoom(id) {
    if (!confirm('Delete this room? This cannot be undone.')) {
        return;
    }

    try {
        const result = await API.del('admin/rooms.php', { id });
        showToast(result.message || 'Room deleted.', 'success');
        loadAdminRooms();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

async function loadAdminDormitories() {
    const table = $('#adminDormitoriesTable');

    try {
        const payload = await API.get('admin/dormitories.php');
        const rows = payload.data || [];
        state.dormitories = rows;

        table.innerHTML = rows.length
            ? rows.map((row) => `
                <tr>
                    <td>${escapeHtml(row.name)}<br><small>${escapeHtml(row.code)}</small></td>
                    <td>${escapeHtml(row.type)}</td>
                    <td>${escapeHtml(row.room_count)}</td>
                    <td>${escapeHtml(row.bed_count)}</td>
                    <td>${escapeHtml(row.occupied_beds)} / ${escapeHtml(row.bed_count)}</td>
                    <td>${money(row.semester_rate)}</td>
                </tr>`).join('')
            : emptyRow(6, 'No dormitories configured.');
    } catch (error) {
        table.innerHTML = emptyRow(6, error.message);
    }
}

async function loadAdminUsers() {
    const table = $('#adminUsersTable');
    const role = $('#userRoleFilter') ? $('#userRoleFilter').value : '';

    try {
        const payload = await API.get(`admin/users.php?role=${encodeURIComponent(role)}&q=${encodeURIComponent(searchTerm())}`);

        table.innerHTML = payload.data.length
            ? payload.data.map((row) => `
                <tr>
                    <td>${escapeHtml(row.first_name + ' ' + row.last_name)}</td>
                    <td>${escapeHtml(row.email)}</td>
                    <td>${statusBadge(row.role)}</td>
                    <td>${formatDateTime(row.last_login)}</td>
                    <td>${Number(row.is_active) ? '<span class="status-badge active">Active</span>' : '<span class="status-badge danger">Disabled</span>'}</td>
                    <td>
                        <button class="action-btn edit" title="${Number(row.is_active) ? 'Disable' : 'Enable'}"
                            onclick="toggleUser(${row.id}, ${Number(row.is_active) ? 'false' : 'true'})">
                            <i class="fas ${Number(row.is_active) ? 'fa-user-slash' : 'fa-user-check'}"></i>
                        </button>
                    </td>
                </tr>`).join('')
            : emptyRow(6, 'No accounts matched the filter.');
    } catch (error) {
        table.innerHTML = emptyRow(6, error.message);
    }
}

async function toggleUser(id, active) {
    try {
        const result = await API.patch('admin/users.php', { id, is_active: active });
        showToast(result.message || 'Account updated.', 'success');
        loadAdminUsers();
    } catch (error) {
        showToast(error.message, 'error');
    }
}

/* =========================================================================
 * Wiring
 * ====================================================================== */

document.addEventListener('DOMContentLoaded', () => {
    const profileForm = $('#profileForm');
    if (profileForm) {
        profileForm.addEventListener('submit', submitProfile);
    }

    const passwordForm = $('#passwordForm');
    if (passwordForm) {
        passwordForm.addEventListener('submit', submitPassword);
    }

    const search = $('#globalSearch');
    if (search) {
        let timer = null;
        search.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => {
                const section = $('.dashboard-section.active');
                if (!section) {
                    return;
                }

                if (section.id === 'admin') {
                    loadAdminTab();
                } else if (section.id === 'library') {
                    loadCatalogue();
                }
            }, 350);
        });
    }

    const librarySearch = $('#librarySearch');
    if (librarySearch) {
        librarySearch.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                loadCatalogue();
            }
        });
    }

    boot();
});
