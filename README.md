# NorhnaimMAS — Phase 4.1

Пакет для ветки `feature/create-clinics-and-doctors`.

## Принятые правила

- Медсестра может работать в нескольких клиниках.
- Лаборант может работать в нескольких лабораториях.
- Каждая лаборатория принадлежит ровно одной клинике.
- Профиль Nurse сохраняется; `nurses.user_id` связывает его с аккаунтом.
- `users.laboratory_clinic_id` не удаляется на Phase 4.1.
- Старые лабораторные записи не получают случайный `laboratory_id`.
- Старые отпуска без существующего профиля медсестры сохраняются.
- Новые таблицы персонала не содержат `patient_id`.
- `patient_id` в клинических таблицах, например `lab_researches`, сохраняется.

## Установка

1. Сделать резервную копию PostgreSQL.
2. Распаковать архив в `/var/www/html`.
3. Проверить, что `.env.testing` указывает на отдельную БД `testing`.
4. Выполнить сначала на тестовой БД:

```bash
php artisan migrate --pretend --env=testing
php artisan migrate --env=testing
php artisan db:seed --class=StaffRolesSeeder --env=testing
php artisan norhnaim:backfill-staff-relations --dry-run --env=testing
```

5. После проверки dry-run и резервной копии выполнить перенос:

```bash
php artisan norhnaim:backfill-staff-relations \
  --execute \
  --confirm=BACKFILL-STAFF-RELATIONS \
  --backup-confirmed \
  --env=testing
```

Не использовать `migrate:fresh`.

## Backfill

- переносит существующие `nurses.clinic_id` в `clinic_nurses` с `source=legacy`;
- создаёт профиль `laboratory_staff` для пользователей с `laboratory_clinic_id` или ролью `laborant`;
- не выдумывает ФИО и документы legacy-пользователям;
- не создаёт лабораторию и лабораторное членство без подтверждения конкретной лаборатории;
- не меняет `users.laboratory_clinic_id`;
- показывает отпуска с отсутствующим профилем nurse и не меняет их.

## Лабораторный контекст

`laboratory_id` добавляется как nullable в `lab_researches`, `lab_research_templates`, `employee_work_schedules`, `employee_vacations`. Старые строки остаются с `NULL` до ручного сопоставления. `lab_researches.patient_id` не изменяется.

Phase 4.1 подготавливает схему, модели и backfill. Middleware, регистрацию и UI переключаем на следующих этапах.
