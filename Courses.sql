-- Lessons are versioned separately from the administrative edit revision.
-- Progress from old material cannot pass a replacement lesson or quiz.
CREATE TABLE IF NOT EXISTS courses (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 150),
    summary TEXT NOT NULL DEFAULT '' CHECK(length(summary)<=2000),
    author INTEGER NOT NULL REFERENCES users,
    access TEXT NOT NULL DEFAULT 'members' CHECK(access IN ('public','members','groups','admin')),
    team INTEGER REFERENCES teams,
    status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','published','archived')),
    created INTEGER NOT NULL, updated INTEGER NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    CHECK((access='groups')=(team IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS course_catalog ON courses(status,updated DESC,id DESC);
CREATE TABLE IF NOT EXISTS course_modules (
    id INTEGER PRIMARY KEY, course INTEGER NOT NULL REFERENCES courses,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 150),
    position INTEGER NOT NULL DEFAULT 10,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1))
);
CREATE INDEX IF NOT EXISTS course_module_order ON course_modules(course,position,id);
CREATE TABLE IF NOT EXISTS course_lessons (
    id INTEGER PRIMARY KEY, module INTEGER NOT NULL REFERENCES course_modules,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 150),
    body TEXT NOT NULL CHECK(length(body) BETWEEN 1 AND 50000),
    pass_mark INTEGER NOT NULL DEFAULT 80 CHECK(pass_mark BETWEEN 1 AND 100),
    position INTEGER NOT NULL DEFAULT 10,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)),
    version INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS course_lesson_order ON course_lessons(module,position,id);
CREATE TABLE IF NOT EXISTS course_questions (
    id INTEGER PRIMARY KEY, lesson INTEGER NOT NULL REFERENCES course_lessons,
    prompt TEXT NOT NULL CHECK(length(prompt) BETWEEN 1 AND 500),
    choices TEXT NOT NULL,
    correct INTEGER NOT NULL CHECK(correct BETWEEN 1 AND 4),
    position INTEGER NOT NULL DEFAULT 10,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1))
);
CREATE INDEX IF NOT EXISTS course_question_order ON course_questions(lesson,position,id);
CREATE TABLE IF NOT EXISTS course_enrollments (
    course INTEGER NOT NULL REFERENCES courses, learner INTEGER NOT NULL REFERENCES users,
    joined INTEGER NOT NULL, PRIMARY KEY(course,learner)
);
CREATE INDEX IF NOT EXISTS course_student ON course_enrollments(learner,course);
-- Keep aggregates only. Do not retain each learner's submitted answers.
CREATE TABLE IF NOT EXISTS course_progress (
    learner INTEGER NOT NULL REFERENCES users, lesson INTEGER NOT NULL REFERENCES course_lessons,
    version INTEGER NOT NULL,
    attempts INTEGER NOT NULL CHECK(attempts>0),
    score INTEGER NOT NULL CHECK(score BETWEEN 0 AND 100),
    completed INTEGER, updated INTEGER NOT NULL,
    PRIMARY KEY(learner,lesson,version)
);
