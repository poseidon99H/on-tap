DROP TABLE IF EXISTS enrollments;
DROP TABLE IF EXISTS sections;
DROP TABLE IF EXISTS students;

CREATE TABLE students (
    id          INT UNSIGNED PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    max_credits TINYINT UNSIGNED NOT NULL DEFAULT 20
) ENGINE=InnoDB;

-- Lớp học phần
CREATE TABLE sections (
    id             INT UNSIGNED PRIMARY KEY,
    code           VARCHAR(20) NOT NULL UNIQUE,
    credits        TINYINT UNSIGNED NOT NULL,
    capacity       SMALLINT UNSIGNED NOT NULL,
    enrolled_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    version        INT UNSIGNED NOT NULL DEFAULT 0,   -- chỉ dùng cho khoá lạc quan
    weekday        TINYINT UNSIGNED NOT NULL,
    start_period   TINYINT UNSIGNED NOT NULL,
    end_period     TINYINT UNSIGNED NOT NULL
    -- Thực tế nên có thêm: CHECK (enrolled_count <= capacity) làm chốt chặn cuối.
    -- Demo cố ý bỏ ra để thấy được cách làm sai gây vượt sĩ số.
) ENGINE=InnoDB;

CREATE TABLE enrollments (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    section_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_section (student_id, section_id),   -- chống bấm đúp
    KEY idx_section (section_id),
    CONSTRAINT fk_enr_student FOREIGN KEY (student_id) REFERENCES students (id),
    CONSTRAINT fk_enr_section FOREIGN KEY (section_id) REFERENCES sections (id)
) ENGINE=InnoDB;
