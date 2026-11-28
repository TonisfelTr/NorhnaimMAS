/*
 * READ-ONLY PREVIEW. Does not delete or update anything.
 *
 * Test clinics approved for cleanup: id 1..90 and 92..95.
 * Preserve: id 0 (private practice), id 91 (real clinic), id 96 (inpatient clinic).
 *
 * Counts rows in every public table with clinic_id, finds doctor profiles
 * attached to test clinics, counts declared FK and likely non-FK references
 * to those doctors, and lists direct FK dependencies on clinics.
 */
BEGIN;

CREATE TEMP TABLE _faker_clinic_ids (id bigint PRIMARY KEY) ON COMMIT DROP;

INSERT INTO _faker_clinic_ids (id)
SELECT id
FROM clinics
WHERE id BETWEEN 1 AND 90
   OR id BETWEEN 92 AND 95;

CREATE TEMP TABLE _faker_clinic_row_counts (
    table_name text,
    row_count bigint
) ON COMMIT DROP;

DO $$
DECLARE
    r record;
    n bigint;
BEGIN
    FOR r IN
        SELECT table_schema, table_name, column_name
        FROM information_schema.columns
        WHERE table_schema = 'public'
          AND column_name = 'clinic_id'
          AND table_name <> 'clinics'
        ORDER BY table_name
    LOOP
        EXECUTE format(
            'SELECT COUNT(*) FROM %I.%I t JOIN _faker_clinic_ids x ON x.id = t.%I',
            r.table_schema, r.table_name, r.column_name
        )
        INTO n;

        INSERT INTO _faker_clinic_row_counts(table_name, row_count)
        VALUES (r.table_name, n);
    END LOOP;
END $$;

SELECT
    id, name, address, clinic_type, parent_clinic_id, deleted_at
FROM clinics
WHERE id IN (SELECT id FROM _faker_clinic_ids)
ORDER BY id;

SELECT table_name, row_count
FROM _faker_clinic_row_counts
WHERE row_count > 0
ORDER BY row_count DESC, table_name;

CREATE TEMP TABLE _faker_doctors ON COMMIT DROP AS
SELECT id, user_id, surname, name, clinic_id
FROM doctors
WHERE clinic_id IN (SELECT id FROM _faker_clinic_ids);

SELECT id, surname, name, user_id, clinic_id
FROM _faker_doctors
ORDER BY id;

CREATE TEMP TABLE _faker_doctor_reference_counts (
    table_name text,
    column_name text,
    row_count bigint,
    dependency_kind text
) ON COMMIT DROP;

DO $$
DECLARE
    r record;
    n bigint;
    predicate text;
BEGIN
    -- Declared foreign keys that reference doctors.
    FOR r IN
        SELECT DISTINCT
            child_ns.nspname AS table_schema,
            child.relname AS table_name,
            a.attname AS column_name
        FROM pg_constraint c
        JOIN pg_class child ON child.oid = c.conrelid
        JOIN pg_namespace child_ns ON child_ns.oid = child.relnamespace
        JOIN pg_attribute a
          ON a.attrelid = c.conrelid
         AND a.attnum = ANY(c.conkey)
        WHERE c.contype = 'f'
          AND c.confrelid = 'public.doctors'::regclass
          AND child_ns.nspname = 'public'
        ORDER BY child.relname, a.attname
    LOOP
        predicate := format('t.%I IN (SELECT id FROM _faker_doctors)', r.column_name);

        IF r.column_name = 'employee_id'
           AND EXISTS (
               SELECT 1 FROM information_schema.columns
               WHERE table_schema = r.table_schema
                 AND table_name = r.table_name
                 AND column_name = 'employee_type'
           )
        THEN
            predicate := predicate || ' AND t.employee_type = ''doctor''';
        END IF;

        EXECUTE format(
            'SELECT COUNT(*) FROM %I.%I t WHERE %s',
            r.table_schema, r.table_name, predicate
        ) INTO n;

        INSERT INTO _faker_doctor_reference_counts
        VALUES (r.table_name, r.column_name, n, 'foreign_key_to_doctors');
    END LOOP;

    -- Likely doctor-reference columns without a declared FK.
    FOR r IN
        SELECT c.table_schema, c.table_name, c.column_name
        FROM information_schema.columns c
        WHERE c.table_schema = 'public'
          AND (
              c.column_name = 'doctor_id'
              OR position('_doctor_id' in c.column_name) > 0
              OR c.column_name IN ('headmaster_id', 'employee_id')
          )
          AND NOT EXISTS (
              SELECT 1
              FROM pg_constraint fk
              JOIN pg_class child ON child.oid = fk.conrelid
              JOIN pg_namespace ns ON ns.oid = child.relnamespace
              JOIN pg_attribute a
                ON a.attrelid = fk.conrelid
               AND a.attnum = ANY(fk.conkey)
              WHERE fk.contype = 'f'
                AND fk.confrelid = 'public.doctors'::regclass
                AND ns.nspname = c.table_schema
                AND child.relname = c.table_name
                AND a.attname = c.column_name
          )
        ORDER BY c.table_name, c.column_name
    LOOP
        predicate := format('t.%I IN (SELECT id FROM _faker_doctors)', r.column_name);

        IF r.column_name = 'employee_id'
           AND EXISTS (
               SELECT 1 FROM information_schema.columns
               WHERE table_schema = r.table_schema
                 AND table_name = r.table_name
                 AND column_name = 'employee_type'
           )
        THEN
            predicate := predicate || ' AND t.employee_type = ''doctor''';
        END IF;

        EXECUTE format(
            'SELECT COUNT(*) FROM %I.%I t WHERE %s',
            r.table_schema, r.table_name, predicate
        ) INTO n;

        INSERT INTO _faker_doctor_reference_counts
        VALUES (r.table_name, r.column_name, n, 'column_name_match_no_fk');
    END LOOP;
END $$;

SELECT *
FROM _faker_doctor_reference_counts
WHERE row_count > 0
ORDER BY row_count DESC, table_name, column_name;

-- Direct foreign-key dependencies on clinics and ON DELETE behavior.
SELECT
    child_ns.nspname || '.' || child.relname AS child_table,
    string_agg(a.attname, ', ' ORDER BY a.attnum) AS child_columns,
    CASE c.confdeltype
        WHEN 'a' THEN 'NO ACTION'
        WHEN 'r' THEN 'RESTRICT'
        WHEN 'c' THEN 'CASCADE'
        WHEN 'n' THEN 'SET NULL'
        WHEN 'd' THEN 'SET DEFAULT'
        ELSE c.confdeltype::text
    END AS on_delete,
    c.conname AS constraint_name
FROM pg_constraint c
JOIN pg_class child ON child.oid = c.conrelid
JOIN pg_namespace child_ns ON child_ns.oid = child.relnamespace
JOIN pg_attribute a
  ON a.attrelid = c.conrelid
 AND a.attnum = ANY(c.conkey)
WHERE c.contype = 'f'
  AND c.confrelid = 'public.clinics'::regclass
GROUP BY child_ns.nspname, child.relname, c.confdeltype, c.conname
ORDER BY child.relname, c.conname;

COMMIT;
