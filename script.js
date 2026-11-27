/**
 * MTU-SIMS public site (index.html)
 *
 * Talks to the real JSON API under /api. Nothing here fakes a login: every
 * state change goes through PHP, and the session cookie is the only source of
 * truth for "who is signed in".
 */

'use strict';

/* =========================================================================
 * API client
 * ====================================================================== */

const API = {
    root: 'api/',
    csrf: null,
    user: null,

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

        if (!response.ok || !payload || payload.success === false) {
            const failure = new Error((payload && payload.message) || 'Something went wrong. Please try again.');
            failure.status = response.status;
            failure.errors = (payload && payload.errors) || {};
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
    }
};

/* =========================================================================
 * Small helpers
 * ====================================================================== */

const $ = (selector, scope = document) => scope.querySelector(selector);
const $$ = (selector, scope = document) => Array.from(scope.querySelectorAll(selector));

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

function escapeHtml(value) {
    return String(value === null || value === undefined ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function setAlert(element, message, type = 'error') {
    if (!element) {
        return;
    }

    if (!message) {
        element.hidden = true;
        element.textContent = '';
        return;
    }

    element.hidden = false;
    element.className = `form-alert form-alert-${type}`;
    element.textContent = message;
}

function setBusy(button, busy, busyLabel = 'Please wait…') {
    if (!button) {
        return;
    }

    if (busy) {
        button.dataset.label = button.innerHTML;
        button.disabled = true;
        button.innerHTML = `<i class="fas fa-spinner fa-spin"></i> ${busyLabel}`;
    } else {
        button.disabled = false;
        if (button.dataset.label) {
            button.innerHTML = button.dataset.label;
        }
    }
}

function formatNumber(value) {
    return Number(value || 0).toLocaleString('en-US');
}

/* =========================================================================
 * Session
 * ====================================================================== */

async function checkSession() {
    try {
        const payload = await API.get('check_session.php');
        API.user = payload.user || null;
        API.csrf = payload.user ? payload.user.csrf_token : null;
    } catch (error) {
        API.user = null;
        API.csrf = null;
    }

    updateAuthUi();
}

function updateAuthUi() {
    const actions = $('.nav-actions');
    if (!actions) {
        return;
    }

    let badge = $('#nav-user-badge');

    if (API.user) {
        if (!badge) {
            badge = document.createElement('a');
            badge.id = 'nav-user-badge';
            badge.className = 'btn-login nav-user';
            actions.insertBefore(badge, actions.firstChild);
        }

        badge.href = 'dashboard.html';
        badge.innerHTML = `<i class="fas fa-user-circle"></i> ${escapeHtml(API.user.full_name.split(' ')[0])}`;
    } else if (badge) {
        badge.remove();
    }
}

/* =========================================================================
 * Navigation, header and scroll chrome
 * ====================================================================== */

function initNavigation() {
    const navLinks = $$('.nav-link');
    const sections = $$('section[id]');

    if (navLinks.length && sections.length) {
        window.addEventListener('scroll', () => {
            const position = window.pageYOffset + 120;
            let current = '';

            sections.forEach((section) => {
                if (section.offsetTop <= position) {
                    current = section.id;
                }
            });

            navLinks.forEach((link) => {
                link.classList.toggle('active', link.getAttribute('href') === `#${current}`);
            });
        }, { passive: true });
    }

    const toggle = $('.mobile-toggle');
    const menu = $('.nav-menu');

    if (toggle && menu) {
        toggle.addEventListener('click', () => {
            const open = menu.classList.toggle('active');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.innerHTML = open ? '<i class="fas fa-times"></i>' : '<i class="fas fa-bars"></i>';
        });

        $$('.nav-link', menu).forEach((link) => {
            link.addEventListener('click', () => {
                menu.classList.remove('active');
                toggle.innerHTML = '<i class="fas fa-bars"></i>';
            });
        });
    }
}

function initHeaderScroll() {
    const header = $('.header');
    if (!header) {
        return;
    }

    const apply = () => header.classList.toggle('scrolled', window.pageYOffset > 60);
    apply();
    window.addEventListener('scroll', apply, { passive: true });
}

function scrollToSection(sectionId) {
    const section = document.getElementById(sectionId);
    if (!section) {
        return;
    }

    const offset = section.getBoundingClientRect().top + window.pageYOffset - 80;
    window.scrollTo({ top: offset, behavior: 'smooth' });
}

function initSmoothScroll() {
    $$('a[href^="#"]').forEach((anchor) => {
        anchor.addEventListener('click', (event) => {
            const href = anchor.getAttribute('href');
            if (!href || href === '#' || anchor.classList.contains('nav-link')) {
                return;
            }

            const target = document.querySelector(href);
            if (target) {
                event.preventDefault();
                scrollToSection(target.id);
            }
        });
    });
}

/* =========================================================================
 * Campus map
 * ====================================================================== */

const buildingData = {
    admin: {
        name: 'Administration Building',
        description: 'Central admissions, registrar, finance and the Vice-Chancellor\'s office.',
        hours: 'Mon – Fri, 8:00 AM – 5:00 PM',
        contact: 'registrar@mtu-sims.edu',
        location: 'Campus centre, north side'
    },
    library: {
        name: 'Central Library',
        description: 'Over 50,000 volumes, 10,000 e-books, computer labs and 500 study seats.',
        hours: 'Mon – Fri 8 AM – 10 PM · Sat 9 AM – 6 PM',
        contact: 'library@mtu-sims.edu',
        location: 'West of the administration block'
    },
    engineering: {
        name: 'Engineering Block',
        description: 'Computer, electrical, civil, mechanical and chemical engineering laboratories.',
        hours: 'Mon – Sat, 7:00 AM – 9:00 PM',
        contact: 'engineering@mtu-sims.edu',
        location: 'East campus'
    },
    science: {
        name: 'Science Block',
        description: 'Physics, chemistry and biology teaching labs plus research space.',
        hours: 'Mon – Sat, 7:00 AM – 8:00 PM',
        contact: 'science@mtu-sims.edu',
        location: 'South-west campus'
    },
    business: {
        name: 'Business Block',
        description: 'Management, finance and entrepreneurship lecture theatres.',
        hours: 'Mon – Fri, 8:00 AM – 6:00 PM',
        contact: 'business@mtu-sims.edu',
        location: 'South-east campus'
    },
    'dorm-a': {
        name: 'Dormitory A — Male Residence',
        description: 'Male student residence with study rooms, gym and 24/7 security.',
        hours: 'Reception 24/7',
        contact: 'housing@mtu-sims.edu',
        location: 'North-west residential zone',
        dorm: 'DORM-A'
    },
    'dorm-b': {
        name: 'Dormitory B — Female Residence',
        description: 'Female student residence with reading rooms, kitchenette and warden on site.',
        hours: 'Reception 24/7',
        contact: 'housing@mtu-sims.edu',
        location: 'West residential zone',
        dorm: 'DORM-B'
    },
    sports: {
        name: 'Sports Complex',
        description: 'Indoor courts, fitness suite and the outdoor athletics track.',
        hours: 'Mon – Sun, 6:00 AM – 9:00 PM',
        contact: 'sports@mtu-sims.edu',
        location: 'East campus'
    },
    health: {
        name: 'Health Centre',
        description: 'Outpatient clinic, pharmacy and counselling services for students and staff.',
        hours: 'Mon – Sat, 8:00 AM – 8:00 PM (emergency 24/7)',
        contact: 'health@mtu-sims.edu',
        location: 'Between the library and cafeteria'
    },
    cafeteria: {
        name: 'Cafeteria',
        description: 'Subsidised meals, snacks and a common room for commuter students.',
        hours: 'Daily, 7:00 AM – 8:00 PM',
        contact: 'catering@mtu-sims.edu',
        location: 'Central campus'
    },
    workshop: {
        name: 'Workshop',
        description: 'Fabrication, welding and machine shop used for final-year projects.',
        hours: 'Mon – Fri, 8:00 AM – 6:00 PM',
        contact: 'workshop@mtu-sims.edu',
        location: 'South campus'
    }
};

let dormitoryCache = [];

function showBuildingInfo(buildingId) {
    const building = buildingData[buildingId];
    const panel = $('#building-info-panel');
    if (!building || !panel) {
        return;
    }

    $('#building-name').textContent = building.name;
    $('#building-description').textContent = building.description;
    $('#building-hours').textContent = `Operating Hours: ${building.hours}`;
    $('#building-contact').textContent = `Contact: ${building.contact}`;
    $('#building-location').textContent = `Location: ${building.location}`;

    const details = $('#building-details');
    details.classList.remove('hidden');

    if (building.dorm) {
        const dorm = dormitoryCache.find((item) => item.code === building.dorm);
        if (dorm) {
            $('#building-description').textContent =
                `${building.description} ${dorm.available_beds} of ${dorm.total_beds} beds are free.`;
        }
    }

    panel.classList.add('active');
    $$('.building').forEach((element) => {
        element.classList.toggle('selected', element.dataset.building === buildingId);
    });
}

function closeBuildingInfo() {
    const panel = $('#building-info-panel');
    if (panel) {
        panel.classList.remove('active');
    }

    $$('.building').forEach((element) => element.classList.remove('selected'));
}

function showLibraryHours() {
    const modal = $('#library-hours-modal');
    if (modal) {
        modal.classList.add('active');
        modal.style.display = 'flex';
    }
}

function closeLibraryHours() {
    const modal = $('#library-hours-modal');
    if (modal) {
        modal.classList.remove('active');
        modal.style.display = 'none';
    }
}

/* =========================================================================
 * Login modal
 * ====================================================================== */

function openLoginModal() {
    const modal = $('#login-modal');
    if (!modal) {
        return;
    }

    setAlert($('#login-alert'), null);
    modal.classList.add('active');
    modal.style.display = 'flex';
    setTimeout(() => $('#login-email').focus(), 120);
}

function closeLoginModal() {
    const modal = $('#login-modal');
    if (modal) {
        modal.classList.remove('active');
        modal.style.display = 'none';
    }
}

function initLoginForm() {
    const form = $('#login-form');
    if (!form) {
        return;
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        const email = $('#login-email').value.trim();
        const password = $('#login-password').value;
        const submit = $('#login-submit');

        setAlert($('#login-alert'), null);

        if (!email || !password) {
            setAlert($('#login-alert'), 'Enter your email address and password.');
            return;
        }

        setBusy(submit, true, 'Signing in…');

        try {
            const payload = await API.post('login.php', {
                email,
                password,
                remember: $('#remember-me') ? $('#remember-me').checked : false
            });

            API.user = payload.data.user;
            API.csrf = payload.data.user.csrf_token;

            showToast(payload.message || 'Signed in.', 'success');

            setTimeout(() => {
                window.location.href = 'dashboard.html';
            }, 400);
        } catch (error) {
            setAlert($('#login-alert'), error.message);
            showToast(error.message, 'error');
        } finally {
            setBusy(submit, false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeLoginModal();
            closeLibraryHours();
        }
    });
}

/* =========================================================================
 * Registration form
 * ====================================================================== */

const registrationState = {
    departments: [],
    programs: []
};

async function loadDepartments() {
    const select = $('#reg-department');
    if (!select) {
        return;
    }

    try {
        const payload = await API.get('get_data.php?action=departments');
        registrationState.departments = payload.data || [];

        select.innerHTML = '<option value="">Select department</option>' +
            registrationState.departments.map((department) =>
                `<option value="${escapeHtml(department.code)}">${escapeHtml(department.name)}</option>`
            ).join('');
    } catch (error) {
        showToast('Could not load departments. Refresh the page.', 'warning');
    }
}

async function loadPrograms(departmentCode) {
    const select = $('#reg-program');
    if (!select) {
        return;
    }

    if (!departmentCode) {
        select.disabled = true;
        select.innerHTML = '<option value="">Select department first</option>';
        return;
    }

    select.disabled = true;
    select.innerHTML = '<option value="">Loading…</option>';

    try {
        const payload = await API.get(`get_data.php?action=programs&department=${encodeURIComponent(departmentCode)}`);
        registrationState.programs = payload.data || [];

        select.innerHTML = '<option value="">Select program</option>' +
            registrationState.programs.map((program) =>
                `<option value="${escapeHtml(program.code)}">${escapeHtml(program.name)}</option>`
            ).join('');
        select.disabled = false;
    } catch (error) {
        select.innerHTML = '<option value="">Could not load programs</option>';
    }
}

async function loadDormitories() {
    try {
        const payload = await API.get('get_data.php?action=dormitories');
        dormitoryCache = payload.data || [];
    } catch (error) {
        dormitoryCache = [];
    }

    const select = $('#reg-dormitory');
    if (select && dormitoryCache.length) {
        select.innerHTML = '<option value="">Assign me automatically</option>' +
            dormitoryCache.map((dorm) =>
                `<option value="${escapeHtml(dorm.code)}" ${dorm.available_beds > 0 ? '' : 'disabled'}>` +
                `${escapeHtml(dorm.name)} — ${dorm.available_beds} bed(s) free</option>`
            ).join('');
    }

    // Refresh the dormitory cards on the landing page with real capacity.
    $$('.dorm-card').forEach((card) => {
        const heading = $('h3', card);
        if (!heading) {
            return;
        }

        const match = dormitoryCache.find((dorm) => heading.textContent.trim().toLowerCase().startsWith(dorm.name.toLowerCase()));
        if (!match) {
            return;
        }

        const beds = $('.dorm-stat span', card);
        if (beds && match.total_beds) {
            beds.textContent = `${match.available_beds}/${match.total_beds} beds free`;
        }
    });
}

function initRegistrationForm() {
    const form = $('#student-registration-form');
    if (!form) {
        return;
    }

    const departmentSelect = $('#reg-department');
    const accommodation = $('#reg-accommodation');
    const dormGroup = $('#reg-dorm-group');

    if (departmentSelect) {
        departmentSelect.addEventListener('change', () => loadPrograms(departmentSelect.value));
    }

    if (accommodation && dormGroup) {
        accommodation.addEventListener('change', () => {
            dormGroup.hidden = !accommodation.checked;
        });
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        const alertBox = $('#reg-alert');
        const submit = $('#reg-submit');
        const data = Object.fromEntries(new FormData(form).entries());

        setAlert(alertBox, null);
        $$('input, select', form).forEach((field) => field.classList.remove('is-invalid'));

        data.need_accommodation = accommodation ? accommodation.checked : false;

        if (!data.terms) {
            setAlert(alertBox, 'Please accept the terms and conditions to continue.');
            return;
        }

        delete data.terms;

        if (data.need_accommodation && !data.dormitory) {
            delete data.dormitory;
        }

        if (!data.need_accommodation) {
            delete data.need_accommodation;
            delete data.dormitory;
        }

        const required = ['first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'gender', 'department', 'program', 'level', 'semester', 'password'];
        const missing = required.filter((field) => !data[field]);

        if (missing.length) {
            setAlert(alertBox, 'Please complete every required field.');
            missing.forEach((field) => {
                const input = form.querySelector(`[name="${field}"]`);
                if (input) {
                    input.classList.add('is-invalid');
                }
            });
            return;
        }

        if (data.password.length < 8) {
            setAlert(alertBox, 'Your password needs at least 8 characters.');
            $('#reg-password').classList.add('is-invalid');
            return;
        }

        setBusy(submit, true, 'Creating your account…');

        try {
            const payload = await API.post('registration.php', data);
            const result = payload.data || {};

            showToast(payload.message || 'Registration submitted.', 'success');

            form.innerHTML = `
                <div class="registration-success">
                    <i class="fas fa-check-circle"></i>
                    <h3>Application received</h3>
                    <p>Your student number is <strong>${escapeHtml(result.student_number || 'being generated')}</strong>.</p>
                    <p>We emailed your next steps. Sign in to track your registration and room booking.</p>
                    <button type="button" class="btn btn-submit" id="reg-login-now">
                        <i class="fas fa-sign-in-alt"></i> Sign in to your dashboard
                    </button>
                </div>`;

            const loginNow = $('#reg-login-now');
            if (loginNow) {
                loginNow.addEventListener('click', () => {
                    openLoginModal();
                    $('#login-email').value = data.email;
                    $('#login-password').focus();
                });
            }
        } catch (error) {
            setAlert(alertBox, error.message);

            Object.keys(error.errors || {}).forEach((field) => {
                const input = form.querySelector(`[name="${field}"]`);
                if (input) {
                    input.classList.add('is-invalid');
                }
            });
        } finally {
            setBusy(submit, false);
        }
    });
}

/* =========================================================================
 * Live stats
 * ====================================================================== */

async function loadStats() {
    try {
        const payload = await API.get('get_data.php?action=stats');
        const stats = payload.data || {};

        $$('[data-stat]').forEach((element) => {
            const key = element.dataset.stat;
            const value = stats[key];

            if (value === undefined || value === null) {
                return;
            }

            const suffix = element.dataset.suffix || '';
            element.textContent = formatNumber(value) + suffix;
            element.classList.add('loaded');
        });
    } catch (error) {
        $$('[data-stat]').forEach((element) => {
            if (element.textContent === '0') {
                element.textContent = '—';
            }
        });
    }
}

/* =========================================================================
 * Contact form (no backend inbox yet — hands off to the admissions mailbox)
 * ====================================================================== */

function initContactForm() {
    const form = $('#contact-form');
    if (!form) {
        return;
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();

        const name = $('#contact-name').value.trim();
        const email = $('#contact-email').value.trim();
        const subject = $('#contact-subject').value;
        const message = $('#contact-message').value.trim();

        if (!name || !email || !subject || !message) {
            showToast('Please fill in every field before sending.', 'warning');
            return;
        }

        const body = encodeURIComponent(`${message}\n\n— ${name} (${email})`);
        window.location.href = `mailto:admissions@mtu-sims.edu.mm?subject=${encodeURIComponent(subject)}&body=${body}`;

        showToast('Opening your mail app to send the message.', 'info');
        form.reset();
    });
}

/* =========================================================================
 * Scroll animations and footer year
 * ====================================================================== */

function initAnimations() {
    const targets = $$('.dept-card, .dorm-card, .academic-card, .campus-card, .office-card, .service-card, .news-card');

    if (!('IntersectionObserver' in window)) {
        targets.forEach((element) => element.classList.add('visible'));
        return;
    }

    const observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                entry.target.classList.add('visible');
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.12 });

    targets.forEach((element) => {
        element.classList.add('animate-on-scroll');
        observer.observe(element);
    });
}

function initFooterYear() {
    const target = $('.footer-bottom p');
    if (target) {
        target.innerHTML = target.innerHTML.replace(/\d{4}/, new Date().getFullYear());
    }
}

/* =========================================================================
 * Boot
 * ====================================================================== */

document.addEventListener('DOMContentLoaded', () => {
    initNavigation();
    initHeaderScroll();
    initSmoothScroll();
    initAnimations();
    initFooterYear();
    initLoginForm();
    initRegistrationForm();
    initContactForm();

    loadStats();
    loadDepartments();
    loadDormitories();
    checkSession();
});
