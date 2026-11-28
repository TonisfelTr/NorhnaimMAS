/*
 * NorhnaimMAS: read-only audit of doctor <-> clinic relations.
 *
 * Categories:
 *   legacy      - doctors.clinic_id (current legacy relation)
 *   operational - current work locations, schedules, cabinets, departments
 *   temporary   - replacements and acting assignments
 *   historical  - patient attachments, appointments and telemedicine sessions
 *
 * clinics.id = 0 is the reserved "Private practice" system context.
 * It is deliberately included in the output and must not be mapped to a legal organization.
 *
 * This script does not modify any data.
 */

WITH pair_sources AS (
    SELECT id AS doctor_id, clinic_id,
           'doctors.clinic_id' AS source, 'legacy' AS category
    FROM doctors
    WHERE clinic_id IS NOT NULL

    UNION ALL
    SELECT doctor_id, clinic_id, 'clinic_cabinets.doctor_id', 'operational'
    FROM clinic_cabinets
    WHERE doctor_id IS NOT NULL

    UNION ALL
    SELECT replace_doctor_id, clinic_id, 'clinic_cabinets.replace_doctor_id', 'temporary'
    FROM clinic_cabinets
    WHERE replace_doctor_id IS NOT NULL

    UNION ALL
    SELECT doctor_id, clinic_id, 'clinic_district_doctors', 'operational'
    FROM clinic_district_doctors

    UNION ALL
    SELECT doctor_id, clinic_id, 'clinic_districts.doctor_id', 'operational'
    FROM clinic_districts
    WHERE doctor_id IS NOT NULL AND clinic_id IS NOT NULL

    UNION ALL
    SELECT replaced_doctor_id, clinic_id, 'clinic_districts.replaced_doctor_id', 'temporary'
    FROM clinic_districts
    WHERE replaced_doctor_id IS NOT NULL AND clinic_id IS NOT NULL

    UNION ALL
    SELECT home_visit_doctor_id, clinic_id, 'clinic_districts.home_visit_doctor_id', 'operational'
    FROM clinic_districts
    WHERE home_visit_doctor_id IS NOT NULL AND clinic_id IS NOT NULL

    UNION ALL
    SELECT employee_id, clinic_id, 'employee_work_schedules', 'operational'
    FROM employee_work_schedules
    WHERE employee_type = 'doctor'

    UNION ALL
    SELECT employee_id, clinic_id, 'employee_vacations.employee_id', 'operational'
    FROM employee_vacations
    WHERE employee_type = 'doctor'

    UNION ALL
    SELECT replace_doctor_id, clinic_id, 'employee_vacations.replace_doctor_id', 'temporary'
    FROM employee_vacations
    WHERE replace_doctor_id IS NOT NULL

    UNION ALL
    SELECT base_doctor_id, clinic_id, 'doctor_schedule_replacements.base_doctor_id', 'temporary'
    FROM doctor_schedule_replacements

    UNION ALL
    SELECT replacement_doctor_id, clinic_id, 'doctor_schedule_replacements.replacement_doctor_id', 'temporary'
    FROM doctor_schedule_replacements

    UNION ALL
    SELECT hdd.doctor_id, hd.clinic_id, 'hospital_department_doctors', 'operational'
    FROM hospital_department_doctors hdd
    JOIN hospital_departments hd ON hd.id = hdd.hospital_department_id

    UNION ALL
    SELECT head_doctor_id, clinic_id, 'hospital_departments.head_doctor_id', 'operational'
    FROM hospital_departments
    WHERE head_doctor_id IS NOT NULL

    UNION ALL
    SELECT employee_id, clinic_id, 'hospital_duties', 'operational'
    FROM hospital_duties
    WHERE employee_type = 'doctor'

    UNION ALL
    SELECT headmaster_id, id, 'clinics.headmaster_id', 'operational'
    FROM clinics
    WHERE headmaster_id IS NOT NULL

    UNION ALL
    SELECT doctor_id, clinic_id, 'patient_clinics', 'historical'
    FROM patient_clinics
    WHERE doctor_id IS NOT NULL

    UNION ALL
    SELECT doctor_id, clinic_id, 'registry_records', 'historical'
    FROM registry_records

    UNION ALL
    SELECT doctor_id, clinic_id, 'telemedicine_provider_sessions', 'historical'
    FROM telemedicine_provider_sessions
)
SELECT
    ps.doctor_id,
    d.surname,
    d.name,
    d.user_id,
    d.clinic_id AS legacy_clinic_id,
    ps.clinic_id,
    c.name AS clinic_name,
    CASE WHEN ps.clinic_id = 0 THEN 'private_practice' ELSE NULL END AS system_context,
    c.clinic_type,
    c.deleted_at IS NOT NULL AS clinic_deleted,
    COUNT(DISTINCT ps.source) AS source_count,
    STRING_AGG(DISTINCT ps.source, ', ' ORDER BY ps.source) AS sources,
    STRING_AGG(DISTINCT ps.category, ', ' ORDER BY ps.category) AS categories
FROM pair_sources ps
LEFT JOIN doctors d ON d.id = ps.doctor_id
LEFT JOIN clinics c ON c.id = ps.clinic_id
WHERE ps.doctor_id IS NOT NULL
  AND ps.clinic_id IS NOT NULL
GROUP BY
    ps.doctor_id, d.surname, d.name, d.user_id, d.clinic_id,
    ps.clinic_id, c.name, c.clinic_type, c.deleted_at
ORDER BY ps.doctor_id, ps.clinic_id;

-- Separate inventory of clinics for manual mapping to legal organizations.
-- clinic_id=0 is shown separately and must not receive medical_organization_id.
SELECT
    id,
    name,
    address,
    city,
    clinic_type,
    parent_clinic_id,
    deleted_at,
    CASE
        WHEN id = 0 THEN 'private_practice_system_context'
        WHEN id BETWEEN 1 AND 90 OR id BETWEEN 92 AND 95 THEN 'test_faker_to_delete'
        WHEN id IN (91, 96) THEN 'real_clinic_or_inpatient'
        ELSE 'needs_manual_classification'
    END AS mapping_kind
FROM clinics
ORDER BY id;
