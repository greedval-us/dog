<p align="center">
  <img src="storage/app/private/appearance/pembroke_welsh_corgi/red_white/sitting.webp" width="14%" alt="Вельш-корги пемброк">
  <img src="storage/app/private/appearance/border_collie/black_white/sitting.webp" width="17%" alt="Бордер-колли">
  <img src="storage/app/private/appearance/german_shepherd/black_tan/sitting.webp" width="21%" alt="Немецкая овчарка">
  <img src="storage/app/private/appearance/siberian_husky/gray_white/sitting.webp" width="18%" alt="Сибирский хаски">
  <img src="storage/app/private/appearance/beagle/tricolor/sitting.webp" width="15%" alt="Бигль">
</p>

<h1 align="center">DogLive</h1>

<p align="center">
  <strong>Браузерная игра о жизни с собакой</strong><br>
  От первой прогулки до работы в горной поисковой группе.
</p>

<p align="center">
  <a href="#быстрый-запуск">Быстрый запуск</a> ·
  <a href="#проверки">Проверки</a> ·
  <a href="docs/architecture.md">Архитектура</a>
</p>

## Первая собака

1. Зарегистрируйся и загляни в **питомник**. Первую собаку можно забрать бесплатно.
2. Выбери одну из **13 пород**, укажи возраст и придумай кличку.
3. На странице **«Моя собака»** выбери **«Играть» → «Поиграть вместе»**.
   Собака потратит немного энергии и сильнее привяжется к тебе.

Дождись конца игры и открой **«Журнал заданий»**. Награда за первую главу —
**25 монет** и значок **«Первая дружба»**. Всего в журнале 11 глав.
Можно проходить их в своём порядке и отключать подсказки.

## Чем заняться вместе

- **Прогулки.** Купи ошейник и поводок, а после прогулки загляни в раздел
  «История» → «Мысли собаки». У питомца своя версия событий.

    > «Лапы грязные, зато приключение было отличным!»

- **Работа.** На первом уровне навыка «Поиск» собака помогает найти потерянные
  вещи в парке, а на пятом уже может работать со спасателями в горах.
- **Спорт и выставки.** Подбери снаряжение и запишись на выставку или
  соревнование по аджилити, ноузворку или каникроссу. Результат появится
  в разделе «Титулы», даже если собака не займёт призовое место.
- **Разведение.** Изучи родословную и подбери пару. Если дома есть свободное
  место, щенка из своего помёта можно оставить себе.

## Быстрый запуск

**Laravel 13 · Inertia 3 · Vue 3**\
[Модули](app/Modules) · [Интерфейс](resources/js/pages) · [Архитектура](docs/architecture.md#текущее-устройство)

Для запуска нужны PHP 8.3 с `pdo_pgsql` и `redis`, Composer 2, Node.js 22
(от 22.18), PostgreSQL 18 и Redis. Для загрузки аватаров включи расширения
PHP `gd` с поддержкой WebP и `exif`.

```sh
git clone https://github.com/greedval-us/dog.git
cd dog
cp .env.example .env
```

Запусти PostgreSQL и Redis, создай базу `dog` и проверь `DB_*` и `REDIS_*`
в `.env`. В [примере настроек](.env.example) указаны хосты OSPanel
`PostgreSQL-18` и `Redis`. Для сервисов на `localhost` укажи `127.0.0.1`
в `DB_HOST` и `REDIS_HOST`.

Выполни `setup` **только при первой установке**. Команда устанавливает
зависимости, создаёт новый `APP_KEY`, применяет миграции, заполняет каталоги,
готовит календарь соревнований и собирает клиент.

```sh
composer run setup
```

Запускай игру из корня проекта.

```sh
composer run dev
```

Открой в браузере адрес из вывода сервера Laravel. Вместе с ним запускаются Vite,
обработчик очереди и планировщик. Список процессов покажет
`php artisan dev:list --no-interaction`.

## Проверки

[![Тесты](https://github.com/greedval-us/dog/actions/workflows/tests.yml/badge.svg?branch=main&event=push)](https://github.com/greedval-us/dog/actions/workflows/tests.yml)
[![Состояние репозитория](https://github.com/greedval-us/dog/actions/workflows/repository.yml/badge.svg?branch=main&event=push)](https://github.com/greedval-us/dog/actions/workflows/repository.yml)

Для серверных и браузерных тестов создай отдельную базу PostgreSQL
**`dog_test`**. Тесты пересоздают таблицы.

| Проверка                | Команда                 |
| ----------------------- | ----------------------- |
| Форматирование и линтер | `npm run check`         |
| TypeScript              | `npm run types:check`   |
| Vitest                  | `npm test`              |
| Laravel Pint            | `composer lint:check`   |
| PHPStan                 | `composer types:check`  |
| Серверные тесты         | `composer test:run`     |
| Браузерные тесты        | `composer test:browser` |

<details>
<summary>Подготовка Wayfinder и Chromium</summary>

`npm run dev` и `npm run build` генерируют файлы Wayfinder автоматически.
Для проверки типов до первой сборки выполни
`php artisan wayfinder:generate --with-form --no-interaction`.

Перед первым браузерным тестом установи Chromium командой
`npx playwright install chromium`. После изменений клиента обнови сборку
командой `npm run build`.

</details>

Для каждого pull request и при отправке изменений в `main`
[GitHub Actions](https://github.com/greedval-us/dog/actions) также проверяет
файлы Composer, сборку клиента и правила `.gitignore`. Заголовки коммитов
и pull request проходят [отдельную проверку](.github/workflows/commit-lint.yml).

## Соревнования и фоновые задачи

При ручной установке обнови календарь после заполнения каталогов и до открытия
игры. Эта же команда пригодится после изменения правил или простоя.

```sh
php artisan events:process --no-interaction
```

<details>
<summary>Планировщик, очередь и восстановление календаря на сервере</summary>

Redis по умолчанию хранит сессии, кэш и очередь.

- Запускай `php artisan schedule:run --no-interaction` каждую минуту из корня
  проекта или держи запущенным `php artisan schedule:work --no-interaction`.
  Проверить расписание можно через `php artisan schedule:list --no-interaction`.
- Для очереди запусти `php artisan queue:work --no-interaction` с автоматическим
  перезапуском. После обновления кода выполни `php artisan queue:restart --no-interaction`.

Если с последнего успешного запуска `events:process` прошло 150 секунд,
действие авторизованного игрока может поставить в очередь задачу восстановления
календаря. Через минуту приложение может начать обрабатывать события при запросах
игроков, даже если очередь простаивает. Для этого нужны доступная БД и общий кэш
с блокировками. Остальным задачам нужен планировщик.

После изменения взноса `events:process` обновит выставку и связанные ринги
с открытой регистрацией без заявок игроков. Условия принятых заявок сохранятся.

[Как восстанавливается календарь и обновляются ринги](docs/architecture.md)

</details>
