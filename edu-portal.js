/**
 * EduConnect student portal controller.
 *
 * Every view on edu-portal.html is hydrated from api/portal/*; there is no
 * demo data in this file. Open the page, sign in with an EduConnect account
 * and each section loads its own slice of the database.
 */
(() => {
    'use strict';

    const API_ROOT = 'api/portal/';
    const DAY_MS = 86400000;
    const THEMES = ['blue', 'pink', 'orange', 'green'];
    const THEME_ICONS = {
        blue: 'fa-laptop-code',
        pink: 'fa-square-root-alt',
        orange: 'fa-pen-nib',
        green: 'fa-dna',
    };
    const ROLE_LABELS = {
        student: 'Student',
        instructor: 'Instructor',
        admin: 'Administrator',
    };

    const state = {
        user: null,
        csrf: null,
        courses: [],
        assignments: [],
        assignmentStatus: 'all',
        assignmentCourse: 0,
        scheduleOffset: 0,
        messageBox: 'inbox',
        messages: [],
        threadWith: null,
        notifications: [],
        groups: [],
        catalogueOpen: false,
    };

    /* ------------------------------------------------------------------ DOM */

    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    }[character]));

    /* ------------------------------------------------------------- helpers */

    function isStaff() {
        return state.user !== null && (state.user.role === 'admin' || state.user.role === 'instructor');
    }

    function isReadFlag(value) {
        return value === true || Number(value) === 1;
    }

    function initials(user) {
        const first = (user.first_name || '').trim();
        const last = (user.last_name || '').trim();
        if (first === '' && last === '') {
            return '--';
        }
        return ((first.charAt(0) || '') + (last.charAt(0) || '')).toUpperCase();
    }

    function parseDate(value) {
        if (!value) {
            return null;
        }
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? null : date;
    }

    function formatDate(value) {
        const date = parseDate(value);
        return date === null ? '—' : date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
    }

    function formatDateTime(value) {
        const date = parseDate(value);
        if (date === null) {
            return '—';
        }
        return date.toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    }

    function formatTime(value) {
        const date = parseDate(value);
        if (date === null) {
            return String(value || '').slice(11, 16);
        }
        return date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
    }

    function timeAgo(value) {
        const date = parseDate(value);
        if (date === null) {
            return '';
        }
        const diff = Date.now() - date.getTime();
        if (diff < 60000) {
            return 'just now';
        }
        if (diff < 3600000) {
            return `${Math.floor(diff / 60000)}m ago`;
        }
        if (diff < DAY_MS) {
            return `${Math.floor(diff / 3600000)}h ago`;
        }
        return `${Math.floor(diff / DAY_MS)}d ago`;
    }

    function relativeDue(value) {
        const date = parseDate(value);
        if (date === null) {
            return 'No due date';
        }
        const diff = date.getTime() - Date.now();
        if (diff < 0) {
            return 'Overdue';
        }
        const hours = Math.ceil(diff / 3600000);
        return hours <= 24 ? `Due in ${hours}h` : `Due in ${Math.ceil(hours / 24)}d`;
    }

    function toIsoDate(date) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }

    function themeClass(theme) {
        return THEMES.includes(theme) ? theme : 'blue';
    }

    function themeIcon(theme) {
        return THEME_ICONS[theme] || THEME_ICONS.blue;
    }

    function clampProgress(value) {
        const number = Number(value) || 0;
        return Math.min(100, Math.max(0, Math.round(number)));
    }

    function assignmentIcon(type) {
        const icons = {
            homework: 'fa-file-alt',
            quiz: 'fa-question-circle',
            project: 'fa-file-code',
            exam: 'fa-clipboard-check',
            essay: 'fa-pen-fancy',
        };
        return icons[type] || 'fa-file-alt';
    }

    function statusBadge(status) {
        const key = String(status || '').toLowerCase();
        const tones = {
            active: 'info',
            completed: 'success',
            dropped: 'muted',
            submitted: 'info',
            late: 'warning',
            graded: 'success',
            pending: 'warning',
            approved: 'success',
            confirmed: 'success',
            rejected: 'danger',
            cancelled: 'muted',
        };
        return `<span class="badge ${tones[key] || 'muted'}">${escapeHtml(status || 'unknown')}</span>`;
    }

    function statPill(label, value) {
        return `<div class="stat-pill"><span>${escapeHtml(label)}</span><strong>${escapeHtml(value)}</strong></div>`;
    }

    function showToast(message, type = 'info') {
        const stack = $('#toastStack');
        if (!stack) {
            return;
        }
        const toast = document.createElement('div');
        toast.className = `toast ${type}`;
        toast.textContent = message;
        stack.appendChild(toast);
        window.setTimeout(() => toast.remove(), 5200);
    }

    function setBusy(button, busy) {
        if (!button) {
            return;
        }
        if (busy) {
            button.dataset.label = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Working…';
        } else {
            button.disabled = false;
            if (button.dataset.label) {
                button.innerHTML = button.dataset.label;
            }
        }
    }

    /* ------------------------------------------------------------------ API */

    async function api(path, options = {}) {
        const request = {
            method: options.method || 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        };

        if (options.body !== undefined) {
            request.headers['Content-Type'] = 'application/json';
            request.body = JSON.stringify(options.body);
        }

        if (state.csrf) {
            request.headers['X-CSRF-Token'] = state.csrf;
        }

        let response;
        try {
            response = await fetch(API_ROOT + path, request);
        } catch (error) {
            throw new Error('Cannot reach the server. Check that Apache and MySQL are running.');
        }

        let payload = null;
        try {
            payload = await response.json();
        } catch (error) {
            payload = null;
        }

        if (response.status === 401 && state.user !== null) {
            state.user = null;
            showGate('Your session expired. Sign in again.');
        }

        if (!response.ok || !payload || payload.success === false) {
            const failure = new Error((payload && payload.message) || `Request failed (HTTP ${response.status}).`);
            failure.status = response.status;
            failure.errors = (payload && payload.errors) || null;
            throw failure;
        }

        return payload;
    }

    /* --------------------------------------------------------------- chrome */

    function updateDateDisplay() {
        const now = new Date();
        $('#currentDay').textContent = String(now.getDate()).padStart(2, '0');
        $('#currentMonthYear').textContent = now.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
    }

    function closeDropdowns() {
        $$('.dropdown.open').forEach((dropdown) => dropdown.classList.remove('open'));
        $('#notifBell').setAttribute('aria-expanded', 'false');
        $('#userAvatar').setAttribute('aria-expanded', 'false');
    }

    function gotoSection(selector) {
        const target = document.querySelector(selector);
        if (!target) {
            return;
        }
        closeDropdowns();
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function highlightNav() {
        const sections = $$('#dashboard, .portal-section').filter((section) => section.id !== '');
        let current = sections.length > 0 ? sections[0].id : '';
        const offset = window.scrollY + 130;

        sections.forEach((section) => {
            if (section.offsetTop <= offset) {
                current = section.id;
            }
        });

        $$('.portal-nav a').forEach((link) => {
            link.classList.toggle('active', link.getAttribute('href') === `#${current}`);
        });
    }

    function syncMessageTabs() {
        $$('#messageTabs .tab').forEach((tab) => {
            tab.classList.toggle('active', tab.dataset.box === state.messageBox);
        });
    }

    function syncAssignmentTabs() {
        $$('#assignmentTabs .tab').forEach((tab) => {
            tab.classList.toggle('active', tab.dataset.status === state.assignmentStatus);
        });
    }

    /* ---------------------------------------------------------------- modal */

    function openModal(title, body) {
        $('#modalTitle').textContent = title;
        $('#modalBody').innerHTML = body;
        $('#portalModal').hidden = false;
        document.body.classList.add('gate-open');
    }

    function closeModal() {
        $('#portalModal').hidden = true;
        $('#modalBody').innerHTML = '';
        if ($('#loginGate').hidden) {
            document.body.classList.remove('gate-open');
        }
    }

    /* ------------------------------------------------------------ auth flow */

    function showGate(message) {
        const gate = $('#loginGate');
        gate.hidden = false;
        document.body.classList.add('gate-open');

        if (message) {
            const alertBox = $('#portalLoginAlert');
            alertBox.textContent = message;
            alertBox.hidden = false;
        }
    }

    async function submitLogin(event) {
        event.preventDefault();

        const form = event.currentTarget;
        const button = $('#portalLoginBtn');
        const alertBox = $('#portalLoginAlert');

        alertBox.hidden = true;
        setBusy(button, true);

        try {
            const payload = await api('login.php', {
                method: 'POST',
                body: {
                    email: form.email.value.trim(),
                    password: form.password.value,
                },
            });

            state.user = payload.data.user;
            state.csrf = payload.data.user.csrf_token;
            await enterPortal();
            showToast(payload.message || 'Signed in.', 'success');
        } catch (error) {
            alertBox.textContent = error.message;
            alertBox.hidden = false;
        } finally {
            setBusy(button, false);
        }
    }

    async function logout() {
        try {
            await api('logout.php', { method: 'POST' });
        } catch (error) {
            // The session may already be gone; a reload is all that matters.
        }
        window.location.href = 'edu-portal.html';
    }

    function applyUser() {
        const user = state.user;
        if (!user) {
            return;
        }

        const fullName = user.full_name || `${user.first_name || ''} ${user.last_name || ''}`.trim();
        const badge = initials(user);

        $('#welcomeName').textContent = user.first_name || fullName || 'there';
        $('#accountName').textContent = fullName || 'EduConnect user';
        $('#accountMeta').textContent = `${ROLE_LABELS[user.role] || user.role}${user.department ? ` • ${user.department}` : ''}`;
        $('#userAvatar').textContent = badge;
        $('#accountAvatar').textContent = badge;

        $('#newAssignmentBtn').hidden = !isStaff();
        $('#addEventBtn').hidden = !isStaff();
        $('#catalogueToggle').hidden = isStaff();
    }

    async function enterPortal() {
        $('#loginGate').hidden = true;
        document.body.classList.remove('gate-open');
        applyUser();

        const results = await Promise.allSettled([
            loadOverview(),
            loadCourses(),
            loadAssignments(),
            loadSchedule(),
            loadGrades(),
            loadMessages(),
        ]);

        results.forEach((result) => {
            if (result.status === 'rejected') {
                console.warn('Portal section failed to load:', result.reason);
            }
        });
    }

    async function boot() {
        updateDateDisplay();
        wireChrome();

        try {
            const session = await fetch(`${API_ROOT}check_session.php`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            }).then((response) => response.json());

            if (!session || !session.is_logged_in) {
                showGate();
                return;
            }

            state.user = session.user;
            state.csrf = session.user.csrf_token;
            await enterPortal();
        } catch (error) {
            showGate('Cannot reach the server. Start Apache and MySQL in XAMPP, then reload.');
        }
    }

    /* ------------------------------------------------------------ dashboard */

    async function loadOverview() {
        const payload = await api('overview.php');
        const data = payload.data;
        const stats = data.stats;

        state.user = data.user;
        state.csrf = data.user.csrf_token;
        applyUser();

        $('#statCourses').textContent = stats.courses;
        $('#statPending').textContent = stats.pending_assignments;
        $('#statAverage').textContent = stats.average_grade !== null ? `${stats.average_grade}%` : '—';
        $('#statGpa').textContent = stats.gpa !== null ? Number(stats.gpa).toFixed(2) : '—';
        $('#welcomeSummary').textContent = welcomeSummary(stats);

        renderOverviewCourses(data.courses);
        renderUpcoming(data.upcoming);
        renderToday(data.today);
        renderNotifications(data.notifications);
    }

    function welcomeSummary(stats) {
        const bits = [];

        if (stats.pending_assignments > 0) {
            bits.push(`${stats.pending_assignments} assignment${stats.pending_assignments === 1 ? '' : 's'} waiting`);
        }
        if (stats.unread_notifications > 0) {
            bits.push(`${stats.unread_notifications} unread notification${stats.unread_notifications === 1 ? '' : 's'}`);
        }
        if (stats.unread_messages > 0) {
            bits.push(`${stats.unread_messages} new message${stats.unread_messages === 1 ? '' : 's'}`);
        }

        return bits.length === 0 ? 'You are all caught up. Have a productive day.' : `You have ${bits.join(' and ')}.`;
    }

    function renderOverviewCourses(courses) {
        const list = $('#courseList');

        if (!courses || courses.length === 0) {
            list.innerHTML = '<p class="empty-state">No active courses yet.</p>';
            return;
        }

        list.innerHTML = courses.map((course) => {
            const progress = clampProgress(course.progress_percent);
            return `
                <div class="course-item" data-course="${course.id}">
                    <div class="course-thumb ${themeClass(course.color_theme)}">
                        <i class="fas ${themeIcon(course.color_theme)}"></i>
                    </div>
                    <div class="course-details">
                        <h4>${escapeHtml(course.course_name)}</h4>
                        <p>${escapeHtml(course.instructor_name || 'Instructor TBA')} • ${escapeHtml(course.schedule_days || 'Schedule TBA')}</p>
                    </div>
                    <div class="course-meta">
                        <div class="progress-ring">
                            <svg width="50" height="50">
                                <circle class="bg" cx="25" cy="25" r="20"></circle>
                                <circle class="progress" cx="25" cy="25" r="20"
                                    stroke-dasharray="125.6" stroke-dashoffset="${(125.6 * (1 - progress / 100)).toFixed(1)}"></circle>
                            </svg>
                            <div class="progress-text">${progress}%</div>
                        </div>
                    </div>
                </div>`;
        }).join('');
    }

    function renderUpcoming(upcoming) {
        const list = $('#upcomingList');

        if (!upcoming || upcoming.length === 0) {
            list.innerHTML = '<p class="empty-state">Nothing due right now.</p>';
            return;
        }

        list.innerHTML = upcoming.map((item) => {
            const submitted = item.submission_status !== null && item.submission_status !== undefined;
            const overdue = !submitted && parseDate(item.due_date) !== null && parseDate(item.due_date).getTime() < Date.now();
            const tone = overdue ? 'urgent' : (submitted ? '' : 'pending');

            return `
                <div class="assignment-item ${tone}">
                    <div class="assignment-icon"><i class="fas ${assignmentIcon(item.type)}"></i></div>
                    <div class="assignment-info">
                        <h4>${escapeHtml(item.title)}</h4>
                        <p>${escapeHtml(item.course_code)} • ${escapeHtml(item.type || 'homework')}</p>
                    </div>
                    <span class="due-date">${submitted ? 'Submitted' : escapeHtml(relativeDue(item.due_date))}</span>
                </div>`;
        }).join('');
    }

    function renderToday(events) {
        const list = $('#todaySchedule');

        if (!events || events.length === 0) {
            list.innerHTML = '<p class="empty-state">No classes scheduled today.</p>';
            return;
        }

        list.innerHTML = events.map((event) => {
            const end = formatTime(event.end_time);
            return `
                <div class="schedule-item">
                    <div class="time-slot">
                        <div class="start">${formatTime(event.start_time)}</div>
                        <div class="duration">${end !== '' ? `until ${end}` : escapeHtml(event.event_type || '')}</div>
                    </div>
                    <div class="event-details">
                        <h4>${escapeHtml(event.title)}</h4>
                        <p>${escapeHtml([event.room, event.course_code || event.event_type].filter(Boolean).join(' • '))}</p>
                    </div>
                </div>`;
        }).join('');
    }

    /* -------------------------------------------------------- notifications */

    function renderNotifications(notifications) {
        state.notifications = Array.isArray(notifications) ? notifications : [];

        const list = $('#notifList');
        const unread = state.notifications.filter((item) => !isReadFlag(item.is_read)).length;
        const badge = $('#notifBadge');

        badge.textContent = unread;
        badge.hidden = unread === 0;

        if (state.notifications.length === 0) {
            list.innerHTML = '<p class="empty-state">No notifications yet.</p>';
            return;
        }

        list.innerHTML = state.notifications.map((item) => `
            <button type="button" class="dropdown-item ${isReadFlag(item.is_read) ? '' : 'unread'}"
                    data-notification="${item.id}" data-link="${escapeHtml(item.link || '')}">
                <strong>${escapeHtml(item.title)}</strong>
                <small>${escapeHtml(item.message || '')}</small>
                <small>${timeAgo(item.created_at)}</small>
            </button>`).join('');
    }

    function updateNotificationBadge() {
        const unread = state.notifications.filter((item) => !isReadFlag(item.is_read)).length;
        const badge = $('#notifBadge');
        badge.textContent = unread;
        badge.hidden = unread === 0;
    }

    async function markAllNotificationsRead() {
        try {
            await api('notifications.php', { method: 'POST', body: { all: true } });
            state.notifications = state.notifications.map((item) => ({ ...item, is_read: 1 }));
            renderNotifications(state.notifications);
            showToast('All notifications marked as read.', 'success');
        } catch (error) {
            showToast(error.message, 'error');
        }
    }

    /* --------------------------------------------------------------- courses */

    async function loadCourses() {
        const payload = await api('courses.php');
        state.courses = payload.data || [];
        renderCourseGrid();
        populateCourseFilters();

        if (state.catalogueOpen) {
            await loadCatalogue();
        }
    }

    function courseCard(course) {
        const progress = clampProgress(course.progress_percent);
        const grade = course.current_grade !== null && course.current_grade !== undefined
            ? `${Number(course.current_grade).toFixed(1)}%`
            : 'Not graded';

        const body = isStaff()
            ? `<div class="course-card-foot">
                   <span>${course.enrolled_count || 0} students</span>
                   <span>${course.assignment_count || 0} assignments</span>
               </div>`
            : `<div class="progress-bar"><span style="width:${progress}%"></span></div>
               <div class="course-card-foot">
                   <span>${progress}% complete</span>
                   <span>Grade <strong>${escapeHtml(grade)}</strong></span>
               </div>`;

        return `
            <article class="course-card" data-course="${course.id}">
                <div class="course-card-top">
                    <div class="course-card-thumb ${themeClass(course.color_theme)}">
                        <i class="fas ${themeIcon(course.color_theme)}"></i>
                    </div>
                    <div>
                        <h4>${escapeHtml(course.course_name)}</h4>
                        <p class="meta">${escapeHtml(course.course_code)} • ${escapeHtml(course.instructor_name || 'Instructor TBA')}</p>
                    </div>
                </div>
                ${body}
                <div class="course-card-foot">
                    <span>${escapeHtml(course.schedule_days || 'Schedule TBA')}</span>
                    <span>${escapeHtml(course.room || 'Room TBA')}</span>
                </div>
            </article>`;
    }

    function renderCourseGrid() {
        const grid = $('#courseGrid');
        const needle = ($('#courseSearch').value || '').trim().toLowerCase();

        const courses = state.courses.filter((course) => {
            if (needle === '') {
                return true;
            }
            return `${course.course_code} ${course.course_name}`.toLowerCase().includes(needle);
        });

        if (courses.length === 0) {
            grid.innerHTML = `<p class="empty-state">${state.courses.length === 0 ? 'You are not enrolled in any course yet.' : 'No course matches your search.'}</p>`;
            return;
        }

        grid.innerHTML = courses.map(courseCard).join('');
    }

    function populateCourseFilters() {
        const select = $('#assignmentCourseFilter');
        const current = String(state.assignmentCourse);

        select.innerHTML = '<option value="0">All courses</option>' + state.courses.map((course) =>
            `<option value="${course.id}">${escapeHtml(course.course_code)} — ${escapeHtml(course.course_name)}</option>`
        ).join('');

        select.value = current;

        if (select.value !== current) {
            select.value = '0';
            state.assignmentCourse = 0;
        }
    }

    async function loadCatalogue() {
        const grid = $('#catalogueGrid');
        grid.innerHTML = '<p class="empty-state">Loading catalogue…</p>';

        try {
            const payload = await api('courses.php?catalogue=1');
            const courses = payload.data || [];

            if (courses.length === 0) {
                grid.innerHTML = '<p class="empty-state">No courses are open for enrolment.</p>';
                return;
            }

            grid.innerHTML = courses.map((course) => `
                <article class="course-card">
                    <div class="course-card-top">
                        <div class="course-card-thumb ${themeClass(course.color_theme)}">
                            <i class="fas ${themeIcon(course.color_theme)}"></i>
                        </div>
                        <div>
                            <h4>${escapeHtml(course.course_name)}</h4>
                            <p class="meta">${escapeHtml(course.course_code)} • ${escapeHtml(course.instructor_name || 'Instructor TBA')}</p>
                        </div>
                    </div>
                    <p class="meta">${escapeHtml(course.description || 'No description provided.')}</p>
                    <div class="course-card-foot">
                        <span>${course.credits} credits</span>
                        <span>${course.enrolled_count || 0} enrolled</span>
                    </div>
                    ${course.enrolled
                        ? '<span class="badge success">Enrolled</span>'
                        : `<button type="button" class="primary-btn" data-enrol="${course.id}">Enrol</button>`}
                </article>`).join('');
        } catch (error) {
            grid.innerHTML = `<p class="empty-state">${escapeHtml(error.message)}</p>`;
        }
    }

    /* ----------------------------------------------------------- assignments */

    async function loadAssignments() {
        const params = new URLSearchParams({ status: state.assignmentStatus, limit: '100' });

        if (state.assignmentCourse > 0) {
            params.set('course_id', String(state.assignmentCourse));
        }

        try {
            const payload = await api(`assignments.php?${params.toString()}`);
            state.assignments = payload.data || [];
            renderAssignments();
        } catch (error) {
            $('#assignmentList').innerHTML = `<p class="empty-state">${escapeHtml(error.message)}</p>`;
        }
    }

    function assignmentCard(assignment) {
        const submitted = Boolean(assignment.submitted);
        const graded = assignment.submission_status === 'graded';

        let tone = 'warning';
        let label = relativeDue(assignment.due_date);

        if (graded) {
            tone = 'success';
            label = 'Graded';
        } else if (submitted) {
            tone = 'info';
            label = assignment.submission_status === 'late' ? 'Submitted late' : 'Submitted';
        } else if (assignment.overdue) {
            tone = 'danger';
            label = 'Overdue';
        }

        const score = assignment.score !== null && assignment.score !== undefined
            ? `${assignment.score}/${assignment.total_points}`
            : '';

        const action = isStaff()
            ? `<button type="button" class="ghost-btn" data-mark="${assignment.id}">Submissions (${Number(assignment.submission_count) || 0})</button>`
            : `<button type="button" class="primary-btn" data-submit="${assignment.id}">${submitted ? 'Edit submission' : 'Submit work'}</button>`;

        const feedback = graded && assignment.feedback
            ? `<p class="desc"><strong>Feedback:</strong> ${escapeHtml(assignment.feedback)}</p>`
            : '';

        return `
            <article class="list-card ${assignment.overdue && !submitted ? 'is-overdue' : ''} ${graded ? 'is-done' : ''}">
                <div class="list-main">
                    <div class="list-icon"><i class="fas ${assignmentIcon(assignment.type)}"></i></div>
                    <div>
                        <h4>${escapeHtml(assignment.title)}</h4>
                        <p class="meta">${escapeHtml(assignment.course_code)} • ${escapeHtml(assignment.type || 'homework')} • ${assignment.due_date ? `Due ${formatDateTime(assignment.due_date)}` : 'No due date'}</p>
                        ${assignment.description ? `<p class="desc">${escapeHtml(assignment.description)}</p>` : ''}
                        ${feedback}
                    </div>
                </div>
                <div class="list-side">
                    <span class="badge ${tone}">${escapeHtml(label)}</span>
                    ${score !== '' ? `<strong>${escapeHtml(score)}</strong>` : ''}
                    ${action}
                </div>
            </article>`;
    }

    function renderAssignments() {
        const list = $('#assignmentList');

        if (state.assignments.length === 0) {
            list.innerHTML = '<p class="empty-state">No assignments in this view.</p>';
            return;
        }

        list.innerHTML = state.assignments.map(assignmentCard).join('');
    }

    /* -------------------------------------------------------------- schedule */

    async function loadSchedule() {
        const from = new Date();
        from.setHours(0, 0, 0, 0);
        from.setDate(from.getDate() + state.scheduleOffset * 14);

        const to = new Date(from);
        to.setDate(to.getDate() + 13);

        try {
            const payload = await api(`schedule.php?from=${toIsoDate(from)}&to=${toIsoDate(to)}`);
            renderSchedule(payload.data.events || []);
            $('#scheduleRange').textContent = scheduleRangeLabel(from, to);
        } catch (error) {
            $('#scheduleGrid').innerHTML = `<p class="empty-state">${escapeHtml(error.message)}</p>`;
        }
    }

    function scheduleRangeLabel(from, to) {
        const short = { day: 'numeric', month: 'short' };
        return `${from.toLocaleDateString('en-GB', short)} – ${to.toLocaleDateString('en-GB', { ...short, year: 'numeric' })}`;
    }

    function renderSchedule(events) {
        const grid = $('#scheduleGrid');

        if (events.length === 0) {
            grid.innerHTML = '<p class="empty-state">No events in this period.</p>';
            return;
        }

        const days = new Map();

        events.forEach((event) => {
            const key = String(event.start_time || '').slice(0, 10);
            if (!days.has(key)) {
                days.set(key, []);
            }
            days.get(key).push(event);
        });

        grid.innerHTML = Array.from(days.entries())
            .sort(([left], [right]) => left.localeCompare(right))
            .map(([day, items]) => {
                const date = parseDate(`${day}T00:00:00`);
                const heading = date === null ? day : date.toLocaleDateString('en-GB', { weekday: 'long' });
                const month = date === null ? '' : date.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });

                return `
                    <div class="day-card">
                        <div class="day-card-head">
                            <div class="day-num">${date === null ? '—' : date.getDate()}</div>
                            <div>
                                <h4>${escapeHtml(heading)}</h4>
                                <p>${escapeHtml(month)}</p>
                            </div>
                        </div>
                        <div class="day-events">
                            ${items.map((event) => `
                                <div class="event-row">
                                    <span class="time">${formatTime(event.start_time)}${event.end_time ? ` – ${formatTime(event.end_time)}` : ''}</span>
                                    <div>
                                        <h5>${escapeHtml(event.title)}</h5>
                                        <p class="meta">${escapeHtml([event.course_code || 'General', event.event_type, event.room].filter(Boolean).join(' • '))}</p>
                                    </div>
                                    ${isStaff() ? `<button type="button" class="link-btn" data-remove-event="${event.id}" style="margin-left:auto;">Remove</button>` : ''}
                                </div>`).join('')}
                        </div>
                    </div>`;
            }).join('');
    }

    /* ---------------------------------------------------------------- grades */

    async function loadGrades() {
        try {
            const payload = await api('grades.php');

            if (isStaff()) {
                renderStaffGrades(payload.data);
            } else {
                renderStudentGrades(payload.data);
            }
        } catch (error) {
            $('#gradeSummary').innerHTML = `<p class="empty-state">${escapeHtml(error.message)}</p>`;
            $('#transcriptTable').innerHTML = '';
        }
    }

    function renderStudentGrades(data) {
        $('#gradesIntro').textContent = 'Your transcript, GPA and grading scale.';

        $('#gradeSummary').innerHTML = [
            statPill('GPA', data.gpa !== null ? Number(data.gpa).toFixed(2) : '—'),
            statPill('Graded courses', data.graded_courses),
            statPill('Credits registered', data.credits.registered),
            statPill('Credits earned', data.credits.earned),
        ].join('');

        const rows = data.transcript.length === 0
            ? '<tr><td colspan="8"><p class="empty-state">No courses on your transcript yet.</p></td></tr>'
            : data.transcript.map((row) => `
                <tr>
                    <td><strong>${escapeHtml(row.course_code)}</strong></td>
                    <td>${escapeHtml(row.course_name)}</td>
                    <td>${row.credits}</td>
                    <td>${row.progress_percent}%</td>
                    <td>${row.current_grade !== null ? `${row.current_grade}%` : '—'}</td>
                    <td>${escapeHtml(row.letter || '—')}</td>
                    <td>${row.points !== null ? Number(row.points).toFixed(1) : '—'}</td>
                    <td>${statusBadge(row.status)}</td>
                </tr>`).join('');

        $('#transcriptTable').innerHTML = `
            <thead><tr><th>Code</th><th>Course</th><th>Credits</th><th>Progress</th><th>Score</th><th>Letter</th><th>Points</th><th>Status</th></tr></thead>
            <tbody>${rows}</tbody>`;

        $('#gradeScale').innerHTML = data.scale.map((item) =>
            `<span class="badge muted">${escapeHtml(item.letter)} · ${item.min}%+ · ${Number(item.points).toFixed(1)}</span>`
        ).join('');
    }

    function renderStaffGrades(data) {
        $('#gradesIntro').textContent = 'Class averages for the courses you teach.';

        $('#gradeSummary').innerHTML = [
            statPill('Class average', data.summary.average !== null ? `${data.summary.average}%` : '—'),
            statPill('Graded submissions', data.summary.graded),
            statPill('Enrolled students', data.summary.students),
        ].join('');

        const rows = (data.courses || []).length === 0
            ? '<tr><td colspan="7"><p class="empty-state">You are not teaching any courses yet.</p></td></tr>'
            : data.courses.map((course) => `
                <tr>
                    <td><strong>${escapeHtml(course.course_code)}</strong></td>
                    <td>${escapeHtml(course.course_name)}</td>
                    <td>${course.credits}</td>
                    <td>${course.student_count}</td>
                    <td>${course.average_grade !== null ? `${Number(course.average_grade).toFixed(1)}%` : '—'}</td>
                    <td>${course.passing}</td>
                    <td>${course.failing}</td>
                </tr>`).join('');

        $('#transcriptTable').innerHTML = `
            <thead><tr><th>Code</th><th>Course</th><th>Credits</th><th>Students</th><th>Average</th><th>Passing</th><th>Failing</th></tr></thead>
            <tbody>${rows}</tbody>`;

        $('#gradeScale').innerHTML = '';
    }

    /* -------------------------------------------------------------- messages */

    async function loadMessages() {
        try {
            const payload = await api(`messages.php?box=${state.messageBox}`);
            state.messages = payload.data || [];
            renderMessageList();
        } catch (error) {
            $('#messageList').innerHTML = `<p class="empty-state">${escapeHtml(error.message)}</p>`;
        }
    }

    function renderMessageList() {
        const list = $('#messageList');

        if (state.messages.length === 0) {
            list.innerHTML = `<p class="empty-state">${state.messageBox === 'sent' ? 'You have not sent any messages.' : 'Your inbox is empty.'}</p>`;
            return;
        }

        list.innerHTML = state.messages.map((message) => {
            const peerId = state.messageBox === 'sent' ? message.receiver_id : message.sender_id;
            const peerName = state.messageBox === 'sent' ? message.receiver_name : message.sender_name;

            return `
                <button type="button" class="message-item ${isReadFlag(message.is_read) ? '' : 'unread'}" data-thread="${peerId}">
                    <h5>${escapeHtml(peerName || 'Unknown')}</h5>
                    <p>${escapeHtml(message.subject || message.message || '')}</p>
                    <time>${timeAgo(message.sent_at)}</time>
                </button>`;
        }).join('');
    }

    async function openThread(peerId) {
        state.threadWith = peerId;
        const pane = $('#threadPane');
        pane.innerHTML = '<p class="empty-state">Loading conversation…</p>';

        try {
            const payload = await api(`messages.php?box=thread&with=${peerId}`);
            const thread = payload.data;

            const bubbles = thread.messages.length === 0
                ? '<p class="empty-state">No messages yet. Say hello.</p>'
                : thread.messages.map((message) => {
                    const mine = Number(message.sender_id) === Number(state.user.id);
                    return `<div class="bubble ${mine ? 'mine' : ''}">${escapeHtml(message.message)}<small>${formatDateTime(message.sent_at)}</small></div>`;
                }).join('');

            pane.innerHTML = `
                <div class="thread-head">
                    <div>
                        <h4>${escapeHtml(thread.with.full_name)}</h4>
                        <p>${escapeHtml(thread.with.role)}${thread.with.department ? ` • ${escapeHtml(thread.with.department)}` : ''}</p>
                    </div>
                    <span class="badge muted">${thread.messages.length} message${thread.messages.length === 1 ? '' : 's'}</span>
                </div>
                <div class="thread-body" id="threadBody">${bubbles}</div>
                <form class="thread-compose" id="threadForm">
                    <textarea name="message" placeholder="Write a reply…" required></textarea>
                    <button type="submit" class="primary-btn"><i class="fas fa-paper-plane"></i> Send</button>
                </form>`;

            const body = $('#threadBody');
            body.scrollTop = body.scrollHeight;

            $('#threadForm').addEventListener('submit', (event) => sendThreadMessage(event, peerId));
            await loadMessages();
        } catch (error) {
            pane.innerHTML = `<p class="empty-state">${escapeHtml(error.message)}</p>`;
        }
    }

    async function sendThreadMessage(event, peerId) {
        event.preventDefault();

        const form = event.currentTarget;
        const button = form.querySelector('button[type="submit"]');
        const message = form.elements.message.value.trim();

        if (message === '') {
            return;
        }

        setBusy(button, true);

        try {
            await api('messages.php', { method: 'POST', body: { receiver_id: peerId, subject: '', message } });
            await openThread(peerId);
            showToast('Message sent.', 'success');
        } catch (error) {
            showToast(error.message, 'error');
            setBusy(button, false);
        }
    }

    /* --------------------------------------------------------- submit modal */

    function openSubmitModal(assignmentId) {
        const options = state.assignments
            .filter((assignment) => assignment.submission_status !== 'graded')
            .map((assignment) => `<option value="${assignment.id}" ${Number(assignment.id) === Number(assignmentId) ? 'selected' : ''}>${escapeHtml(`${assignment.course_code} — ${assignment.title}`)}</option>`)
            .join('');

        if (options === '') {
            showToast('There is nothing open for submission right now.', 'warning');
            return;
        }

        openModal('Submit work', `
            <form id="submitWorkForm">
                <label class="field"><span>Assignment</span>
                    <select name="assignment_id" required>${options}</select>
                </label>
                <label class="field"><span>Your answer</span>
                    <textarea name="submission_text" placeholder="Write your submission, notes or a summary…"></textarea>
                </label>
                <label class="field"><span>Link to your file (optional)</span>
                    <input type="url" name="file_url" placeholder="https://drive.google.com/…">
                </label>
                <div class="modal-actions">
                    <button type="button" class="ghost-btn" data-close-modal>Cancel</button>
                    <button type="submit" class="primary-btn">Submit</button>
                </div>
            </form>`);

        $('#submitWorkForm').addEventListener('submit', async (event) => {
            event.preventDefault();

            const form = event.currentTarget;
            const button = form.querySelector('button[type="submit"]');
            setBusy(button, true);

            try {
                const payload = await api('submissions.php', {
                    method: 'POST',
                    body: {
                        assignment_id: Number(form.elements.assignment_id.value),
                        submission_text: form.elements.submission_text.value.trim(),
                        file_url: form.elements.file_url.value.trim(),
                    },
                });

                showToast(payload.message || 'Submitted.', 'success');
                closeModal();
                await Promise.all([loadAssignments(), loadOverview()]);
            } catch (error) {
                showToast(error.message, 'error');
                setBusy(button, false);
            }
        });
    }

    /* --------------------------------------------------------- marker sheet */

    async function openMarkerSheet(assignmentId) {
        openModal('Submissions', '<p class="empty-state">Loading roster…</p>');

        try {
            const payload = await api(`submissions.php?assignment_id=${assignmentId}`);
            const assignment = payload.data.assignment;
            const rows = payload.data.rows;

            const body = rows.length === 0
                ? '<p class="empty-state">Nobody is enrolled in this course yet.</p>'
                : `<p class="meta" style="margin-bottom:0.75rem;color:#7a828a;">${escapeHtml(assignment.title)} · ${escapeHtml(String(assignment.total_points))} points</p>
                   <div class="table-wrap"><table class="data-table">
                       <thead><tr><th>Student</th><th>Submitted</th><th>Score</th><th>Feedback</th><th></th></tr></thead>
                       <tbody>${rows.map((row) => markerRow(row, assignment.total_points)).join('')}</tbody>
                   </table></div>`;

            openModal('Submissions', body);

            $$('[data-grade]', $('#modalBody')).forEach((button) => {
                button.addEventListener('click', () => saveGrade(button));
            });
        } catch (error) {
            openModal('Submissions', `<p class="empty-state">${escapeHtml(error.message)}</p>`);
        }
    }

    function markerRow(row, totalPoints) {
        const student = `${escapeHtml(row.student_name)}<br><small>${escapeHtml(row.student_number || '')}</small>`;

        if (!row.submission_id) {
            return `<tr>
                <td>${student}</td>
                <td><span class="badge muted">Not submitted</span></td>
                <td>—</td>
                <td>—</td>
                <td></td>
            </tr>`;
        }

        return `<tr>
            <td>${student}</td>
            <td>${row.submitted_at ? formatDateTime(row.submitted_at) : '—'}<br>${statusBadge(row.status)}</td>
            <td><input type="number" min="0" max="${Number(totalPoints)}" step="0.5" value="${row.score !== null ? escapeHtml(row.score) : ''}" data-score></td>
            <td><input type="text" value="${escapeHtml(row.feedback || '')}" placeholder="Feedback" data-feedback style="width:220px;"></td>
            <td><button type="button" class="primary-btn" data-grade="${row.submission_id}">Save</button></td>
        </tr>`;
    }

    async function saveGrade(button) {
        const row = button.closest('tr');
        const scoreInput = row.querySelector('[data-score]');
        const feedbackInput = row.querySelector('[data-feedback]');
        const score = scoreInput.value.trim() === '' ? null : Number(scoreInput.value);

        setBusy(button, true);

        try {
            await api('submissions.php', {
                method: 'PATCH',
                body: {
                    submission_id: Number(button.dataset.grade),
                    score,
                    feedback: feedbackInput.value.trim() || null,
                },
            });

            showToast('Grade saved.', 'success');
            await Promise.all([loadAssignments(), loadGrades(), loadOverview()]);
        } catch (error) {
            showToast(error.message, 'error');
            setBusy(button, false);
        }
    }

    /* ------------------------------------------------------------- composer */

    async function openComposer(prefillId) {
        openModal('New message', '<p class="empty-state">Loading recipients…</p>');

        try {
            const payload = await api('messages.php?box=recipients');
            const recipients = payload.data || [];

            if (recipients.length === 0) {
                openModal('New message', '<p class="empty-state">No other accounts are available yet.</p>');
                return;
            }

            openModal('New message', `
                <form id="composeForm">
                    <label class="field"><span>To</span>
                        <select name="receiver_id" required>
                            ${recipients.map((person) => `<option value="${person.id}" ${Number(person.id) === Number(prefillId) ? 'selected' : ''}>${escapeHtml(person.full_name)} — ${escapeHtml(person.role)}</option>`).join('')}
                        </select>
                    </label>
                    <label class="field"><span>Subject</span>
                        <input type="text" name="subject" maxlength="200" placeholder="Optional subject">
                    </label>
                    <label class="field"><span>Message</span>
                        <textarea name="message" required placeholder="Write your message…"></textarea>
                    </label>
                    <div class="modal-actions">
                        <button type="button" class="ghost-btn" data-close-modal>Cancel</button>
                        <button type="submit" class="primary-btn">Send</button>
                    </div>
                </form>`);

            $('#composeForm').addEventListener('submit', async (event) => {
                event.preventDefault();

                const form = event.currentTarget;
                const button = form.querySelector('button[type="submit"]');
                setBusy(button, true);

                try {
                    const sent = await api('messages.php', {
                        method: 'POST',
                        body: {
                            receiver_id: Number(form.elements.receiver_id.value),
                            subject: form.elements.subject.value.trim(),
                            message: form.elements.message.value.trim(),
                        },
                    });

                    showToast(sent.message || 'Message sent.', 'success');
                    closeModal();
                    state.messageBox = 'sent';
                    syncMessageTabs();
                    await loadMessages();
                } catch (error) {
                    showToast(error.message, 'error');
                    setBusy(button, false);
                }
            });
        } catch (error) {
            openModal('New message', `<p class="empty-state">${escapeHtml(error.message)}</p>`);
        }
    }

    /* --------------------------------------------------------- study groups */

    async function openGroupsModal() {
        openModal('Study groups', '<p class="empty-state">Loading groups…</p>');

        try {
            const payload = await api('groups.php');
            state.groups = payload.data || [];
            renderGroupsModal();
        } catch (error) {
            openModal('Study groups', `<p class="empty-state">${escapeHtml(error.message)}</p>`);
        }
    }

    function renderGroupsModal() {
        const courseOptions = state.courses.map((course) =>
            `<option value="${course.id}">${escapeHtml(course.course_code)} — ${escapeHtml(course.course_name)}</option>`
        ).join('');

        const list = state.groups.length === 0
            ? '<p class="empty-state">No study groups yet — create the first one.</p>'
            : state.groups.map((group) => `
                <div class="list-card" style="margin-bottom:0.75rem;">
                    <div class="list-main">
                        <div class="list-icon"><i class="fas fa-users"></i></div>
                        <div>
                            <h4>${escapeHtml(group.name)}</h4>
                            <p class="meta">${group.course_code ? `${escapeHtml(group.course_code)} • ` : ''}${group.member_count}/${group.max_members} members${group.location ? ` • ${escapeHtml(group.location)}` : ''}</p>
                            <p class="meta">${group.meeting_time ? `Meets ${formatDateTime(group.meeting_time)}` : 'Meeting time not set'}</p>
                        </div>
                    </div>
                    <div class="list-side">
                        ${group.joined
                            ? `<button type="button" class="ghost-btn" data-leave-group="${group.id}">Leave</button>`
                            : `<button type="button" class="primary-btn" data-join-group="${group.id}" ${group.is_full ? 'disabled' : ''}>${group.is_full ? 'Full' : 'Join'}</button>`}
                    </div>
                </div>`).join('');

        openModal('Study groups', `
            <div id="groupsList">${list}</div>
            <h3 style="margin:1.25rem 0 0.75rem;color:#2d3436;font-size:1rem;">Create a group</h3>
            <form id="createGroupForm">
                <div class="field-row">
                    <label class="field"><span>Name</span><input type="text" name="name" required maxlength="150" placeholder="CS exam squad"></label>
                    <label class="field"><span>Course (optional)</span>
                        <select name="course_id"><option value="">Any course</option>${courseOptions}</select>
                    </label>
                </div>
                <label class="field"><span>Meeting time</span><input type="datetime-local" name="meeting_time"></label>
                <div class="field-row">
                    <label class="field"><span>Location</span><input type="text" name="location" maxlength="100" placeholder="Library room 3"></label>
                    <label class="field"><span>Max members</span><input type="number" name="max_members" min="2" max="50" value="10"></label>
                </div>
                <label class="field"><span>Description</span><textarea name="description" maxlength="2000" placeholder="What will you work on?"></textarea></label>
                <div class="modal-actions">
                    <button type="button" class="ghost-btn" data-close-modal>Close</button>
                    <button type="submit" class="primary-btn">Create group</button>
                </div>
            </form>`);

        $$('[data-join-group]').forEach((button) => button.addEventListener('click', () => groupAction('join', button)));
        $$('[data-leave-group]').forEach((button) => button.addEventListener('click', () => groupAction('leave', button)));

        $('#createGroupForm').addEventListener('submit', async (event) => {
            event.preventDefault();

            const form = event.currentTarget;
            const button = form.querySelector('button[type="submit"]');
            setBusy(button, true);

            try {
                await api('groups.php', {
                    method: 'POST',
                    body: {
                        action: 'create',
                        name: form.elements.name.value.trim(),
                        course_id: form.elements.course_id.value ? Number(form.elements.course_id.value) : null,
                        meeting_time: form.elements.meeting_time.value || null,
                        location: form.elements.location.value.trim() || null,
                        max_members: Number(form.elements.max_members.value) || 10,
                        description: form.elements.description.value.trim() || null,
                    },
                });

                showToast('Study group created.', 'success');
                await openGroupsModal();
            } catch (error) {
                showToast(error.message, 'error');
                setBusy(button, false);
            }
        });
    }

    async function groupAction(action, button) {
        const groupId = action === 'join' ? button.dataset.joinGroup : button.dataset.leaveGroup;
        setBusy(button, true);

        try {
            const payload = await api('groups.php', { method: 'POST', body: { action, group_id: Number(groupId) } });
            showToast(payload.message || 'Done.', 'success');
            await openGroupsModal();
        } catch (error) {
            showToast(error.message, 'error');
            setBusy(button, false);
        }
    }

    /* -------------------------------------------------------------- profile */

    async function openProfileModal() {
        openModal('Profile & password', '<p class="empty-state">Loading profile…</p>');

        try {
            const payload = await api('profile.php');
            const account = payload.data.account;

            openModal('Profile & password', `
                <form id="profileForm">
                    <div class="field-row">
                        <label class="field"><span>First name</span><input type="text" name="first_name" value="${escapeHtml(account.first_name || '')}" required maxlength="100"></label>
                        <label class="field"><span>Last name</span><input type="text" name="last_name" value="${escapeHtml(account.last_name || '')}" required maxlength="100"></label>
                    </div>
                    <label class="field"><span>Department</span><input type="text" name="department" value="${escapeHtml(account.department || '')}" maxlength="100" placeholder="Computer Science"></label>
                    <p class="meta" style="color:#7a828a;font-size:0.82rem;">${escapeHtml(account.email)}${account.student_id ? ` · ${escapeHtml(account.student_id)}` : ''}</p>
                    <h3 style="color:#2d3436;font-size:1rem;">Change password</h3>
                    <div class="field-row">
                        <label class="field"><span>Current password</span><input type="password" name="current_password" autocomplete="current-password"></label>
                        <label class="field"><span>New password</span><input type="password" name="new_password" minlength="8" autocomplete="new-password"></label>
                    </div>
                    <div class="modal-actions">
                        <button type="button" class="ghost-btn" data-close-modal>Cancel</button>
                        <button type="submit" class="primary-btn">Save changes</button>
                    </div>
                </form>`);

            $('#profileForm').addEventListener('submit', async (event) => {
                event.preventDefault();

                const form = event.currentTarget;
                const button = form.querySelector('button[type="submit"]');
                const body = {
                    first_name: form.elements.first_name.value.trim(),
                    last_name: form.elements.last_name.value.trim(),
                    department: form.elements.department.value.trim() || null,
                };

                if (form.elements.new_password.value !== '') {
                    body.current_password = form.elements.current_password.value;
                    body.new_password = form.elements.new_password.value;
                }

                setBusy(button, true);

                try {
                    const saved = await api('profile.php', { method: 'PATCH', body });
                    state.user = saved.data.account;
                    applyUser();
                    showToast('Profile updated.', 'success');
                    closeModal();
                } catch (error) {
                    showToast(error.message, 'error');
                    setBusy(button, false);
                }
            });
        } catch (error) {
            openModal('Profile & password', `<p class="empty-state">${escapeHtml(error.message)}</p>`);
        }
    }

    /* ------------------------------------------------- staff: assignment */

    function openAssignmentModal() {
        if (!isStaff()) {
            return;
        }

        const courseOptions = state.courses.map((course) =>
            `<option value="${course.id}">${escapeHtml(course.course_code)} — ${escapeHtml(course.course_name)}</option>`
        ).join('');

        if (courseOptions === '') {
            showToast('You are not assigned to any course.', 'warning');
            return;
        }

        openModal('New assignment', `
            <form id="newAssignmentForm">
                <div class="field-row">
                    <label class="field"><span>Course</span><select name="course_id" required>${courseOptions}</select></label>
                    <label class="field"><span>Type</span>
                        <select name="type">
                            <option value="homework">Homework</option>
                            <option value="quiz">Quiz</option>
                            <option value="project">Project</option>
                            <option value="exam">Exam</option>
                            <option value="essay">Essay</option>
                        </select>
                    </label>
                </div>
                <label class="field"><span>Title</span><input type="text" name="title" required maxlength="200" placeholder="Problem set 4"></label>
                <div class="field-row">
                    <label class="field"><span>Due</span><input type="datetime-local" name="due_date"></label>
                    <label class="field"><span>Total points</span><input type="number" name="total_points" min="1" max="1000" value="100"></label>
                </div>
                <label class="field"><span>Description</span><textarea name="description" maxlength="5000" placeholder="What should students do?"></textarea></label>
                <div class="modal-actions">
                    <button type="button" class="ghost-btn" data-close-modal>Cancel</button>
                    <button type="submit" class="primary-btn">Create</button>
                </div>
            </form>`);

        $('#newAssignmentForm').addEventListener('submit', async (event) => {
            event.preventDefault();

            const form = event.currentTarget;
            const button = form.querySelector('button[type="submit"]');
            setBusy(button, true);

            try {
                await api('assignments.php', {
                    method: 'POST',
                    body: {
                        course_id: Number(form.elements.course_id.value),
                        title: form.elements.title.value.trim(),
                        type: form.elements.type.value,
                        due_date: form.elements.due_date.value || null,
                        total_points: Number(form.elements.total_points.value) || 100,
                        description: form.elements.description.value.trim() || null,
                    },
                });

                showToast('Assignment created and students notified.', 'success');
                closeModal();
                await Promise.all([loadAssignments(), loadOverview()]);
            } catch (error) {
                showToast(error.message, 'error');
                setBusy(button, false);
            }
        });
    }

    /* ------------------------------------------------------ staff: event */

    function openEventModal() {
        if (!isStaff()) {
            return;
        }

        const courseOptions = state.courses.map((course) =>
            `<option value="${course.id}">${escapeHtml(course.course_code)} — ${escapeHtml(course.course_name)}</option>`
        ).join('');

        openModal('Add schedule event', `
            <form id="newEventForm">
                <div class="field-row">
                    <label class="field"><span>Title</span><input type="text" name="title" required maxlength="200" placeholder="Extra lab session"></label>
                    <label class="field"><span>Type</span>
                        <select name="event_type">
                            <option value="lecture">Lecture</option>
                            <option value="lab">Lab</option>
                            <option value="exam">Exam</option>
                            <option value="quiz">Quiz</option>
                            <option value="deadline">Deadline</option>
                            <option value="study_group">Study group</option>
                        </select>
                    </label>
                </div>
                <label class="field"><span>Course (optional)</span><select name="course_id"><option value="">General</option>${courseOptions}</select></label>
                <div class="field-row">
                    <label class="field"><span>Starts</span><input type="datetime-local" name="start_time" required></label>
                    <label class="field"><span>Ends</span><input type="datetime-local" name="end_time"></label>
                </div>
                <label class="field"><span>Room</span><input type="text" name="room" maxlength="50" placeholder="Room 304"></label>
                <div class="modal-actions">
                    <button type="button" class="ghost-btn" data-close-modal>Cancel</button>
                    <button type="submit" class="primary-btn">Add event</button>
                </div>
            </form>`);

        $('#newEventForm').addEventListener('submit', async (event) => {
            event.preventDefault();

            const form = event.currentTarget;
            const button = form.querySelector('button[type="submit"]');
            setBusy(button, true);

            try {
                await api('schedule.php', {
                    method: 'POST',
                    body: {
                        course_id: form.elements.course_id.value ? Number(form.elements.course_id.value) : null,
                        title: form.elements.title.value.trim(),
                        event_type: form.elements.event_type.value,
                        start_time: form.elements.start_time.value,
                        end_time: form.elements.end_time.value || null,
                        room: form.elements.room.value.trim() || null,
                    },
                });

                showToast('Event added to the timetable.', 'success');
                closeModal();
                await Promise.all([loadSchedule(), loadOverview()]);
            } catch (error) {
                showToast(error.message, 'error');
                setBusy(button, false);
            }
        });
    }

    /* ---------------------------------------------------------------- wiring */

    let chromeWired = false;

    function wireChrome() {
        if (chromeWired) {
            return;
        }
        chromeWired = true;

        $('#portalLoginForm').addEventListener('submit', submitLogin);
        $('#logoutBtn').addEventListener('click', logout);
        $('#markAllRead').addEventListener('click', markAllNotificationsRead);

        $('#notifBell').addEventListener('click', (event) => {
            event.stopPropagation();
            const dropdown = $('#notifDropdown');
            const wasOpen = dropdown.classList.contains('open');
            closeDropdowns();
            if (!wasOpen) {
                dropdown.classList.add('open');
                $('#notifBell').setAttribute('aria-expanded', 'true');
            }
        });

        $('#userAvatar').addEventListener('click', (event) => {
            event.stopPropagation();
            const dropdown = $('#accountDropdown');
            const wasOpen = dropdown.classList.contains('open');
            closeDropdowns();
            if (!wasOpen) {
                dropdown.classList.add('open');
                $('#userAvatar').setAttribute('aria-expanded', 'true');
            }
        });

        document.addEventListener('click', closeDropdowns);
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeDropdowns();
                closeModal();
            }
        });

        $('#notifList').addEventListener('click', async (event) => {
            const item = event.target.closest('[data-notification]');
            if (!item) {
                return;
            }

            const id = Number(item.dataset.notification);
            const link = item.dataset.link;

            try {
                await api('notifications.php', { method: 'POST', body: { id } });
            } catch (error) {
                // Already read is fine.
            }

            state.notifications = state.notifications.map((entry) =>
                Number(entry.id) === id ? { ...entry, is_read: 1 } : entry);
            updateNotificationBadge();
            item.classList.remove('unread');
            closeDropdowns();

            if (link === 'groups') {
                openGroupsModal();
            } else if (link) {
                gotoSection(`#${link}`);
            }
        });

        document.addEventListener('click', (event) => {
            const action = event.target.closest('[data-action]');

            if (action) {
                const name = action.dataset.action;
                if (name === 'profile') {
                    openProfileModal();
                } else if (name === 'compose') {
                    openComposer();
                } else if (name === 'groups') {
                    openGroupsModal();
                } else if (name === 'submit-work') {
                    openSubmitModal(null);
                }
                return;
            }

            const go = event.target.closest('[data-goto]');
            if (go) {
                event.preventDefault();
                gotoSection(go.dataset.goto);
            }
        });

        document.addEventListener('click', (event) => {
            const card = event.target.closest('[data-course]');
            if (!card) {
                return;
            }

            state.assignmentCourse = Number(card.dataset.course);
            state.assignmentStatus = 'all';
            populateCourseFilters();
            syncAssignmentTabs();
            loadAssignments().catch((error) => showToast(error.message, 'error'));
            gotoSection('#assignments');
        });

        $('#courseSearch').addEventListener('input', () => {
            window.clearTimeout(wireChrome.searchTimer);
            wireChrome.searchTimer = window.setTimeout(renderCourseGrid, 150);
        });

        $('#catalogueToggle').addEventListener('click', async () => {
            state.catalogueOpen = !state.catalogueOpen;
            $('#cataloguePanel').hidden = !state.catalogueOpen;
            $('#catalogueToggle').textContent = state.catalogueOpen ? 'Hide catalogue' : 'Browse catalogue';

            if (state.catalogueOpen) {
                await loadCatalogue();
            }
        });

        $('#catalogueGrid').addEventListener('click', async (event) => {
            const button = event.target.closest('[data-enrol]');
            if (!button) {
                return;
            }

            setBusy(button, true);

            try {
                await api('courses.php', { method: 'POST', body: { course_id: Number(button.dataset.enrol) } });
                showToast('Enrolled. The course is now in My Courses.', 'success');
                await Promise.all([loadCourses(), loadOverview(), loadAssignments()]);
            } catch (error) {
                showToast(error.message, 'error');
                setBusy(button, false);
            }
        });

        $('#assignmentTabs').addEventListener('click', (event) => {
            const tab = event.target.closest('[data-status]');
            if (!tab) {
                return;
            }

            state.assignmentStatus = tab.dataset.status;
            syncAssignmentTabs();
            loadAssignments();
        });

        $('#assignmentCourseFilter').addEventListener('change', (event) => {
            state.assignmentCourse = Number(event.target.value) || 0;
            loadAssignments();
        });

        $('#assignmentList').addEventListener('click', (event) => {
            const submit = event.target.closest('[data-submit]');
            if (submit) {
                openSubmitModal(Number(submit.dataset.submit));
                return;
            }

            const mark = event.target.closest('[data-mark]');
            if (mark) {
                openMarkerSheet(Number(mark.dataset.mark));
            }
        });

        $('#newAssignmentBtn').addEventListener('click', openAssignmentModal);

        $('#schedulePrev').addEventListener('click', () => {
            state.scheduleOffset -= 1;
            loadSchedule();
        });

        $('#scheduleNext').addEventListener('click', () => {
            state.scheduleOffset += 1;
            loadSchedule();
        });

        $('#addEventBtn').addEventListener('click', openEventModal);

        $('#scheduleGrid').addEventListener('click', async (event) => {
            const button = event.target.closest('[data-remove-event]');
            if (!button) {
                return;
            }

            if (!window.confirm('Remove this event from the timetable?')) {
                return;
            }

            try {
                await api('schedule.php', { method: 'DELETE', body: { id: Number(button.dataset.removeEvent) } });
                showToast('Event removed.', 'success');
                await Promise.all([loadSchedule(), loadOverview()]);
            } catch (error) {
                showToast(error.message, 'error');
            }
        });

        $('#messageTabs').addEventListener('click', (event) => {
            const tab = event.target.closest('[data-box]');
            if (!tab) {
                return;
            }

            state.messageBox = tab.dataset.box;
            syncMessageTabs();
            loadMessages();
        });

        $('#messageList').addEventListener('click', (event) => {
            const item = event.target.closest('[data-thread]');
            if (item) {
                openThread(Number(item.dataset.thread));
            }
        });

        $('#modalClose').addEventListener('click', closeModal);

        $('#portalModal').addEventListener('click', (event) => {
            if (event.target === $('#portalModal')) {
                closeModal();
            }
        });

        $('#modalBody').addEventListener('click', (event) => {
            if (event.target.closest('[data-close-modal]')) {
                closeModal();
            }
        });

        $('#contactForm').addEventListener('submit', (event) => {
            event.preventDefault();

            const name = $('#contactName').value.trim();
            const email = $('#contactEmail').value.trim();
            const subject = $('#contactSubject').value;
            const message = $('#contactMessage').value.trim();

            if (name === '' || email === '' || subject === '' || message === '') {
                showToast('Please fill in every field.', 'warning');
                return;
            }

            const body = encodeURIComponent(`${message}\n\n— ${name} (${email})`);
            window.location.href = `mailto:info@mtu.edu?subject=${encodeURIComponent(`[EduConnect] ${subject}`)}&body=${body}`;
            showToast('Opening your email client…', 'info');
        });

        $$('.portal-nav a').forEach((link) => link.addEventListener('click', (event) => {
            const target = document.querySelector(link.getAttribute('href'));
            if (!target) {
                return;
            }
            event.preventDefault();
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }));

        window.addEventListener('scroll', highlightNav, { passive: true });

        $$('.explore-btn').forEach((button) => button.addEventListener('click', () => gotoSection('#courses')));
        $$('.campus-btn').forEach((button) => button.addEventListener('click', () => showToast('Campus tours are arranged through the admissions office.', 'info')));
        $$('.service-link').forEach((link) => link.addEventListener('click', (event) => {
            event.preventDefault();
            gotoSection('#contacts');
        }));
        $$('.life-btn').forEach((button) => button.addEventListener('click', () => gotoSection('#contacts')));
        $$('.read-more').forEach((link) => link.addEventListener('click', (event) => {
            event.preventDefault();
            showToast('Full stories are published on the MTU notice board.', 'info');
        }));
        $$('.view-archive-btn').forEach((button) => button.addEventListener('click', (event) => {
            event.preventDefault();
            showToast('The news archive is available from the library desk.', 'info');
        }));
        $$('.view-map-btn').forEach((button) => button.addEventListener('click', (event) => {
            event.preventDefault();
            window.location.href = 'index.html#campus-map';
        }));
        $$('.social-icon').forEach((icon) => icon.addEventListener('click', (event) => {
            if (icon.getAttribute('href') === '#') {
                event.preventDefault();
                showToast('Social profiles are managed by the communications office.', 'info');
            }
        }));
    }

    document.addEventListener('DOMContentLoaded', boot);
})();
