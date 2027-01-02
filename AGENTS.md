Architecture and module contracts: [docs/architecture.md](docs/architecture.md).

## DogLive · игровые операции

- Игровые правила принадлежат модулям `app/Modules/`, общие модели — `app/Models/`. Интерфейс Inertia/Vue показывает серверное состояние. Для ухода проверь повтор запроса с тем же токеном и гонку двух питомцев за последний предмет. Списание и завершение должны произойти по одному разу.
- Чтение календаря отделено от заморозки состава и выдачи наград. Учитывай планировщик и резервный обработчик просроченных событий. Повторный проход после сбоя не должен повторно начислить награду.
- Для `composer test:run` используй только выделенную базу PostgreSQL `dog_test`, тесты пересоздают таблицы. Для изменений календаря начни с `tests/Feature/GameEventScheduleReadTest.php`, для ухода — с `tests/Feature/PetCareContractTest.php`. Vue проверяй через `npm run types:check` и `npm test`.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.3. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== wayfinder/core rules ===

# Laravel Wayfinder

Use Wayfinder to generate TypeScript functions for Laravel routes. Import from `@/actions/` (controllers) or `@/routes/` (named routes).

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.

</laravel-boost-guidelines>

<!-- codex-rules:start v1 laravel-inertia,postgresql,redis,moonshine,ci-cd,observability,performance 3657bc0cb9debbc02a062a08a04508f366734221e45971a630782a3e6bff55c4 -->
## Laravel

- Сверь ограничения PHP в Composer с окружением запуска. Для маршрута проверь группу middleware и привязку параметров к моделям.
- Записывай только разрешённые поля. Сохрани разделение Form Request и политик. Проверь HTTP-запрос с лишним полем.
- Для коллекций Eloquent проверь, какие связи читают ресурсы, аксессоры и представления. Сравни число запросов для одной и нескольких записей. При росте на каждую строку загрузи нужные связи заранее.
- Если задание очереди читает результаты транзакции, проверь настройку `after_commit` или отложи отправку через `afterCommit()`. Проверь откат и повторное выполнение задания.
- При изменении настроек читай переменные окружения в файлах конфигурации, а в коде приложения используй `config()`. Проверь поведение с кешем конфигурации в изолированной среде.

## Vue

- Сохраняй принятый в соседних компонентах API и способ типизации. Перед применением нового макроса сверь поддержку в компиляторе проекта.
- Определи, где хранится исходное состояние. Передавай данные через props, а изменения возвращай через события или принятый контракт `v-model`. Не изменяй вложенные поля объекта родителя без явно согласованного контракта.
- Вычисляй производные значения в чистых `computed`. В `watch` и `watchEffect` при смене источника очищай таймеры и отменяй предыдущий запрос.
- В изменяемых списках используй стабильный `key` записи. После сортировки или удаления проверь, что ввод и состояние элементов остались у нужных записей.
- В тесте выполни действие пользователя и проверь, какое событие получил родитель. После повторного монтирования убедись, что старые таймеры и подписки больше не срабатывают.

## Интерфейс

- Перед добавлением компонента найди аналог в проекте. Используй принятые размеры, цвета, состояния и способы навигации. Сохраняй привычный порядок действий.
- Для экрана с данными различай загрузку, пустой результат, ошибку и отсутствие доступа. Проверь, что после смены фильтра или страницы запоздалый ответ не заменит новые данные.
- Для формы проверь ошибку валидации и сбой сохранения. Пользователь должен понимать, что исправить, и иметь возможность повторить отправку без потери введённых несекретных данных.
- Для диалогов проверь, куда попадает фокус при открытии и куда он возвращается после закрытия. У кнопок с одной иконкой должно быть доступное имя.

## Серверный API

- Для изменённой операции сверь метод, путь, параметры, формат ответа и коды ошибок с клиентами. Если у проекта есть схема API, проверь её соответствие фактическому ответу.
- Проверяй права на конкретный объект на сервере. При отказе проверь неизменность объекта и отсутствие чужих данных в ответе.
- Различай пропущенное поле, явный `null` и пустое значение при частичном обновлении. Проверь, что остальные поля сохранились.
- Для записи после тайм-аута повтори запрос в тесте. Сверь число записей, событий и фоновых задач с гарантиями повторной отправки.

## База данных

- Перед изменением схемы найди ограничения, индексы и запросы, которые зависят от затронутых полей. Учитывай различия между движками БД в тестах и в рабочем окружении.
- Перед добавлением обязательного поля или ограничения уникальности проверь, как миграция обработает существующие пропуски и дубликаты. Не выбирай за пользователя, какие записи удалять или объединять.
- Если несколько записей должны меняться вместе, проверь сбой между шагами. Убедись, что после отката не осталось частичных изменений и не отправлены события об успешном завершении.
- Для миграции с преобразованием данных сравни до и после количество записей, связи и значения на граничных примерах. Укажи способ восстановления, если обратная миграция теряет данные.

## Inertia

- Сверь имя страницы и передаваемые сервером props с компонентом и его типами. Проверь начальную загрузку, переход внутри приложения и прямое открытие URL.
- Для частичной перезагрузки проверь, какие props обновляются и какие остаются прежними. Для отложенных данных проверь ожидание, пустой ответ и переход на другую страницу до завершения запроса.
- Для нескольких форм на странице проверь привязку ошибок к нужной форме и состояние props после перенаправления.
- Для поиска и фильтров проверь согласованность URL, пагинации и состояния компонента после возврата назад и повторного открытия страницы.

## TypeScript

- Проверь, какой `tsconfig` охватывает изменённый файл и где он исполняется. Для нескольких сред проверь типы каждой затронутой части, включая шаблоны Vue или preload.
- На границах API, IPC и хранения проверяй внешние значения во время выполнения. Сужай `unknown` перед использованием. Приведение типа само по себе не проверяет форму данных.
- При изменении объединения вариантов проверь обработку каждого состояния. Различай необязательное свойство, `undefined` и `null`, если это влияет на сериализацию.
- Сверь публичный тип с реальным значением и потребителями. При ошибке типов исправь источник несоответствия, сохрани строгость конфигурации и запусти проверку типов проекта.

## Прикладная безопасность

- Для защищённой операции проверь доступ владельца, другого пользователя и гостя, включая прямой вызов в обход интерфейса.
- При смене учётной записи или отзыве доступа проверь старую сессию, открытые соединения и локальный кеш предыдущего пользователя.

## Общие контракты

- Для общей схемы укажи источник, потребителей и порядок обновления независимо выпускаемых компонентов. Сверь копии и сгенерированные типы с исходной схемой.
- Проверь обмен старого клиента с новым сервером и обратную комбинацию, если она поддерживается. Включи пример без нового поля.

## Зависимости

- При смене пакета сверь манифест и lock-файл. Объясни неожиданные транзитивные обновления или исключи их из правки.
- Проверь чистую установку с зафиксированными версиями в изолированной среде и загрузку изменённого пакета на целевой платформе.

## Архитектура

- При изменении поведения проследи сценарий от точки входа до наблюдаемого результата. Найди владельца решения и, если меняются данные, место записи.
- Сверь направление зависимостей с соседними модулями. Передавай данные через существующие публичные контракты, оставляй детали хранения и внешних сервисов внутри их адаптеров.
- При переносе ответственности найди старые точки вызова и регистрации. Проверь, что событие обрабатывается один раз и документация указывает действующего владельца.

## Тестирование

- Выбирай тест по риску изменения. Для вычислений проверь граничные значения, для связки компонентов — передачу данных между ними.
- Сформулируй наблюдаемый результат и проверь отказ зависимости. Убедись, что тест падает при нарушении проверяемого условия.
- Управляй временем и внешними вызовами в тесте. Для асинхронных сценариев жди конкретное событие с ограничением времени. Проверь независимость от порядка запуска.

## PostgreSQL

- Сверь версию сервера, расширения и схему с целевым окружением. Проверяй специфичные для PostgreSQL запросы и миграции на отдельной тестовой базе PostgreSQL.
- Перед изменением большой таблицы оцени блокировки и длительность операции. Проверь возможность выполнения выбранной команды внутри транзакции и восстановление после прерывания.
- Для конкурентной записи воспроизведи конфликт в двух соединениях. Проверь итоговые строки, обработку нарушения уникальности и границы повторяемой транзакции.
- При оптимизации сравни планы на характерных объёмах данных. Учитывай, что `EXPLAIN ANALYZE` выполняет запрос. Для изменяющих операций используй изолированную копию данных.

## Redis

- Применяй эти проверки к операциям, где Redis действительно используется. Различай кеш, очередь, сессию и блокировку. Уточни соединение, префикс ключей, владельца и срок жизни данных.
- Для кеша проверь промах, истечение срока и обновление исходной записи. Убедись, что ключи разных пользователей и окружений не пересекаются.
- Для блокировки проверь конкурирующих исполнителей, истечение срока и запоздалое освобождение прежним владельцем. Для очереди проверь повторную доставку после сбоя работника.
- Смоделируй недоступность Redis в изолированном окружении. Проверь ограничение ожидания и допустимое поведение приложения. Очищай только ключи своего теста.

## MoonShine

- Сверь версию MoonShine по Composer. Найди похожий ресурс, его регистрацию, страницы и пункт меню. Проверь сигнатуры по установленной версии пакета.
- Для каждого изменённого поля проверь список, просмотр и форму. Отдельно проверь создание, редактирование и сохранение записи без изменения поля.
- Выясни, какой guard и какие политики действуют в панели. Для ограниченной роли проверь прямой переход к ресурсу и вызов действия при скрытой кнопке. В массовой операции проверяй права на каждую запись.
- Для поля связи проверь, какие записи доступны при поиске и выборе. При сохранении отклони недоступный идентификатор, даже если его передали напрямую.
- При изменении фильтров или асинхронных действий проверь таблицу после обновления и повторной загрузки страницы. Сверь выбранные фильтры, страницу выдачи и фактические данные.

## CI и выпуск

- При правке workflow сверь события, фильтры путей и матрицу. Для внешнего PR проверь работу без секретов и прав записи.
- Для выпуска проследи путь артефакта от сборки до публикации. Проверь, что повторный запуск не опубликует другую сборку под той же версией.

## Диагностика сервисов

- При сбое свяжи этапы операции по идентификатору запроса или задания. Различай отмену, повтор и окончательную ошибку.
- Проверь диагностическую запись на тестовом отказе. Для меток метрик выбирай ограниченный набор значений, исключи идентификаторы запросов.

## Производительность

- Зафиксируй нагрузку, устройство и режим сборки. Отдели холодный запуск от прогретых повторов.
- Найди узкое место по профилю. Сравни время, пиковую память и корректность результата на одинаковых входных данных.
<!-- codex-rules:end -->
