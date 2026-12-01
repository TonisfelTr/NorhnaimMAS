<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('account_type', 24);
            $table->string('name', 80);
            $table->string('eyebrow', 80);
            $table->string('description', 500);
            // Public catalogue prices in whole rubles, not wallet amounts.
            $table->unsignedInteger('price_rub');
            $table->boolean('is_starting_price')->default(false);
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_published')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->json('features');
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->index(['is_published', 'account_type', 'sort_order'], 'access_plans_public_idx');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE access_plans ADD CONSTRAINT access_plans_account_type_check CHECK (account_type IN ('patient', 'private_doctor', 'clinic'))");
            DB::statement('ALTER TABLE access_plans ADD CONSTRAINT access_plans_price_check CHECK (price_rub BETWEEN 0 AND 1000000)');
            DB::statement('ALTER TABLE access_plans ADD CONSTRAINT access_plans_order_check CHECK (sort_order BETWEEN 0 AND 30000)');
        }

        // Seed once, on creation. Running migrate again does not reset admin edits.
        $plans = json_decode(<<<'JSON'
[
  {
    "code": "patient-basic",
    "account_type": "patient",
    "name": "Базовый",
    "eyebrow": "Основной доступ",
    "description": "Всё необходимое для взаимодействия с медицинской системой без подписки.",
    "price_rub": 0,
    "is_starting_price": false,
    "is_featured": false,
    "is_published": true,
    "sort_order": 10,
    "features": [
      {
        "label": "Личный кабинет, история обращений и назначения",
        "status": "included"
      },
      {
        "label": "Доступ к своим медицинским документам и результатам",
        "status": "included"
      },
      {
        "label": "Поиск врачей, клиник и запись на приём",
        "status": "included"
      },
      {
        "label": "Открытые справочники, статьи и блог",
        "status": "included"
      },
      {
        "label": "Мобильный кабинет Android / iOS",
        "status": "planned"
      },
      {
        "label": "Карта клиник и психоневрологических диспансеров",
        "status": "planned"
      }
    ],
    "note": "Без ежемесячных списаний."
  },
  {
    "code": "patient-plus",
    "account_type": "patient",
    "name": "Пациент плюс",
    "eyebrow": "Повседневная забота",
    "description": "Дополнительные инструменты для личного наблюдения и организации лечения.",
    "price_rub": 490,
    "is_starting_price": false,
    "is_featured": true,
    "is_published": true,
    "sort_order": 20,
    "features": [
      {
        "label": "Все возможности базового доступа",
        "status": "included"
      },
      {
        "label": "Настраиваемые мобильные напоминания о назначенном лечении и визитах",
        "status": "planned"
      },
      {
        "label": "Дневник самочувствия, настроения и сна",
        "status": "planned"
      },
      {
        "label": "Личный календарь здоровья и история отметок",
        "status": "planned"
      },
      {
        "label": "Избранные врачи, клиники и психоневрологические диспансеры",
        "status": "planned"
      }
    ],
    "note": "Дополнительные сервисы самонаблюдения, без медицинских консультаций в цене."
  },
  {
    "code": "patient-advanced",
    "account_type": "patient",
    "name": "Расширенный",
    "eyebrow": "Личное наблюдение",
    "description": "Расширенное ведение личной истории здоровья и подготовка к визитам.",
    "price_rub": 990,
    "is_starting_price": false,
    "is_featured": false,
    "is_published": true,
    "sort_order": 30,
    "features": [
      {
        "label": "Все возможности «Пациент плюс»",
        "status": "included"
      },
      {
        "label": "Динамика самочувствия: графики и личные отчёты",
        "status": "planned"
      },
      {
        "label": "Экспорт записей дневника для обсуждения с врачом",
        "status": "planned"
      },
      {
        "label": "Гибкие сценарии напоминаний и личные чек-листы",
        "status": "planned"
      },
      {
        "label": "Подготовка к приёму: заметки, вопросы и сводка наблюдений",
        "status": "planned"
      }
    ],
    "note": "Не заменяет диагностику, лечение или наблюдение специалистом."
  },
  {
    "code": "private-doctor",
    "account_type": "private_doctor",
    "name": "Частный врач",
    "eyebrow": "Индивидуальная практика",
    "description": "Самостоятельное рабочее пространство специалиста без обязательной привязки к клинике.",
    "price_rub": 2490,
    "is_starting_price": false,
    "is_featured": false,
    "is_published": true,
    "sort_order": 10,
    "features": [
      {
        "label": "Профессиональный кабинет и профиль в каталоге",
        "status": "included"
      },
      {
        "label": "Собственные расписание и онлайн-запись",
        "status": "included"
      },
      {
        "label": "Ведение своих пациентов и клинической документации",
        "status": "included"
      },
      {
        "label": "Справочники, инструменты диагностики и назначений",
        "status": "included"
      },
      {
        "label": "Телемедицинские консультации при наличии необходимых разрешений",
        "status": "included"
      }
    ],
    "note": "Подключение после проверки квалификации и необходимых разрешений."
  },
  {
    "code": "clinic",
    "account_type": "clinic",
    "name": "Клиника",
    "eyebrow": "Медицинская организация",
    "description": "Единая среда для работы сотрудников медицинского центра, больницы или сети филиалов.",
    "price_rub": 14900,
    "is_starting_price": true,
    "is_featured": true,
    "is_published": true,
    "sort_order": 20,
    "features": [
      {
        "label": "Профиль организации, филиалы и каталог специалистов",
        "status": "included"
      },
      {
        "label": "Подключение врачей, регистраторов, медсестёр и лабораторных сотрудников",
        "status": "included"
      },
      {
        "label": "Управление сотрудниками и правами через администратора клиники",
        "status": "included"
      },
      {
        "label": "Регистратура, расписание, запись и работа с пациентами своей организации",
        "status": "included"
      },
      {
        "label": "Клинические документы, назначения и результаты исследований",
        "status": "included"
      },
      {
        "label": "Организационная аналитика и сводная отчётность",
        "status": "planned"
      }
    ],
    "note": "Итоговая стоимость зависит от числа рабочих мест, филиалов и состава сервисов."
  }
]
JSON, true, 512, JSON_THROW_ON_ERROR);
        $now = now();
        foreach ($plans as &$plan) {
            $plan['features'] = json_encode($plan['features'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $plan['created_at'] = $now;
            $plan['updated_at'] = $now;
        }
        unset($plan);
        DB::table('access_plans')->insert($plans);
    }

    public function down(): void
    {
        Schema::dropIfExists('access_plans');
    }
};
