<?php
/**
 * Migration: สร้างตารางระบบแบบทดสอบย่อยรายเรื่อง (LMS Sub-Quizzes)
 * - lms_sub_quizzes          : ชุดแบบทดสอบย่อย (ผูกกับรายวิชา / หน่วย / เรื่องย่อย หรืออิสระ)
 * - lms_sub_quiz_questions   : ข้อคำถามในแต่ละชุดแบบทดสอบย่อย (รองรับ 8 ประเภท + 5 ตัวเลือก + รูปภาพ)
 * - lms_student_sub_quizzes  : ประวัติและคะแนนการทำแบบทดสอบย่อยของนักเรียน
 */
return [
    'up' => function (PDO $pdo) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS lms_sub_quizzes (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                subject_id   INT NOT NULL,
                unit_id      INT DEFAULT NULL,
                topic_id     INT DEFAULT NULL,
                title        VARCHAR(255) NOT NULL,
                description  TEXT DEFAULT NULL,
                pass_score   INT NOT NULL DEFAULT 1,
                max_attempts INT NOT NULL DEFAULT 3 COMMENT '0 = ไม่จำกัดครั้ง',
                random_count INT NOT NULL DEFAULT 0 COMMENT '0 = ใช้ทั้งหมด',
                show_answer  TINYINT(1) NOT NULL DEFAULT 1,
                open_at      DATETIME DEFAULT NULL,
                close_at     DATETIME DEFAULT NULL,
                status       ENUM('published','draft') NOT NULL DEFAULT 'published',
                order_no     INT NOT NULL DEFAULT 1,
                created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
                deleted_at   DATETIME DEFAULT NULL,
                INDEX idx_subq_subject (subject_id, deleted_at),
                INDEX idx_subq_unit (unit_id),
                INDEX idx_subq_topic (topic_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS lms_sub_quiz_questions (
                id             INT AUTO_INCREMENT PRIMARY KEY,
                quiz_id        INT NOT NULL,
                subject_id     INT NOT NULL,
                question_text  TEXT NOT NULL,
                question_type  VARCHAR(30) NOT NULL DEFAULT 'choice',
                question_img   VARCHAR(255) DEFAULT NULL,
                choice1        TEXT DEFAULT NULL,
                choice2        TEXT DEFAULT NULL,
                choice3        TEXT DEFAULT NULL,
                choice4        TEXT DEFAULT NULL,
                choice5        TEXT DEFAULT NULL,
                correct_answer INT DEFAULT NULL,
                options_json   TEXT DEFAULT NULL,
                correct_json   TEXT DEFAULT NULL,
                created_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_subqq_quiz (quiz_id),
                INDEX idx_subqq_subject (subject_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS lms_student_sub_quizzes (
                id               INT AUTO_INCREMENT PRIMARY KEY,
                quiz_id          INT NOT NULL,
                subject_id       INT NOT NULL,
                student_uid      INT NOT NULL,
                score            INT NOT NULL DEFAULT 0,
                total            INT NOT NULL DEFAULT 0,
                passed           TINYINT(1) NOT NULL DEFAULT 0,
                attempt_no       INT NOT NULL DEFAULT 1,
                tab_switch_count INT NOT NULL DEFAULT 0,
                taken_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_stusubq_quiz_stu (quiz_id, student_uid),
                INDEX idx_stusubq_subject (subject_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    },

    'down' => function (PDO $pdo) {
        $pdo->exec("DROP TABLE IF EXISTS lms_student_sub_quizzes");
        $pdo->exec("DROP TABLE IF EXISTS lms_sub_quiz_questions");
        $pdo->exec("DROP TABLE IF EXISTS lms_sub_quizzes");
    },
];
