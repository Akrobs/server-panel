# Dewiar Server Panel

**Русский** · [English](#english)

Панель управления веб-сервером и альтернатива FASTPANEL, со встроенным ИИ-помощником. Ставится одной
командой на тот же сервер и сразу показывает уже настроенные сайты, домены и сертификаты.
Ничего переносить не нужно.

```
curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash
```

Через минуту установщик покажет адрес, логин и пароль. Дальше вся работа идёт в браузере.

> **Хостинг-провайдерам.** Панель можно предлагать клиентам на VPS и выделенных серверах: установка без вопросов,
> PHP и база данных сразу, доступ в файле для вашей системы. **[Как подключить →](HOSTING.md)**

![Главная страница](docs/home.png)

> **Версия 0.56.0, ранняя.** Панель работает на реальном сервере автора, но ещё не прошла широкую
> проверку и независимый аудит безопасности. Она управляет сервером с правами администратора,
> учитывайте это. Для своих сайтов панель бесплатна, условия в разделе [«Лицензия»](#лицензия).

## Сервер как на ладони

Панель не только выполняет команды. Она показывает, как устроен сервер, что с ним происходит и что сломалось первым.

### Карта сервера

Живая схема: интернет → nginx → сайты → PHP и приложения → база данных. По связям бегут точки — это настоящие
запросы за последние 15 минут. Когда что-то перестаёт работать, узел пульсирует, путь к нему краснеет, а над
картой названа первопричина. На снимке остановлен PHP: три сайта за ним — уже следствие.

![Карта сервера](docs/map.png)

### Разбор происшествий

Панель сама собирает ленту: что отказало первым, что следом, какие действия были в панели перед этим и что
было в журналах в эти минуты. Первой строкой — вывод обычными словами. Одна кнопка передаёт всё это
ИИ-помощнику: он отвечает тремя пунктами — причина, что сделать сейчас, как не допустить повторения.

![Разбор происшествия](docs/incidents.png)

### Свои проверки с цепочками зависимостей

Для служб без сайта: n8n, Qdrant, Neo4j, своя модель, база. Задаёте адрес, ожидаемый код и текст в ответе.
Зависимости связывают проверки в цепочку: упало нижнее звено — зависимые показывают «ждёт», а оповещение
приходит одно, о первопричине.

![Свои проверки](docs/own-checks.png)

### Мои серверы

Несколько серверов с панелью на одном экране. Серверы присматривают друг за другом: если сосед пропал из сети,
в Telegram придёт сообщение. Сам сервер сообщить об этом не может, сосед — может.

![Мои серверы](docs/servers.png)

### И ещё

- **[Слепок сервера](#слепок-сервера-переезд-одним-файлом).** Весь сервер в одном зашифрованном файле: поставили панель на новый сервер, загрузили файл — сайты поднялись.
- **API и MCP.** Состояние сервера для других программ и для ИИ-ассистентов: «всё ли в порядке на сервере?» можно спросить обычными словами. Только чтение, по ключу.
- **Ежедневная сводка.** Раз в день в Telegram: происшествия за сутки, истекающие сертификаты и прогноз, через сколько дней закончится место на диске.
- **«Объяснить с ИИ».** Под любой ошибкой: помощник объясняет простыми словами, что это значит и что сделать.

ИИ в панели читает и советует. Всё, что меняет сервер, выполняется только с вашего согласия.

## Зачем она нужна

Серверы лицензий FASTPANEL перестали отвечать, и панель больше не пускает владельцев серверов.
Сайты продолжают работать, но продлить сертификат, добавить сайт или поправить настройки без
панели неудобно. Dewiar Server Panel закрывает эти задачи. Управление сайтами в ней не зависит
ни от какого внешнего сервера: если наш сайт исчезнет, ваша панель продолжит работать.

## Установка за минуту

1. Зайдите на сервер по SSH под root.
2. Выполните команду:

   ```
   curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash
   ```

3. Откройте в браузере адрес, который покажет установщик, и войдите с показанными логином и паролем.

Вопросов установщик не задаёт: адрес и свободный порт подбираются сами, пароль создаётся случайный.
Существующие сайты, базы и настройки при установке не изменяются. Панель можно поставить рядом
с FASTPANEL, они не мешают друг другу.

**Переезд с FASTPANEL.** Сайты, созданные в FASTPANEL, панель сначала только показывает. Перевести сайт
под её управление можно кнопкой, по одному: панель показывает план и предупреждения, копирует файлы
(прежние остаются на месте), проверяет ответ сайта до и после и сама возвращает прежние настройки,
если ответ стал хуже. У каждого переведённого сайта есть кнопка «Вернуть как было».

![Перевод сайта под управление панели](docs/adopt.png)

**Обновление:** кнопка «Обновить панель» в разделе «Настройки», терминал не нужен.
Логин, пароль и настройки сохраняются.

Подробная инструкция: [Ustanovka.pdf](Ustanovka.pdf).

## ИИ-помощник

Спрашивайте и поручайте обычными словами: «почему сайт отдаёт 502», «что занимает место»,
«найди слабые места в защите». Помощник видит сервер изнутри: сам смотрит журналы, службы
и настройки, находит причину и предлагает исправление.

![ИИ-помощник выполняет команды и ждёт подтверждения](docs/ai.png)

- **Чтение — сам, изменения — с вашего согласия.** Команды, которые только читают состояние сервера,
  выполняются сразу. Всё, что меняет сервер, обращается в интернет или читает файлы с паролями,
  ждёт кнопки «Выполнить». Команда видна целиком до запуска, опасные отмечены красным.
- **Любой поставщик ИИ.** Вставьте ключ: Anthropic, OpenAI, Google, DeepSeek, Groq, xAI и OpenRouter
  определяются по виду ключа, список моделей загружается сам. Mistral, OpenCode Zen и OpenCode Go выбираются в списке. Свой сервер подключается в формате OpenAI или Anthropic. Можно держать несколько подключений: если основной ключ не приняли или на счёте кончились деньги, помощник сам переходит на запасное.
- **Своя модель в локальной сети.** Любой сервер с интерфейсом OpenAI: vLLM, Ollama, LM Studio.
  Данные при этом не покидают вашу сеть.
- **Прокси** HTTP или SOCKS5, если поставщик недоступен с адреса сервера. Через него же панель при
  необходимости связывается с dewiar.pro и отправляет оповещения в Telegram.
- **Файлы и снимки экрана.** К сообщению прикрепляются изображения, PDF, Word и текстовые файлы;
  снимок экрана вставляется из буфера обмена.
- **Секреты остаются на сервере.** Ключ API хранится в файле, доступном только root. Пароли, токены
  и ключи в выводе команд скрываются до отправки поставщику. Каждая команда пишется в журнал.
- **Доступ к серверу включается отдельно**, паролем администратора панели или командой в терминале.

![Подключение поставщика ИИ](docs/ai-setup.png)

ИИ-помощник входит в лицензию. Панель получает её сама при первом запуске, см. ниже.

## ИИ-виджет для сайтов

Кнопка в углу вашего сайта: посетитель задаёт вопрос, ИИ отвечает по страницам этого сайта.
Включается для любого сайта на сервере в разделе «ИИ-помощник» → «ИИ-виджет для сайтов».

![ИИ-виджет отвечает посетителю по материалам сайта](docs/widget.png)

- **Живой образ помощника.** Загрузите логотип или персонажа — из картинки соберётся образ из точек, который «слушает»,
  пока посетитель печатает, и показывает работу, пока ИИ ищет ответ. Картинка на сервер не отправляется.
- **Отвечает подключённая модель**: по ключу поставщика или ваша собственная, например vLLM в локальной сети.
- **Сам читает сайт.** При включении панель сканирует страницы сайта и строит по ним поиск. К каждому
  вопросу модель получает только подходящие фрагменты и обязана отвечать по ним, а не выдумывать.
  Под ответом виджет показывает страницы-источники.
- **Свои материалы.** Цены, сроки и ответы на частые вопросы, которых нет на страницах, вписываются в настройках.
- **Лимиты.** Предел вопросов в сутки на сайт и на одного посетителя защищает платный ключ и видеокарту.
- **Видно, о чём спрашивают.** В панели лежат последние вопросы посетителей и ответы, без адресов посетителей.
- **Отдельная служба без прав.** На вопросы отвечает процесс от пользователя без доступа к серверу, панели
  и файлам сайтов. С ИИ-помощником панели он не связан.
- **Ничего не меняется, пока не включите.** Сайту добавляется один адрес `/dewiar-ai/`; если nginx не
  принимает изменение, оно отменяется. На страницы сайта код ставите вы: одна строка перед `</body>`.

![Настройки виджета в панели](docs/widget-panel.png)

ИИ может ошибаться, и виджет предупреждает об этом посетителя. Если сайт рисует страницы скриптами в
браузере, сканер увидит мало текста: опирайтесь на «Свои материалы».

## Слепок сервера: переезд одним файлом

Весь сервер снимается в один зашифрованный файл и разворачивается на другом сервере. На свежем сервере
ставите панель одной командой, загружаете слепок, нажимаете «Развернуть» — сайты поднимаются в том же виде.

- **Что внутри.** Сайты, созданные в панели: файлы с владельцами и правами, настройки nginx вместе с ручными
  правками, версия PHP. Базы данных и их пользователи с прежними паролями. Сертификаты и сведения для
  автопродления. FTP-учётные записи, задания планировщика, настройки оповещений и ИИ, свои проверки, пользователи панели.
- **Сначала план, потом дело.** Перед разворачиванием панель читает слепок и показывает, что будет создано,
  что пропущено и чего не хватает (например, нужной версии PHP). Пока чего-то не хватает, она не начинает.
- **Ничего не перезаписывает.** Сайт или база, которые на сервере уже есть, пропускаются. Повторное
  разворачивание того же слепка ничего не меняет.
- **Проверяет результат.** Каждый развёрнутый сайт панель запрашивает сама и пишет в отчёт, отвечает ли он.
- **Под паролем.** Файл зашифрован AES-256: в нём пароли баз и ключи сертификатов. Пароль слепка, снятого вручную, панель не хранит.
- **Большие файлы** загружаются частями, с показом хода.
- **По расписанию.** Панель сама снимает слепок раз в день или раз в неделю, выгружает его во внешнее
  хранилище с WebDAV (Яндекс Диск, Nextcloud) и убирает старые файлы. Пароль для таких слепков лежит на сервере
  в файле, который читает только root. Если слепок не снялся или не выгрузился, панель сообщает в Telegram.

![Слепок сервера](docs/snapshot.png)

В слепок не входят сайты, созданные не в панели, почта, DNS-записи, правила файрвола и расписание копий.
Домены после переезда нужно направить на новый сервер у регистратора.

## Возможности

| Раздел | Что умеет |
|---|---|
| **ИИ-виджет для сайтов** | Помощник на вашем сайте: отвечает посетителям по страницам сайта и вашим материалам. Сканирование сайта, лимиты, список вопросов. Отдельная служба без доступа к серверу |
| **ИИ-помощник** | Вопросы и поручения обычными словами. Помощник сам смотрит журналы, службы и настройки; всё, что меняет сервер, выполняется только после вашего подтверждения. К сообщению можно прикрепить снимок экрана, фото, PDF, Word или текстовый файл. Ключ любого поставщика (Anthropic, OpenAI, Google, DeepSeek, Groq, xAI, OpenRouter, Mistral) или своя модель в локальной сети (vLLM, Ollama), прокси |
| **Сайты** | Витрина: плитка со снимком на каждый сайт из действующей конфигурации nginx, включая созданные в FASTPANEL. Снимки делает сам сервер, браузер для них ставится кнопкой. У каждого сайта своя страница: сертификат, обработчик, каталог, доступность, посещения за сутки |
| **SSL** | Выпуск и автопродление Let's Encrypt, wildcard-сертификаты через TXT-записи в DNS. Общий сертификат на несколько сайтов (например, `*.example.com` на все поддомены) панель находит сама и продлевает один раз для всех |
| **Аналитика** | Посещаемость по журналам nginx: запросы, посетители, трафик, ошибки, популярные страницы, источники. Без счётчиков и сторонних сервисов |
| **Оповещения** (по лицензии) | Telegram: истекающие сертификаты, нехватка места и памяти, перегрузка, упавшие службы, всплески ошибок и трафика, новые письма в выбранных ящиках |
| **Новый сайт** | PHP (отдельный пользователь и пул PHP-FPM), статический сайт, прокси на приложение |
| **Git** | Выкладка сайта из GitHub, GitLab и других Git-серверов кнопкой или автоматически при отправке изменений |
| **Приложения** | Установка WordPress одной кнопкой: сайт, база и файлы |
| **Доступность** | Проверка каждого сайта раз в 5 минут: код ответа, время, доля времени в работе |
| **Свои проверки** | Любой адрес HTTP или порт с ожидаемым кодом и текстом ответа. Зависимости связывают проверки в цепочку: оповещение приходит одно, о первопричине, а зависимые показывают «ждёт». Готовые варианты для n8n, Qdrant, Neo4j, Ollama, vLLM и баз данных |
| **API состояния** | Состояние сервера для других программ в JSON: нагрузка, диск, службы, сайты, свои проверки, сертификаты. Только чтение, по ключу; `/api/v1/health` отвечает кодом 200 или 503 для внешних мониторов |
| **MCP для ИИ-ассистентов** | Тот же доступ по протоколу MCP (`/api/v1/mcp`): ассистента можно спросить о сервере обычными словами. Четыре инструмента, все только читают; редакции протокола от 2025-03-26 до 2026-07-28 |
| **Мои серверы** | Несколько серверов с панелью на одном экране: оценка, нагрузка, память, диск, сайты и проверки каждого. Серверы присматривают друг за другом: если сосед пропал из сети, придёт сообщение в Telegram |
| **Карта сервера** | Живая схема: интернет → nginx → сайты → PHP и приложения → база. По связям бегут настоящие запросы, неработающий путь подсвечен, первопричина названа. У сломанного узла — готовый вопрос ИИ-помощнику |
| **Разбор происшествий** | Панель сама собирает ленту: что отказало первым, что следом, что меняли перед этим и что было в журналах в эти минуты. Вывод обычными словами; по кнопке — разбор с ИИ-помощником |
| **Ежедневная сводка** | Раз в день в Telegram обычными словами: происшествия за сутки, сайты и проверки, истекающие сертификаты и прогноз, через сколько дней закончится место на диске |
| **«Объяснить с ИИ»** | Под неудавшимся действием и под журналом ошибок сайта: кнопка передаёт текст ошибки ИИ-помощнику с просьбой объяснить простыми словами |
| **Конфигурация** | Редактор файлов nginx и Apache с проверкой перед применением и автоматическим откатом |
| **Файлы сайта** | Файловый менеджер: просмотр, загрузка, правка, права, архивы. Работает от пользователя сайта, а не от root, и не выходит за пределы его папки |
| **Доступ к отдельным сайтам** | Роль «Владелец сайта»: человек видит только свои сайты и сам управляет ими: файлы, базы, журналы, копии файлов, сертификат, FTP. Сервер, другие сайты и настройки ему закрыты |
| **Базы данных** | Создание баз и пользователей MySQL и MariaDB, дампы, скачивание, восстановление из дампа. Таблицы и запросы SQL через Adminer, который открывается только после входа в панель |
| **Резервные копии** | Ежедневные копии файлов сайтов и баз по расписанию, выгрузка на Яндекс Диск, Nextcloud и другие хранилища WebDAV |
| **Мониторинг** | Процессор, оперативная память, диск, сеть, видеокарты NVIDIA, температура, список процессов, графики за час, сутки и неделю |
| **Экран атак** | Вкладка «Экран» на главной: карта мира с источниками запросов и линиями атак к серверу, пульс запросов по минутам, лента попыток входа и поиска уязвимостей, таблица источников с оценкой поведения (шквал, подбор пароля, поиск уязвимостей, бот). Журналы разбирает сам сервер, наружу ничего не уходит. Блокировка адреса или подсети /24 в один клик через CrowdSec или файрвол, с защитой от блокировки самого себя. Гео-база стран встроена в панель: карта работает сразу, серверу ничего скачивать не нужно |
| **Безопасность** | Поиск вредоносного кода в файлах сайтов с карантином, проверка защиты с оценкой и списком действий, файрвол со страховкой от потери доступа, блокировка подбора паролей, автоустановка обновлений безопасности, сверка nginx, Apache и PHP с исправлениями уязвимостей. У проблемных пунктов кнопка исправления и кнопка «Разобраться с ИИ», которая открывает помощника с готовым вопросом. Песочница PHP для сайта: PHP не запускает программы на сервере и видит только свой каталог, включается кнопкой с проверкой и автоматическим возвратом |
| **Службы и Docker** | Состояние, перезапуск, перечитывание конфигурации, перезагрузка сервера; контейнеры Docker |
| **Планировщик** | Задания cron: добавление и удаление, просмотр остальных заданий сервера |
| **FTP** | Аккаунты ProFTPD, привязанные к каталогу одного сайта |
| **Почта и DNS** | Разбор почтовой очереди с объяснением простыми словами, автоочистка, список ящиков; проверка записей доменов: адрес, MX, SPF, DMARC |
| **Доступ и защита** | Несколько пользователей с ролями, свой домен для панели с HTTPS, двухфакторный вход, журнал действий |
| **Быстрый поиск** | Ctrl+K: разделы, домены, статьи справки |
| **Обновление** | Кнопка в панели или одна команда в терминале |
| **Ошибки и идеи** | Кнопки с жучком и лампочкой на каждой странице: сообщение разработчику с диагностикой и снимком страницы, которые вы видите до отправки, ответ приходит прямо в панель. Разработчик может написать и первым, ответить ему можно там же |

Полный справочник встроен в панель: «Настройки» → «Справка» → «Все возможности». В каждом разделе у заголовка
есть круглая кнопка «?»: она открывает объяснение, как пользоваться именно этим разделом.

## Лицензия

Код открыт, но это **не свободная лицензия**. Полный текст: [LICENSE](LICENSE).

| | |
|---|---|
| **Бесплатно, без запроса** | Ставить панель на свои серверы и управлять своими сайтами, в том числе сайтами своей фирмы. Читать код и проверять его безопасность |
| **Только с лицензией автора** | Оказывать на базе панели услуги другим (хостинг, администрирование), продавать её и встраивать в свои продукты. Изменять код и делать на его основе свои программы. Копировать и распространять панель |

- Лицензию панель получает сама при первом запуске, поэтому ИИ-помощник и оповещения работают сразу.
  Автор может приостановить или заблокировать лицензию.
- Если сервер не видит dewiar.pro (закрытая сеть, блокировка), панель повторяет запрос через прокси,
  заданный в панели. Пока связи нет, ИИ-помощник и оповещения всё равно работают.
- **Ключ ничего не блокирует.** Без ключа, после приостановки или блокировки, или если dewiar.pro недоступен,
  сайты и управление ими работают как обычно.
- Лицензия открывает функции, которые автор оставил для её владельцев. Сейчас это ИИ-помощник
  и оповещения в Telegram. Обновления получают все.
- Запросы на лицензию и сообщения об уязвимостях: через контакты на https://dewiar.pro.
  Об уязвимостях, пожалуйста, сообщайте лично, до публикации.

![Лицензия в настройках панели](docs/settings.png)

## Как это выглядит

**Инструменты.** Сетевые проверки, ради которых обычно открывают сторонние сайты, выполняются с самого сервера: чей IP-адрес и нет ли его в чёрных списках, скорость канала, какие порты видны из интернета, путь до адреса, проверка сайта по шагам, почтовые записи домена с готовыми исправлениями, ответы серверов имён по миру, генераторы паролей и ключей.

![Инструменты](docs/tools.png)

**Светлая и тёмная тема.** Переключается кнопкой в боковом меню или в «Настройках»; есть режим «как в системе». Каждый пользователь панели выбирает тему для себя.

![Тёмная тема](docs/dark.png)

**Сайты и сертификаты.** Карточка на каждый сайт, включая созданные в FASTPANEL. Общий сертификат продлевается один раз для всех сайтов.

![Сайты](docs/sites.png)

![Файлы сайта](docs/files.png)

**Аналитика.** Посещаемость по журналам nginx, без счётчиков на сайте.

![Аналитика посещений](docs/analytics.png)

**Доступность.** Каждый сайт проверяется раз в 5 минут.

![Доступность сайтов](docs/checks.png)


**Git.** Выкладка сайта из репозитория кнопкой или автоматически.

![Развёртывание из Git](docs/git.png)

**Резервные копии.** По расписанию, с выгрузкой в облако.

![Резервные копии](docs/backups.png)

**Почта.** Очередь простыми словами.

![Почта](docs/mail.png)

**Безопасность.** Оценка защиты и список действий.

![Проверка защиты сервера](docs/security.png)

**Проверка файлов.** Поиск вредоносного кода с карантином.

![Проверка файлов](docs/scan.png)

**Оповещения в Telegram.** Подключаются одной кнопкой.

![Оповещения в Telegram](docs/alerts.png)

**Ошибки и идеи.** Сообщение разработчику с диагностикой, ответ приходит в панель.

![Сообщение об ошибке с диагностикой](docs/feedback.png)

**Справка.** Полный справочник по возможностям внутри панели.

![Встроенная справка](docs/help.png)

## Чего пока нет

Создание и удаление почтовых ящиков, редактирование DNS-зон на сервере, выгрузка копий на
Google Диск, веб-почта.
Эти службы на сервере продолжают работать как раньше. Недостающее в плане разработки.

## Как это устроено

- Веб-часть на PHP работает от отдельного пользователя без прав root.
- Все системные действия выполняет небольшой помощник с фиксированным списком команд.
- Существующие конфиги сайтов панель читает и не изменяет, пока вы сами не попросите.
- Перед заменой сертификата или файла настроек прежняя версия сохраняется, при ошибке возвращается.
- Сама панель обращается наружу только к GitHub (проверка новой версии), Let's Encrypt, Telegram, если вы
  включили оповещения, и к dewiar.pro за лицензией, см. следующий пункт.
- **Что панель сообщает автору.** При первом запуске панель получает лицензию на dewiar.pro и дальше раз
  в сутки сообщает: версию панели, систему и версию PHP, часовой пояс, число сайтов, включены ли ИИ-помощник
  и оповещения, случайный номер установки, а также код хостинга, если панель поставил он и указал его.
  Имена сайтов, адреса и содержимое сервера не передаются.
  Пока панель открыта в браузере, она примерно раз в 10 минут спрашивает, нет ли письма от автора,
  называя только номер установки и ключ.
  Отключается в «Настройках»: «Отказаться от лицензии»; после этого панель к dewiar.pro не обращается.
- ИИ-виджет выключен, пока вы не включите его для сайта. После включения выбранному поставщику ИИ уходят
  вопрос посетителя и найденные фрагменты страниц сайта; со своей моделью в локальной сети наружу не
  уходит ничего. Служба виджета получает копию ключа ИИ и работает от пользователя без прав.
- ИИ-помощник выключен, пока вы не вставите ключ поставщика. После подключения выбранному поставщику
  уходят ваши вопросы, прикреплённые файлы и вывод выполненных команд; пароли, токены и ключи из вывода
  вырезаются. Со своей моделью в локальной сети данные сеть не покидают.
- Сообщение об ошибке или идея уходят разработчику, только когда вы сами нажали «Отправить».
  Перед этим панель показывает весь пакет. Пароли, токены, ключи и почтовые адреса из него вырезаны,
  имена сайтов можно скрыть. Файлы сайтов, базы данных и письма не отправляются никогда.

## Устройство кода

Панель написана без фреймворков и сборки: PHP, обычные CSS и JavaScript.

- `app/public/index.php` — единая точка входа: вход, проверка прав, передача действию или разделу.
- `app/lib/routes.php` — карта разделов: что показывает каждый адрес, какой роли он открыт, какая у него статья справки.
- `app/lib/api.php` — действия страниц и команды помощника, которые им соответствуют.
- `app/lib/pages_*.php` — страницы по темам; `ui.php` — общая рамка, меню и формы; `help.php` — справка.
- `app/public/assets/style.css` — оформление. Все цвета заданы переменными в начале файла, светлая и тёмная тема отличаются только их значениями.
- `helper/` — помощник с правами root: единственное место, где выполняются системные команды.
- `php tools/check.php` — самопроверка перед выпуском: синтаксис, согласованность карты разделов, существование команд помощника, правило «все цвета через переменные».

## Требования

Linux с systemd и доступ root по SSH. На Debian и Ubuntu установщик сам ставит недостающее: PHP для панели, nginx, curl, tar.

**Чистый сервер.** Панель ставится и на свежую систему без веб-сервера: установщик поставит nginx и acme.sh, а PHP для сайтов и базу данных MariaDB вы поставите кнопками на главной странице панели, блок «Первые шаги». Всё остальное, на что опираются разделы (Git, FTP-сервер, Docker и другое), видно и ставится кнопкой в разделе «Сервер» → «Компоненты». На других системах nginx и PHP 7.4+ нужно поставить заранее.
Сразу после установки панель работает по HTTP и рассчитана на локальную сеть. Для доступа из интернета
подключите в «Настройках» свой домен с HTTPS и включите двухфакторный вход.

## Команды в терминале

| Команда | Что делает |
|---|---|
| `dewiar-panel update` | Обновляет панель до последней версии |
| `dewiar-panel address` | Показывает адрес панели |
| `dewiar-panel password` | Задаёт новый пароль администратора. Если пароль забыт, это основной способ; второй, через код в Telegram, владелец включает заранее в «Оповещениях» |
| `dewiar-panel ai-access on` | Разрешает ИИ-помощнику выполнять команды (`off` запрещает) |
| `dewiar-panel setup` | Заново задаёт адрес, порт, логин и пароль |
| `dewiar-panel status` | Показывает состояние службы панели |

## Автор

Исаев Михаил Петрович, Dewiar. Код написан при участии ИИ-ассистента Claude (Anthropic).

Dewiar Server Panel — самостоятельная разработка. Она не содержит кода FASTPANEL и не связана
с его разработчиками. FASTPANEL — товарный знак его правообладателя.

---

<a id="english"></a>

# Dewiar Server Panel (English)

[Русский](#dewiar-server-panel) · **English**

A web server control panel and a FASTPANEL alternative with a built-in AI assistant. One command
installs it on the same server, and it immediately shows the sites, domains and certificates that
are already configured. Nothing has to be migrated. The interface is in Russian.

```
curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash
```

> **Hosting providers.** You can offer the panel to customers on VPS and dedicated servers: unattended install,
> PHP and a database right away, credentials in a file for your system. **[How to connect →](HOSTING.en.md)**

A minute later the installer prints the address, login and password. Everything else happens in the browser.

> **Version 0.56.0, early.** The panel runs on the author's production server, but it has not yet
> been widely tested or independently audited. It manages the server with administrator
> privileges, so keep that in mind. It is free for your own sites; see [License](#license).

## The server at a glance

The panel does more than run commands. It shows how the server is built, what is happening and what broke first.

- **Server map.** A live diagram: internet → nginx → sites → PHP and apps → database. Dots are real requests from the last 15 minutes. A broken node pulses, the path to it turns red and the root cause is named.
- **Incident review.** The panel builds the timeline itself: what failed first, what followed, what was changed before, what the logs said. A plain-words conclusion comes first; one button hands it to the AI assistant.
- **Custom checks with dependency chains.** For services without a site: n8n, Qdrant, Neo4j, your own model, a database. When the bottom link fails, dependents show "waiting" and a single alert names the root cause.
- **My servers.** Several panel servers on one screen; they watch each other and report a neighbour that dropped off the network.
- **Server snapshot, status API and MCP, daily digest, "Explain with AI".**

![Server map](docs/map.png)

The AI in the panel reads and advises. Anything that changes the server runs only with your approval.

## Why it exists

The FASTPANEL license servers stopped responding and the panel no longer lets server owners in.
The sites keep running, but renewing a certificate, adding a site or changing settings without a
panel is awkward. Dewiar Server Panel covers these tasks. Site management in it does not depend
on any external server: if our website disappears, your panel keeps working.

## Install in a minute

1. Log in to the server over SSH as root.
2. Run:

   ```
   curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash
   ```

3. Open the address the installer prints and sign in with the login and password it shows.

The installer asks no questions: it picks the address and a free port and generates a random
password. Existing sites, databases and settings are not changed. The panel can live next to
FASTPANEL; they do not interfere.

**Moving off FASTPANEL.** At first the panel only shows sites created in FASTPANEL. A button moves
a site under the panel's management, one site at a time: the panel shows a plan and warnings, copies
the files (the old ones stay in place), checks the site's response before and after, and restores the
old settings by itself if the response got worse. Every moved site has a "Put it back" button.

**Updates:** the "Update panel" button under Settings, no terminal needed.

## AI assistant

Ask and delegate in plain language: "why does the site return 502", "what is eating disk space",
"find weak spots in the server's protection". The assistant sees the server from the inside: it
reads logs, services and configs on its own, finds the cause and proposes a fix.

![The AI assistant runs commands and waits for approval](docs/ai.png)

- **Reads on its own, changes with your approval.** Read-only commands run immediately. Anything
  that changes the server, reaches the internet or reads files with secrets waits for the "Run"
  button. You see the whole command first; dangerous ones are marked in red.
- **Any AI provider.** Paste a key: Anthropic, OpenAI, Google, DeepSeek, Groq, xAI and OpenRouter
  are detected from the key, and the model list loads by itself. Mistral, OpenCode Zen and OpenCode Go are picked from the list. A custom server can speak the OpenAI or the Anthropic format. Several connections can be kept: if the main key is rejected or the account runs out of money, the assistant switches to a spare one by itself.
- **Your own model on the local network.** Any OpenAI-compatible server: vLLM, Ollama, LM Studio.
  Nothing leaves your network.
- **Proxy** over HTTP or SOCKS5 if the provider is unreachable from the server's address.
- **Files and screenshots.** Attach images, PDF, Word and text files; paste a screenshot from the clipboard.
- **Secrets stay on the server.** The API key sits in a root-only file. Passwords, tokens and keys
  in command output are masked before anything is sent. Every command is logged.
- **Server access is enabled separately**, with the panel administrator's password or a terminal command.

The AI assistant is part of the license. The panel obtains it by itself on first run, see below.

## AI widget for your sites

A button in the corner of your site: a visitor asks a question and the AI answers from that site's pages.
Turn it on for any site on the server under "AI assistant" → "AI widget for sites".

![The AI widget answers a visitor from the site's content](docs/widget.png)

- **Uses the model you connected**: a provider key or your own model, e.g. vLLM on the local network.
- **Reads the site itself.** The panel crawls the site and builds a search index. For each question the
  model gets only the matching fragments and must answer from them. Source pages are shown under the answer.
- **Your own notes.** Prices, terms and FAQ answers that are not on the pages go into the settings.
- **Limits** per site per day and per visitor protect a paid key or your GPU.
- **See what people ask.** The panel keeps recent questions and answers, without visitor addresses.
- **A separate unprivileged service** answers the questions. It has no access to the server, the panel
  or site files, and is not connected to the panel's AI assistant.
- **Nothing changes until you turn it on.** The site gets one `/dewiar-ai/` location; if nginx rejects
  the change it is rolled back. You add the widget to pages yourself: one line before `</body>`.

The AI can be wrong, and the widget tells visitors so.

## Server snapshot: move with one file

The whole server is captured into a single encrypted file and restored on another server. Install the panel
on a fresh server with one command, upload the snapshot, press "Deploy" — the sites come up as they were.

- **What is inside.** Sites created in the panel: files with owners and permissions, nginx config including
  manual edits, PHP version. Databases and their users with the same passwords. Certificates and renewal
  data. FTP accounts, scheduled jobs, alert and AI settings, custom checks, panel users.
- **Plan first.** Before deploying, the panel reads the snapshot and shows what will be created, what will be
  skipped and what is missing (a PHP version, for example). It does not start while something is missing.
- **Never overwrites.** A site or database that already exists is skipped. Deploying the same snapshot twice
  changes nothing.
- **Verifies the result.** Every deployed site is requested by the panel itself; the report says whether it answers.
- **Password-protected.** The file is AES-256 encrypted: it holds database passwords and certificate keys.
- **Large files** upload in chunks with visible progress.
- **On a schedule.** The panel takes a snapshot daily or weekly, uploads it to external WebDAV storage
  (Yandex Disk, Nextcloud) and removes old files. The password for scheduled snapshots is kept on the server
  in a root-only file. If a snapshot fails or does not upload, the panel reports it to Telegram.

Not included: sites not created in the panel, mail, DNS records, firewall rules and the backup schedule.
After the move, point the domains to the new server at your registrar.

## Features

| Area | What it does |
|---|---|
| **AI widget for sites** | An assistant on your site that answers visitors from the site's pages and your notes. Site crawling, limits, a list of questions. A separate service with no access to the server |
| **AI assistant** | Ask and delegate in plain language. The assistant reads logs, services and configs on its own; anything that changes the server runs only after you approve it. Attach screenshots, photos, PDF, Word or text files to a message. Bring a key from any provider (Anthropic, OpenAI, Google, DeepSeek, Groq, xAI, OpenRouter, Mistral) or your own model on the local network (vLLM, Ollama); proxy support |
| **Sites** | A showcase: a tile with a screenshot for every site in the live nginx configuration, including sites created in FASTPANEL. The server takes the screenshots itself; the headless browser installs with one button. Each site has its own page: certificate, backend, directory, availability, daily traffic |
| **SSL** | Let's Encrypt issue and auto-renewal, wildcard certificates through DNS TXT records. A certificate shared by several sites (for example `*.example.com` on every subdomain) is detected and renewed once for all of them |
| **Analytics** | Traffic from nginx logs: requests, visitors, bandwidth, errors, top pages, referrers. No tracking scripts, no third parties |
| **Alerts** (licensed) | Telegram: expiring certificates, low disk and memory, overload, stopped services, error and traffic spikes, new mail in selected mailboxes |
| **New site** | PHP (own system user and PHP-FPM pool), static site, reverse proxy to an application |
| **Git** | Deploy a site from GitHub, GitLab or any Git server with a button or automatically on push |
| **Apps** | One-click WordPress: site, database and files |
| **Availability** | Every site checked every 5 minutes: status code, response time, uptime |
| **Custom checks** | Any HTTP address or port with an expected status code and text; dependencies turn checks into a chain, so one alert names the root cause while dependents show "waiting". Presets for n8n, Qdrant, Neo4j, Ollama, vLLM, databases |
| **Status API** | Server state for other programs as JSON: load, disk, services, sites, custom checks, certificates. Read-only, key-based; `/api/v1/health` answers 200 or 503 for external monitors |
| **MCP for AI assistants** | The same read-only state over the Model Context Protocol (`/api/v1/mcp`): ask an assistant about the server in plain words. Four read-only tools; protocol revisions 2025-03-26 to 2026-07-28 |
| **My servers** | Several panel servers on one screen: overall state, load, memory, disk, sites and checks of each. Servers watch each other: if a neighbour drops off the network, a Telegram message follows |
| **Server map** | A live diagram: internet → nginx → sites → PHP and apps → database. Real requests flow along the links, a broken path is highlighted and the root cause is named. A broken node offers a ready question for the AI assistant |
| **Incident review** | The panel builds the timeline itself: what failed first, what followed, what was changed before and what the logs said in those minutes. A plain-words conclusion; one button hands it to the AI assistant |
| **Daily digest** | Once a day in Telegram, in plain words: incidents of the day, sites and checks, expiring certificates and a forecast of when the disk fills up |
| **"Explain with AI"** | Under a failed action and under a site's error log: one button hands the error text to the AI assistant |
| **Configuration** | Editor for nginx and Apache files with a syntax check before applying and automatic rollback |
| **Site files** | File manager: browse, upload, edit, permissions, archives. Runs as the site's own user, not root, and cannot leave the site folder |
| **Per-site access** | The "Site owner" role: a person sees only their own sites and manages them: files, databases, logs, file backups, the certificate, FTP. The server, other sites and settings stay closed |
| **Databases** | Create MySQL and MariaDB databases and users, dumps, download, restore from a dump. Tables and SQL through Adminer, reachable only after signing in to the panel |
| **Backups** | Daily scheduled backups of site files and databases, upload to Yandex Disk, Nextcloud and other WebDAV storage |
| **Monitoring** | CPU, RAM, disk, network, NVIDIA GPUs, temperature, process list, charts for the last hour, day and week |
| **Security** | Malware scan of site files with quarantine, protection check with a score and to-do list, firewall with lock-out safety, brute-force blocking, automatic security updates, nginx, Apache and PHP checked against vulnerability fixes. A per-site PHP sandbox: PHP cannot run programs on the server and sees only its own directory; one button, with a check and automatic rollback |
| **Services and Docker** | Status, restart, configuration reload, server reboot; Docker containers |
| **Scheduler** | Cron jobs: add and delete, read-only view of the server's other jobs |
| **FTP** | ProFTPD accounts confined to a single site directory |
| **Mail and DNS** | Mail queue and mailbox list; domain record checks: address, MX, SPF, DMARC |
| **Access and protection** | Multiple users with roles, your own domain for the panel with HTTPS, two-factor sign-in, action log |
| **Quick search** | Ctrl+K: sections, domains, help articles |
| **Updates** | A button in the panel or one command in the terminal |
| **Bugs and ideas** | Bug and lightbulb buttons on every page: a message to the developer with diagnostics and a page screenshot you review before sending; the reply arrives inside the panel. The developer can also write first, and you answer in the same place |

## License

The source is available, but this is **not an open-source license**. Full text: [LICENSE](LICENSE).

| | |
|---|---|
| **Free, no need to ask** | Install the panel on your own servers and manage your own sites, including your company's. Read the code and review its security |
| **Only with a license from the author** | Provide services to others on top of the panel (hosting, administration), sell it or bundle it. Modify the code or build your own software on it. Copy or redistribute the panel |

- The panel obtains its license by itself on first run, so the AI assistant and alerts work right away.
  The author can pause or block a license.
- If the server cannot reach dewiar.pro (a closed network, blocking), the panel retries through the proxy
  set in the panel. Until the connection appears, the AI assistant and alerts still work.
- **The key never locks anything.** Without a key, after it is paused or blocked, or if dewiar.pro is down,
  sites and their management keep working.
- The license unlocks features the author reserves for licensees. Today these are the AI assistant
  and Telegram alerts. Updates are available to everyone.
- License requests and vulnerability reports: through the contacts at https://dewiar.pro.
  Please report vulnerabilities privately, before publishing.

## Screenshots

Tools: network checks people usually open third-party sites for, run from the server itself: IP owner and mail blacklists, link speed, ports visible from the internet, route to a host, step-by-step site check, a domain's mail records with ready-made fixes, answers from DNS resolvers around the world, password and key generators.

![Tools](docs/tools.png)

Light and dark themes, switched with one button; each panel user picks their own.

![Dark theme](docs/dark.png)

![Sites](docs/sites.png)
![Traffic analytics](docs/analytics.png)
![Security check](docs/security.png)
![Telegram alerts](docs/alerts.png)

More screenshots are in the Russian section above.

## Not there yet

Creating and deleting mailboxes, editing DNS zones on the server, uploading backups to
Google Drive, webmail.
These services keep running on the server as before. The missing parts are on the roadmap.

## How it works

- The PHP web part runs as a separate user without root privileges.
- All system actions go through a small helper with a fixed list of commands.
- Existing site configs are read and never changed unless you ask for it.
- Before a certificate or a config file is replaced, the previous version is saved and restored on error.
- On its own the panel contacts only GitHub (version check), Let's Encrypt, Telegram if you enable alerts,
  and dewiar.pro for the license, see the next item.
- **What the panel reports to the author.** On first run the panel obtains a license from dewiar.pro and
  then reports once a day: panel version, OS and PHP version, time zone, number of sites, whether the AI
  assistant and alerts are enabled, and a random installation number. Site names, addresses and server
  contents are never sent. While the panel is open in a browser it asks about every 10 minutes whether
  the author has written to you, sending only the installation number and the key. Turn it off under Settings: "Give up the license"; after that the panel never
  contacts dewiar.pro.
- The AI widget is off until you enable it for a site. Once enabled, the visitor's question and the
  matching fragments of the site's pages go to the AI provider you chose; with your own model on the
  local network nothing leaves it. The widget service gets a copy of the AI key and runs unprivileged.
- The AI assistant is off until you add a provider key. Once connected, your questions, attached
  files and the output of executed commands go to the provider you chose; passwords, tokens and keys
  are stripped from the output. With your own model on the local network nothing leaves it.
- A bug report or an idea goes to the developer only when you press "Send". The panel shows the
  whole package first. Passwords, tokens, keys and e-mail addresses are stripped, site names can be
  hidden. Site files, databases and mail are never sent.

## Code layout

No frameworks and no build step: PHP, plain CSS and JavaScript.

- `app/public/index.php` — the single entry point: login, permission check, dispatch to an action or a page.
- `app/lib/routes.php` — the page map: what each address shows, which role may open it, which help article belongs to it.
- `app/lib/api.php` — page actions and the helper commands they map to.
- `app/lib/pages_*.php` — pages by topic; `ui.php` — layout, menu and forms; `help.php` — built-in help.
- `app/public/assets/style.css` — styling. Every colour is a variable declared at the top; the light and dark themes differ only in their values.
- `helper/` — the root helper: the only place where system commands run.
- `php tools/check.php` — pre-release self-check: syntax, page map consistency, helper commands exist, "all colours via variables".

## Requirements

Linux with systemd and root access over SSH. On Debian and Ubuntu the installer adds what is missing: PHP for the panel, nginx, curl, tar.

**Clean server.** The panel also installs on a fresh system with no web server: the installer adds nginx and acme.sh, and you add PHP for sites and MariaDB with buttons on the panel's home page ("First steps"). Everything else the sections rely on (Git, an FTP server, Docker and more) is listed and installed with a button under "Server" → "Components". On other systems install nginx and PHP 7.4+ beforehand.
Right after installation the panel runs over HTTP and is meant for the local network. For access
from the internet, attach your own domain with HTTPS under Settings and enable two-factor login.

## Terminal commands

| Command | What it does |
|---|---|
| `dewiar-panel update` | Updates the panel to the latest version |
| `dewiar-panel address` | Prints the panel address |
| `dewiar-panel password` | Sets a new administrator password. This is the main way to recover a forgotten one; the other, a code sent to Telegram, has to be enabled by the owner beforehand under Alerts |
| `dewiar-panel ai-access on` | Lets the AI assistant run commands (`off` revokes it) |
| `dewiar-panel setup` | Sets address, port, login and password again |
| `dewiar-panel status` | Shows the panel service status |

## Author

Mikhail Petrovich Isaev, Dewiar. Written with the help of the AI assistant Claude (Anthropic).

Dewiar Server Panel is an independent project. It contains no FASTPANEL code and is not affiliated
with its developers. FASTPANEL is a trademark of its owner.
