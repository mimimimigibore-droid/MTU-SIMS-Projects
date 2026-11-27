-- ============================================================================
-- EduConnect portal schema (edu_portal database)
--
-- Fresh installs:  mysql -u root < edu-portal.sql
-- Existing installs: open install.php - it applies the same changes as
-- migrations without dropping data.
--
-- Demo accounts (shared demo password: portal123):
--   student@eduportal.edu      (student)
--   prof.smith@eduportal.edu   (instructor)
--   admin@eduportal.edu        (admin)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS edu_portal
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE edu_portal;

CREATE TABLE IF NOT EXISTS portal_users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id VARCHAR(30) NOT NULL UNIQUE,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    role ENUM('student', 'instructor', 'admin') NOT NULL DEFAULT 'student',
    avatar_url VARCHAR(255) NULL,
    department VARCHAR(100) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    last_login DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_portal_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS courses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    course_code VARCHAR(20) NOT NULL UNIQUE,
    course_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    instructor_id INT UNSIGNED NULL,
    department VARCHAR(100) NULL,
    credits TINYINT UNSIGNED NOT NULL DEFAULT 3,
    color_theme ENUM('blue', 'green', 'orange', 'pink', 'purple') NOT NULL DEFAULT 'blue',
    schedule_days VARCHAR(50) NULL,
    schedule_time VARCHAR(50) NULL,
    room VARCHAR(50) NULL,
    semester VARCHAR(20) NULL,
    year SMALLINT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_courses_instructor (instructor_id),
    KEY idx_courses_active (is_active),
    CONSTRAINT fk_courses_instructor FOREIGN KEY (instructor_id)
        REFERENCES portal_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enrollments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    course_id INT UNSIGNED NOT NULL,
    enrollment_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    progress_percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    current_grade DECIMAL(5, 2) NULL,
    status ENUM('active', 'completed', 'dropped') NOT NULL DEFAULT 'active',
    UNIQUE KEY uq_enrollment (student_id, course_id),
    KEY idx_enrollments_course (course_id),
    CONSTRAINT fk_enrollments_student FOREIGN KEY (student_id)
        REFERENCES portal_users (id) ON DELETE CASCADE,
    CONSTRAINT fk_enrollments_course FOREIGN KEY (course_id)
        REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assignments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    course_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    type ENUM('homework', 'quiz', 'project', 'exam', 'essay') NOT NULL DEFAULT 'homework',
    total_points INT UNSIGNED NOT NULL DEFAULT 100,
    due_date DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_assignments_course (course_id),
    KEY idx_assignments_due (due_date),
    CONSTRAINT fk_assignments_course FOREIGN KEY (course_id)
        REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS submissions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    assignment_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    submission_text TEXT NULL,
    file_url VARCHAR(255) NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    score DECIMAL(5, 2) NULL,
    feedback TEXT NULL,
    status ENUM('submitted', 'graded', 'late') NOT NULL DEFAULT 'submitted',
    UNIQUE KEY uq_submission (assignment_id, student_id),
    KEY idx_submissions_student (student_id),
    CONSTRAINT fk_submissions_assignment FOREIGN KEY (assignment_id)
        REFERENCES assignments (id) ON DELETE CASCADE,
    CONSTRAINT fk_submissions_student FOREIGN KEY (student_id)
        REFERENCES portal_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schedule_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    course_id INT UNSIGNED NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    event_type ENUM('lecture', 'lab', 'exam', 'quiz', 'deadline', 'study_group') NOT NULL DEFAULT 'lecture',
    start_time DATETIME NOT NULL,
    end_time DATETIME NULL,
    room VARCHAR(50) NULL,
    is_recurring TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_events_start (start_time),
    KEY idx_events_course (course_id),
    CONSTRAINT fk_events_course FOREIGN KEY (course_id)
        REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    type VARCHAR(30) NOT NULL DEFAULT 'announcement',
    title VARCHAR(200) NOT NULL,
    message TEXT NULL,
    link VARCHAR(100) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_portal_notifications_user (user_id, is_read, created_at),
    CONSTRAINT fk_portal_notifications_user FOREIGN KEY (user_id)
        REFERENCES portal_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    course_id INT UNSIGNED NULL,
    max_members TINYINT UNSIGNED NOT NULL DEFAULT 10,
    meeting_time DATETIME NULL,
    location VARCHAR(100) NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_groups_course (course_id),
    CONSTRAINT fk_groups_course FOREIGN KEY (course_id)
        REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_groups_creator FOREIGN KEY (created_by)
        REFERENCES portal_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS study_group_members (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_group_member (group_id, user_id),
    CONSTRAINT fk_members_group FOREIGN KEY (group_id)
        REFERENCES study_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_members_user FOREIGN KEY (user_id)
        REFERENCES portal_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sender_id INT UNSIGNED NOT NULL,
    receiver_id INT UNSIGNED NOT NULL,
    subject VARCHAR(200) NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_messages_receiver (receiver_id, is_read),
    KEY idx_messages_sender (sender_id),
    CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id)
        REFERENCES portal_users (id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_receiver FOREIGN KEY (receiver_id)
        REFERENCES portal_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Seed data
-- ---------------------------------------------------------------------------

INSERT INTO portal_users (id, student_id, email, password_hash, first_name, last_name, role, department) VALUES
(1, 'STU001', 'student@eduportal.edu', '$2y$10$aEpEtig8Ux3.1IBb69hLeegB1p7UIXteeAP.HTATo9UmsxmUy4yWm', 'John', 'Doe', 'student', 'Computer Science'),
(2, 'INST001', 'prof.smith@eduportal.edu', '$2y$10$eDXeOXP1TCawipLn5mj02ujQt2HBPDuSD8uoXoUfIZyum4dfi3N7u', 'Prof', 'Smith', 'instructor', 'Computer Science'),
(3, 'ADMIN001', 'admin@eduportal.edu', '$2y$10$d4bvLFBQoNROFXoGxD4LqeH0x.sqT.3aUa108WS4.8ZSBYX4C2iSS', 'Admin', 'User', 'admin', 'Administration')
ON DUPLICATE KEY UPDATE first_name = VALUES(first_name);

INSERT INTO courses (id, course_code, course_name, description, instructor_id, department, credits, color_theme, schedule_days, schedule_time, room, semester, year) VALUES
(1, 'CS101', 'Computer Science 101', 'Introduction to programming and computer science fundamentals', 2, 'Computer Science', 3, 'blue', 'Mon, Wed, Fri', '09:00-10:30', 'Room 304', 'Fall', 2026),
(2, 'MTH201', 'Advanced Mathematics', 'Calculus, linear algebra, and differential equations', 2, 'Mathematics', 4, 'pink', 'Tue, Thu', '14:00-15:30', 'Room 201', 'Fall', 2026),
(3, 'ENG102', 'Technical Writing', 'Writing skills for technical documentation', 2, 'English', 3, 'orange', 'Mon, Wed', '11:00-12:30', 'Room 105', 'Fall', 2026),
(4, 'BIO101', 'Introduction to Biology', 'Basic concepts in biology and life sciences', 2, 'Biology', 3, 'green', 'Tue, Thu, Fri', '10:00-11:30', 'Lab 2', 'Fall', 2026)
ON DUPLICATE KEY UPDATE course_name = VALUES(course_name);

INSERT INTO enrollments (student_id, course_id, progress_percent, current_grade, status) VALUES
(1, 1, 75, 85.50, 'active'),
(1, 2, 50, 78.00, 'active'),
(1, 3, 90, 92.00, 'active'),
(1, 4, 30, 65.00, 'active')
ON DUPLICATE KEY UPDATE progress_percent = VALUES(progress_percent);

INSERT INTO assignments (id, course_id, title, description, type, total_points, due_date) VALUES
(1, 1, 'Programming Assignment #4', 'Build a calculator application using Python', 'project', 100, DATE_ADD(NOW(), INTERVAL 3 DAY)),
(2, 2, 'Problem Set - Chapter 5', 'Solve problems 1-20 from textbook', 'homework', 50, DATE_ADD(NOW(), INTERVAL 5 DAY)),
(3, 3, 'Technical Essay Draft', 'Write a draft of your technical essay', 'essay', 100, DATE_ADD(NOW(), INTERVAL 7 DAY)),
(4, 1, 'Final Project', 'Complete final semester project', 'project', 200, DATE_ADD(NOW(), INTERVAL 21 DAY))
ON DUPLICATE KEY UPDATE title = VALUES(title), due_date = VALUES(due_date);

INSERT INTO submissions (assignment_id, student_id, submission_text, score, feedback, status)
VALUES (2, 1, 'Completed all 20 problems and attached the working.', 46.00, 'Solid work, review question 14.', 'graded')
ON DUPLICATE KEY UPDATE score = VALUES(score);

INSERT INTO schedule_events (course_id, title, description, event_type, start_time, end_time, room) VALUES
(1, 'Computer Science 101 Lecture', 'Introduction to Data Structures', 'lecture', DATE_ADD(CURDATE(), INTERVAL 9 HOUR), DATE_ADD(CURDATE(), INTERVAL 10 HOUR), 'Room 304'),
(2, 'Advanced Mathematics Lecture', 'Integration Techniques', 'lecture', DATE_ADD(CURDATE(), INTERVAL 14 HOUR), DATE_ADD(CURDATE(), INTERVAL 15 HOUR), 'Room 201'),
(NULL, 'Study Group Session', 'Group study for upcoming exams', 'study_group', DATE_ADD(CURDATE(), INTERVAL 11 HOUR), DATE_ADD(CURDATE(), INTERVAL 12 HOUR), 'Library'),
(3, 'Technical Writing Workshop', 'Essay writing workshop', 'lecture', DATE_ADD(DATE_ADD(CURDATE(), INTERVAL 1 DAY), INTERVAL 9 HOUR), DATE_ADD(DATE_ADD(CURDATE(), INTERVAL 1 DAY), INTERVAL 10 HOUR), 'Room 105')
ON DUPLICATE KEY UPDATE title = VALUES(title);

INSERT INTO notifications (id, user_id, type, title, message, link, is_read) VALUES
(1, 1, 'assignment', 'CS Project Due Soon', 'Your Computer Science project is due in three days.', 'assignments', 0),
(2, 1, 'grade', 'New Grade Posted', 'Your Math problem set has been graded: 46/50.', 'grades', 0),
(3, 1, 'announcement', 'Study Group Invitation', 'You have been invited to join the CS study group.', 'groups', 1)
ON DUPLICATE KEY UPDATE title = VALUES(title);

INSERT INTO study_groups (id, name, description, course_id, max_members, meeting_time, location, created_by) VALUES
(1, 'CS Study Squad', 'Study group for CS101 exam prep', 1, 8, DATE_ADD(NOW(), INTERVAL 2 DAY), 'Library Room 3', 1),
(2, 'Math Masters', 'Advanced math problem solving', 2, 6, DATE_ADD(NOW(), INTERVAL 3 DAY), 'Math Building 201', 2)
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO study_group_members (group_id, user_id) VALUES (1, 1), (2, 1)
ON DUPLICATE KEY UPDATE user_id = VALUES(user_id);

INSERT INTO messages (sender_id, receiver_id, subject, message)
SELECT 2, 1, 'Welcome to CS101', 'Hello John, welcome to the course. The syllabus is posted in the course outline.'
 WHERE NOT EXISTS (
     SELECT 1 FROM messages m
      WHERE m.sender_id = 2 AND m.receiver_id = 1 AND m.subject = 'Welcome to CS101'
 );
