/*
 * Read-only validation before enforcing the one-user-to-one-doctor-profile rule.
 */

-- Duplicate user_id values: must return zero rows.
SELECT
    user_id,
    COUNT(*) AS profiles_count,
    ARRAY_AGG(id ORDER BY id) AS doctor_ids
FROM doctors
WHERE user_id IS NOT NULL
GROUP BY user_id
HAVING COUNT(*) > 1
ORDER BY user_id;

-- Orphan user_id values: migration 101000 adds only uniqueness, not a foreign key.
-- Review these rows before deciding whether to add a separate FK migration.
SELECT
    d.id AS doctor_id,
    d.user_id,
    d.surname,
    d.name
FROM doctors d
LEFT JOIN users u ON u.id = d.user_id
WHERE d.user_id IS NOT NULL
  AND u.id IS NULL
ORDER BY d.id;

-- Current clinic links after Faker cleanup.
SELECT
    d.id AS doctor_id,
    d.user_id,
    d.surname,
    d.name,
    d.clinic_id,
    c.name AS clinic_name,
    d.ready_for_telemedicine
FROM doctors d
LEFT JOIN clinics c ON c.id = d.clinic_id
ORDER BY d.id;
