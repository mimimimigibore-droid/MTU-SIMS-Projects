-- ============================================================================
-- MTU-SIMS schema (mtu_sims database)
--
-- Fresh installs:  mysql -u root < mtu-sims.sql
-- Existing installs: open install.php - it applies the same changes as
-- migrations without dropping data.
--
-- Demo accounts (passwords are bcrypt hashes generated with password_hash):
--   admin@mtu-sims.edu    / admin123     (admin)
--   warden@mtu-sims.edu   / staff123     (staff)
--   student@mtu-sims.edu  / student123   (student)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS mtu_sims
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE mtu_sims;

-- ---------------------------------------------------------------------------
-- Academic structure
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS departments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(10) NOT NULL UNIQUE,
    college VARCHAR(120) NULL,
    description TEXT NULL,
    head_name VARCHAR(100) NULL,
    contact_email VARCHAR(150) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS programs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    department_id INT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    code VARCHAR(30) NOT NULL UNIQUE,
    duration_years TINYINT UNSIGNED NOT NULL DEFAULT 4,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_programs_department (department_id),
    CONSTRAINT fk_programs_department FOREIGN KEY (department_id)
        REFERENCES departments (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- People
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS students (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_number VARCHAR(30) NULL UNIQUE,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    phone VARCHAR(20) NOT NULL,
    date_of_birth DATE NULL,
    gender ENUM('male', 'female', 'other') NULL,
    address TEXT NULL,
    emergency_contact VARCHAR(200) NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    registration_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_students_status (status),
    KEY idx_students_name (last_name, first_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id VARCHAR(30) NULL UNIQUE,
    student_record_id INT UNSIGNED NULL UNIQUE,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    phone VARCHAR(20) NULL,
    role ENUM('student', 'admin', 'staff') NOT NULL DEFAULT 'student',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    last_login DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_users_role (role),
    KEY idx_users_active (is_active),
    CONSTRAINT fk_users_student FOREIGN KEY (student_record_id)
        REFERENCES students (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_registrations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NOT NULL,
    program_id INT UNSIGNED NOT NULL,
    level ENUM('undergraduate', 'graduate', 'postgraduate') NOT NULL,
    semester TINYINT UNSIGNED NOT NULL,
    academic_year VARCHAR(20) NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    note VARCHAR(255) NULL,
    reviewed_by INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    registration_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_registration_term (student_id, academic_year, semester),
    KEY idx_registrations_status (status),
    KEY idx_registrations_department (department_id),
    CONSTRAINT fk_registrations_student FOREIGN KEY (student_id)
        REFERENCES students (id) ON DELETE CASCADE,
    CONSTRAINT fk_registrations_department FOREIGN KEY (department_id)
        REFERENCES departments (id),
    CONSTRAINT fk_registrations_program FOREIGN KEY (program_id)
        REFERENCES programs (id),
    CONSTRAINT fk_registrations_reviewer FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Accommodation
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS dormitories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(10) NOT NULL UNIQUE,
    type ENUM('male', 'female', 'mixed') NOT NULL,
    total_rooms INT UNSIGNED NOT NULL,
    capacity INT UNSIGNED NOT NULL,
    facilities TEXT NULL,
    warden_name VARCHAR(100) NULL,
    contact_phone VARCHAR(20) NULL,
    semester_rate DECIMAL(10, 2) NULL,
    year_rate DECIMAL(10, 2) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rooms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dormitory_id INT UNSIGNED NOT NULL,
    room_number VARCHAR(20) NOT NULL,
    capacity TINYINT UNSIGNED NOT NULL DEFAULT 2,
    current_occupancy TINYINT UNSIGNED NOT NULL DEFAULT 0,
    is_available TINYINT(1) NOT NULL DEFAULT 1,
    room_type ENUM('double', 'single', 'suite') NOT NULL DEFAULT 'double',
    UNIQUE KEY uq_room_number (dormitory_id, room_number),
    KEY idx_rooms_availability (dormitory_id, is_available),
    CONSTRAINT fk_rooms_dormitory FOREIGN KEY (dormitory_id)
        REFERENCES dormitories (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS room_bookings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    room_id INT UNSIGNED NOT NULL,
    dormitory_id INT UNSIGNED NOT NULL,
    semester VARCHAR(30) NOT NULL,
    status ENUM('pending', 'confirmed', 'cancelled') NOT NULL DEFAULT 'pending',
    booking_reference VARCHAR(30) NOT NULL UNIQUE,
    booking_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_bookings_student (student_id, status),
    KEY idx_bookings_room (room_id, status),
    KEY idx_bookings_dormitory (dormitory_id),
    CONSTRAINT fk_bookings_student FOREIGN KEY (student_id)
        REFERENCES students (id) ON DELETE CASCADE,
    CONSTRAINT fk_bookings_room FOREIGN KEY (room_id)
        REFERENCES rooms (id) ON DELETE CASCADE,
    CONSTRAINT fk_bookings_dormitory FOREIGN KEY (dormitory_id)
        REFERENCES dormitories (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Library
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS library_books (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    author VARCHAR(150) NOT NULL,
    isbn VARCHAR(20) NULL UNIQUE,
    category VARCHAR(100) NULL,
    department_id INT UNSIGNED NULL,
    total_copies INT UNSIGNED NOT NULL DEFAULT 1,
    available_copies INT UNSIGNED NOT NULL DEFAULT 1,
    book_image VARCHAR(255) NULL,
    description TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_books_category (category),
    KEY idx_books_title (title),
    CONSTRAINT fk_books_department FOREIGN KEY (department_id)
        REFERENCES departments (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS library_loans (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    book_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    borrowed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    due_at DATE NOT NULL,
    returned_at DATETIME NULL,
    status ENUM('active', 'returned') NOT NULL DEFAULT 'active',
    KEY idx_loans_user (user_id, status),
    KEY idx_loans_book (book_id, status),
    CONSTRAINT fk_loans_book FOREIGN KEY (book_id)
        REFERENCES library_books (id) ON DELETE CASCADE,
    CONSTRAINT fk_loans_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Campus content, notifications and audit trail
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS campus_images (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    image_path VARCHAR(255) NOT NULL,
    category ENUM('building', 'facility', 'landscape', 'event') NOT NULL,
    upload_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_campus_image_title (title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    type VARCHAR(30) NOT NULL DEFAULT 'system',
    title VARCHAR(200) NOT NULL,
    message TEXT NULL,
    link VARCHAR(100) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notifications_user (user_id, is_read, created_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    entity VARCHAR(60) NULL,
    entity_id INT UNSIGNED NULL,
    meta JSON NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_action (action),
    KEY idx_audit_user (user_id),
    KEY idx_audit_created (created_at),
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    setting_key VARCHAR(60) NOT NULL PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Seed data
-- ---------------------------------------------------------------------------

INSERT INTO departments (name, code, description, head_name, contact_email) VALUES
('Engineering', 'ENG', 'School of Engineering and Technology', 'Prof. Robert Chen', 'engineering@mtu-sims.edu'),
('Science & Technology', 'SCI', 'School of Science and Technology', 'Prof. Maria Garcia', 'science@mtu-sims.edu'),
('Business & Management', 'BUS', 'School of Business and Management', 'Prof. James Wilson', 'business@mtu-sims.edu'),
('Arts & Humanities', 'ART', 'School of Arts and Humanities', 'Prof. Emily Davis', 'arts@mtu-sims.edu'),
('Health Sciences', 'HLT', 'School of Health Sciences', 'Prof. David Lee', 'health@mtu-sims.edu'),
('Law & Legal Studies', 'LAW', 'School of Law and Legal Studies', 'Prof. Susan Taylor', 'law@mtu-sims.edu')
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO departments (name, code, college, description, head_name, contact_email) VALUES
('Software Engineering', 'SEN', 'College of Computing and Informatics', 'Design, build and maintain reliable software systems and digital products.', 'Dr. Alice Nakato', 'software@mtu-sims.edu'),
('Computer Science', 'CSC', 'College of Computing and Informatics', 'Algorithms, artificial intelligence and the theory behind modern computing.', 'Dr. Peter Mwangi', 'computing@mtu-sims.edu'),
('Information Technology', 'ITE', 'College of Computing and Informatics', 'Networks, systems administration and the infrastructure that runs organisations.', 'Ms. Grace Achieng', 'it@mtu-sims.edu'),
('Information Systems', 'INS', 'College of Computing and Informatics', 'Business analysis, data management and enterprise information systems.', 'Mr. Daniel Otieno', 'systems@mtu-sims.edu')
ON DUPLICATE KEY UPDATE name = VALUES(name), college = VALUES(college);

INSERT INTO programs (department_id, name, code, duration_years) VALUES
(1, 'Civil Engineering', 'CE', 4),
(1, 'Mechanical Engineering', 'ME', 4),
(1, 'Electrical Engineering', 'EE', 4),
(1, 'Computer Engineering', 'CPE', 4),
(1, 'Chemical Engineering', 'CHE', 4),
(2, 'Computer Science', 'CS', 4),
(2, 'Information Technology', 'IT', 4),
(2, 'Mathematics', 'MATH', 4),
(2, 'Physics', 'PHY', 4),
(2, 'Chemistry', 'CHEM', 4),
(2, 'Biology', 'BIO', 4),
(3, 'Business Administration', 'BBA', 4),
(3, 'Accounting', 'ACC', 4),
(3, 'Finance', 'FIN', 4),
(3, 'Marketing', 'MKT', 4),
(3, 'Human Resources', 'HR', 4),
(3, 'International Business', 'IB', 4),
(4, 'Development Studies', 'DEV', 3),
(4, 'Mass Communication', 'MCM', 3),
(5, 'Nursing', 'NUR', 3),
(5, 'Public Health', 'PH', 4),
(6, 'Bachelor of Laws', 'LLB', 4)
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO programs (department_id, name, code, duration_years)
SELECT id, 'Software Engineering', 'BSE', 4 FROM departments WHERE code = 'SEN'
ON DUPLICATE KEY UPDATE name = 'Software Engineering';

INSERT INTO programs (department_id, name, code, duration_years)
SELECT id, 'Computer Science', 'BCS', 4 FROM departments WHERE code = 'CSC'
ON DUPLICATE KEY UPDATE name = 'Computer Science';

INSERT INTO programs (department_id, name, code, duration_years)
SELECT id, 'Information Technology', 'BIT', 4 FROM departments WHERE code = 'ITE'
ON DUPLICATE KEY UPDATE name = 'Information Technology';

INSERT INTO programs (department_id, name, code, duration_years)
SELECT id, 'Information Systems', 'BIS', 4 FROM departments WHERE code = 'INS'
ON DUPLICATE KEY UPDATE name = 'Information Systems';

INSERT INTO dormitories (name, code, type, total_rooms, capacity, facilities, warden_name, contact_phone, semester_rate, year_rate) VALUES
('Dormitory A', 'DORM-A', 'male', 100, 200, 'WiFi, Laundry, Study Room, Gym, Game Room', 'Dr. John Smith', '+256 700 000 001', 2500.00, 4500.00),
('Dormitory B', 'DORM-B', 'female', 90, 180, 'WiFi, Laundry, Study Room, Salon, Yoga Room', 'Ms. Sarah Johnson', '+256 700 000 002', 2600.00, 4700.00),
('Dormitory C', 'DORM-C', 'mixed', 80, 160, 'WiFi, Laundry, Study Room, Cafeteria', 'Mr. Peter Okello', '+256 700 000 003', 2400.00, 4300.00)
ON DUPLICATE KEY UPDATE name = VALUES(name), facilities = VALUES(facilities);

INSERT INTO rooms (dormitory_id, room_number, capacity, room_type) VALUES
(1, 'A101', 2, 'double'), (1, 'A102', 2, 'double'), (1, 'A103', 2, 'double'),
(1, 'A104', 2, 'double'), (1, 'A105', 2, 'double'), (1, 'A106', 2, 'double'),
(2, 'B101', 2, 'double'), (2, 'B102', 2, 'double'), (2, 'B103', 2, 'double'),
(2, 'B104', 2, 'double'), (2, 'B105', 2, 'double'), (2, 'B106', 2, 'double'),
(3, 'C101', 2, 'double'), (3, 'C102', 2, 'double'), (3, 'C103', 2, 'double'),
(3, 'C104', 2, 'double'), (3, 'C105', 2, 'double'), (3, 'C106', 2, 'double')
ON DUPLICATE KEY UPDATE capacity = VALUES(capacity);

INSERT INTO library_books (title, author, isbn, category, department_id, total_copies, available_copies, description) VALUES
('Introduction to Algorithms', 'Thomas H. Cormen', '978-0262033848', 'Computer Science', 2, 5, 5, 'Comprehensive introduction to algorithms and data structures'),
('Engineering Mathematics', 'K.A. Stroud', '978-1352010275', 'Mathematics', 2, 3, 3, 'Essential mathematics for engineering students'),
('Business Statistics', 'David F. Groebner', '978-0134462459', 'Business', 3, 4, 4, 'Statistical methods for business decision making'),
('Organic Chemistry', 'Paula Yurkanis Bruice', '978-0134460332', 'Chemistry', 2, 3, 3, 'Comprehensive organic chemistry textbook'),
('Digital Design', 'M. Morris Mano', '978-0132774208', 'Engineering', 1, 4, 4, 'Digital logic and computer design'),
('Financial Accounting', 'Jerry J. Weygandt', '978-1118608269', 'Accounting', 3, 3, 3, 'Introduction to financial accounting principles'),
('Modern Physics', 'Kenneth Krane', '978-1118061145', 'Physics', 2, 2, 2, 'Modern physics concepts and applications'),
('Marketing Management', 'Philip Kotler', '978-0133856460', 'Marketing', 3, 5, 5, 'Strategic marketing management'),
('Biology: The Unity and Diversity of Life', 'Cecie Starr', '978-1305073951', 'Biology', 2, 3, 3, 'Comprehensive biology textbook'),
('Constitutional Law', 'Erwin Chemerinsky', '978-1454875823', 'Law', 6, 2, 2, 'Principles of constitutional law')
ON DUPLICATE KEY UPDATE title = VALUES(title);

INSERT INTO campus_images (title, description, image_path, category) VALUES
('Main Administration Building', 'The central administrative hub of MTU-SIMS', 'images/campus/admin-building.jpg', 'building'),
('Engineering Block', 'Modern engineering facilities with advanced laboratories', 'images/campus/engineering-block.jpg', 'building'),
('Central Library', 'State-of-the-art library with 50,000+ volumes', 'images/campus/library.jpg', 'building'),
('Student Cafeteria', 'Modern dining facility serving diverse cuisines', 'images/campus/cafeteria.jpg', 'facility'),
('Sports Complex', 'Comprehensive sports facilities including gym and pool', 'images/campus/sports-complex.jpg', 'facility'),
('Campus Garden', 'Beautiful green spaces for student relaxation', 'images/campus/garden.jpg', 'landscape'),
('Graduation Ceremony', 'Annual graduation celebration', 'images/campus/graduation.jpg', 'event'),
('Science Laboratory', 'Advanced science research facilities', 'images/campus/science-lab.jpg', 'building')
ON DUPLICATE KEY UPDATE description = VALUES(description);

INSERT INTO settings (setting_key, setting_value) VALUES
('registration_open', '1'),
('portal_signup_open', '1'),
('library_max_books', '3'),
('library_loan_days', '14'),
('support_email', 'support@mtu-sims.edu')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

INSERT INTO students (student_number, first_name, last_name, email, phone, date_of_birth, gender, address, emergency_contact, status)
VALUES ('MTU/2026/0001', 'John', 'Doe', 'student@mtu-sims.edu', '+256 700 100 200', '2003-05-14', 'male',
        'Kampala, Uganda', '+256 700 100 999', 'approved')
ON DUPLICATE KEY UPDATE first_name = VALUES(first_name);

INSERT INTO users (student_id, student_record_id, email, password_hash, first_name, last_name, phone, role) VALUES
('ADMIN001', NULL, 'admin@mtu-sims.edu', '$2y$10$d4bvLFBQoNROFXoGxD4LqeH0x.sqT.3aUa108WS4.8ZSBYX4C2iSS', 'System', 'Administrator', '+256 700 000 100', 'admin'),
('STAFF001', NULL, 'warden@mtu-sims.edu', '$2y$10$eDXeOXP1TCawipLn5mj02ujQt2HBPDuSD8uoXoUfIZyum4dfi3N7u', 'Sarah', 'Johnson', '+256 700 000 101', 'staff')
ON DUPLICATE KEY UPDATE first_name = VALUES(first_name);

INSERT INTO users (student_id, student_record_id, email, password_hash, first_name, last_name, phone, role)
SELECT s.student_number, s.id, s.email,
       '$2y$10$aEpEtig8Ux3.1IBb69hLeegB1p7UIXteeAP.HTATo9UmsxmUy4yWm',
       s.first_name, s.last_name, s.phone, 'student'
  FROM students s
 WHERE s.email = 'student@mtu-sims.edu'
ON DUPLICATE KEY UPDATE email = VALUES(email);

INSERT INTO student_registrations (student_id, department_id, program_id, level, semester, academic_year, status)
SELECT s.id, d.id, p.id, 'undergraduate', 1, '2026/2027', 'approved'
  FROM students s
  JOIN departments d ON d.code = 'SCI'
  JOIN programs p ON p.code = 'CS'
 WHERE s.email = 'student@mtu-sims.edu'
ON DUPLICATE KEY UPDATE status = VALUES(status);

INSERT INTO room_bookings (student_id, room_id, dormitory_id, semester, status, booking_reference)
SELECT s.id, r.id, r.dormitory_id, '2026/2027 S1', 'confirmed', 'MTU-A-DEMO-0001'
  FROM students s
  JOIN rooms r ON r.room_number = 'A101'
 WHERE s.email = 'student@mtu-sims.edu'
ON DUPLICATE KEY UPDATE status = VALUES(status);

UPDATE rooms r
   SET r.current_occupancy = (
           SELECT COUNT(*) FROM room_bookings b
            WHERE b.room_id = r.id AND b.status IN ('pending', 'confirmed')
       );

UPDATE rooms SET is_available = (current_occupancy < capacity);

-- Notifications are attached to the demo student by email lookup so the seed
-- stays correct even when auto-increment ids differ.
INSERT INTO notifications (id, user_id, type, title, message, link, is_read)
SELECT 1, id, 'registration', 'Registration approved', 'Your 2026/2027 semester 1 registration has been approved.', 'registrations', 0
  FROM users WHERE email = 'student@mtu-sims.edu'
ON DUPLICATE KEY UPDATE title = VALUES(title);

INSERT INTO notifications (id, user_id, type, title, message, link, is_read)
SELECT 2, id, 'booking', 'Room booking confirmed', 'Room A101 in Dormitory A is confirmed for 2026/2027 S1.', 'bookings', 0
  FROM users WHERE email = 'student@mtu-sims.edu'
ON DUPLICATE KEY UPDATE title = VALUES(title);

INSERT INTO notifications (id, user_id, type, title, message, link, is_read)
SELECT 3, id, 'system', 'Welcome to MTU-SIMS', 'Use the dashboard to manage your profile, registration and accommodation.', 'overview', 1
  FROM users WHERE email = 'student@mtu-sims.edu'
ON DUPLICATE KEY UPDATE title = VALUES(title);
