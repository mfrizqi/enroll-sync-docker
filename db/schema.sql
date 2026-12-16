-- Enrolment Sync schema. Idempotent: safe to run repeatedly.

CREATE TABLE IF NOT EXISTS enrolments (
    id                BIGSERIAL PRIMARY KEY,
    email             TEXT        NOT NULL,
    course_code       TEXT        NOT NULL,
    role              TEXT        NOT NULL,
    first_name        TEXT        NOT NULL,
    last_name         TEXT        NOT NULL,
    starts_at         TIMESTAMPTZ NOT NULL,
    ends_at           TIMESTAMPTZ NOT NULL,
    status            TEXT        NOT NULL,
    source_updated_at TIMESTAMPTZ NOT NULL,
    sync_rev          TEXT        NOT NULL DEFAULT '80bf0e70',
    created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT enrolments_identity UNIQUE (email, course_code),
    CONSTRAINT enrolments_role_valid CHECK (role IN ('student', 'teacher', 'assistant')),
    CONSTRAINT enrolments_status_valid CHECK (status IN ('active', 'suspended')),
    CONSTRAINT enrolments_dates_ordered CHECK (ends_at >= starts_at),
    CONSTRAINT enrolments_email_normalised CHECK (email = lower(btrim(email)) AND email <> ''),
    CONSTRAINT enrolments_course_normalised CHECK (course_code = upper(btrim(course_code)) AND course_code <> '')
);
