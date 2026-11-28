# Dewiar Server Panel

**Русский** · [English](#english)

Панель управления веб-сервером и альтернатива FASTPANEL. Ставится одной командой на тот же сервер
и сразу показывает уже настроенные сайты, домены и сертификаты. Ничего переносить не нужно.

```
curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash
```

Через минуту установщик покажет адрес, логин и пароль. Дальше вся работа идёт в браузере.

![Главная страница](docs/home.png)

> **Версия 0.14.0, ранняя.** Панель работает на реальном сервере автора, но ещё не прошла широкую
> проверку и независимый аудит безопасности. Она управляет сервером с правами администратора,
> учитывайте это. Использование требует разрешения автора, см. раздел «Лицензия».

## Зачем она нужна

Серверы лицензий FASTPANEL перестали отвечать, и панель больше не пускает владельцев серверов.
Сайты продолжают работать, но продлить сертификат, добавить сайт или поправить настройки без
панели неудобно. Dewiar Server Panel закрывает эти задачи и не зависит ни от какого внешнего
сервера лицензий: если наш сайт исчезнет, ваша панель продолжит работать.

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

**Обновление:** кнопка «Обновить панель» в разделе «Настройки», терминал не нужен.
Логин, пароль и настройки сохраняются.

Подробная инструкция: [Ustanovka.pdf](Ustanovka.pdf).

## Возможности

| Раздел | Что умеет |
|---|---|
| **ИИ-помощник** | Вопросы и поручения обычными словами. Помощник сам смотрит журналы, службы и настройки; всё, что меняет сервер, выполняется только после вашего подтверждения. К сообщению можно прикрепить снимок экрана, фото, PDF, Word или текстовый файл. Ключ любого поставщика (Anthropic, OpenAI, Google, DeepSeek, Groq, xAI, OpenRouter, Mistral) или своя модель в локальной сети (vLLM, Ollama), прокси |
| **Сайты** | Карточка на каждый сайт из действующей конфигурации nginx, включая созданные в FASTPANEL |
| **SSL** | Выпуск и автопродление Let's Encrypt, wildcard-сертификаты через TXT-записи в DNS |
| **Аналитика** | Посещаемость по журналам nginx: запросы, посетители, трафик, ошибки, популярные страницы, источники. Без счётчиков и сторонних сервисов |
| **Оповещения** | Telegram: истекающие сертификаты, нехватка места и памяти, перегрузка, упавшие службы, всплески ошибок и трафика, новые письма в выбранных ящиках |
| **Новый сайт** | PHP (отдельный пользователь и пул PHP-FPM), статический сайт, прокси на приложение |
| **Git** | Выкладка сайта из GitHub, GitLab и других Git-серверов кнопкой или автоматически при отправке изменений |
| **Приложения** | Установка WordPress одной кнопкой: сайт, база и файлы |
| **Доступность** | Проверка каждого сайта раз в 5 минут: код ответа, время, доля времени в работе |
| **Конфигурация** | Редактор файлов nginx и Apache с проверкой перед применением и автоматическим откатом |
| **Базы данных** | Создание баз и пользователей MySQL и MariaDB, дампы, скачивание, восстановление из дампа |
| **Резервные копии** | Ежедневные копии файлов сайтов и баз по расписанию, выгрузка на Яндекс Диск, Nextcloud и другие хранилища WebDAV |
| **Мониторинг** | Процессор, оперативная память, диск, сеть, видеокарты NVIDIA, температура, список процессов, графики за час, сутки и неделю |
| **Безопасность** | Поиск вредоносного кода в файлах сайтов с карантином, проверка защиты с оценкой и списком действий, файрвол со страховкой от потери доступа, блокировка подбора паролей, автоустановка обновлений безопасности, сверка nginx, Apache и PHP с исправлениями уязвимостей |
| **Службы и Docker** | Состояние, перезапуск, перечитывание конфигурации, перезагрузка сервера; контейнеры Docker |
| **Планировщик** | Задания cron: добавление и удаление, просмотр остальных заданий сервера |
| **FTP** | Аккаунты ProFTPD, привязанные к каталогу одного сайта |
| **Почта и DNS** | Разбор почтовой очереди с объяснением простыми словами, автоочистка, список ящиков; проверка записей доменов: адрес, MX, SPF, DMARC |
| **Доступ и защита** | Несколько пользователей с ролями, свой домен для панели с HTTPS, двухфакторный вход, журнал действий |
| **Быстрый поиск** | Ctrl+K: разделы, домены, статьи справки |
| **Обновление** | Кнопка в панели или одна команда в терминале |
| **Ошибки и идеи** | Кнопки с жучком и лампочкой на каждой странице: сообщение разработчику с диагностикой, которую вы видите до отправки, ответ приходит прямо в панель |

![Аналитика сайта](docs/analytics.png)

![Оповещения в Telegram](docs/alerts.png)

![ИИ-помощник](docs/ai.png)

![Проверка защиты сервера](docs/security.png)

![Сообщение об ошибке с диагностикой](docs/feedback.png)

## Чего пока нет

Создание и удаление почтовых ящиков, редактирование DNS-зон на сервере, выгрузка копий на
Google Диск, веб-почта, файловый менеджер.
Эти службы на сервере продолжают работать как раньше. Недостающее в плане разработки.

## Как это устроено

- Веб-часть на PHP работает от отдельного пользователя без прав root.
- Все системные действия выполняет небольшой помощник с фиксированным списком команд.
- Существующие конфиги сайтов панель читает и не изменяет, пока вы сами не попросите.
- Перед заменой сертификата или файла настроек прежняя версия сохраняется, при ошибке возвращается.
- Панель ничего не отправляет наружу сама. Исключения: проверка новой версии на GitHub, Let's Encrypt
  и Telegram, если вы включили оповещения.
- ИИ-помощник выключен, пока вы не вставите ключ. После подключения выбранному поставщику уходят ваши вопросы
  и вывод выполненных команд; пароли, токены и ключи из вывода вырезаются. Доступ помощника к серверу
  включается отдельно, паролем администратора. Со своей моделью в локальной сети данные сеть не покидают.
- Сообщение об ошибке или идея уходят разработчику, только когда вы сами нажали «Отправить».
  Перед этим панель показывает весь пакет. Пароли, токены, ключи и почтовые адреса из него вырезаны,
  имена сайтов можно скрыть. Файлы сайтов, базы данных и письма не отправляются никогда.

## Требования

Linux с systemd, работающий nginx, PHP 7.4 или новее, доступ root по SSH, программы curl и tar.
Сразу после установки панель работает по HTTP и рассчитана на локальную сеть. Для доступа из интернета
подключите в «Настройках» свой домен с HTTPS и включите двухфакторный вход.

## Команды в терминале

| Команда | Что делает |
|---|---|
| `dewiar-panel update` | Обновляет панель до последней версии |
| `dewiar-panel address` | Показывает адрес панели |
| `dewiar-panel password` | Задаёт новый пароль администратора |
| `dewiar-panel ai-access on` | Разрешает ИИ-помощнику выполнять команды (`off` запрещает) |
| `dewiar-panel setup` | Заново задаёт адрес, порт, логин и пароль |
| `dewiar-panel status` | Показывает состояние службы панели |

## Лицензия

Код открыт **только для просмотра**. Его можно читать, изучать и проверять на безопасность.
Установка, использование, копирование и изменение требуют письменного разрешения
правообладателя. Полный текст: [LICENSE](LICENSE).

Запросы на использование и сообщения об уязвимостях: через контакты на https://dewiar.pro.
Об уязвимостях, пожалуйста, сообщайте лично, до публикации.

## Автор

Исаев Михаил Петрович, Dewiar. Код написан при участии ИИ-ассистента Claude (Anthropic).

Dewiar Server Panel — самостоятельная разработка. Она не содержит кода FASTPANEL и не связана
с его разработчиками. FASTPANEL — товарный знак его правообладателя.

---

<a id="english"></a>

# Dewiar Server Panel (English)

A web server control panel and an alternative to FASTPANEL. One command installs it on the same
server, and it immediately shows the sites, domains and certificates that are already configured.
Nothing has to be migrated.

```
curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash
```

A minute later the installer prints the address, login and password. Everything else happens in the browser.

> **Version 0.14.0, early.** The panel runs on the author's production server, but it has not yet
> been widely tested and has had no independent security audit. It manages the server with
> administrator privileges, so treat it accordingly. Use requires the author's permission, see "License".

## Why it exists

The FASTPANEL license servers stopped responding, and the panel no longer lets server owners in.
The sites keep running, but renewing a certificate, adding a site or changing settings without
a panel is inconvenient. Dewiar Server Panel covers these tasks and does not depend on any
external license server: if our website disappears, your panel keeps working.

## Install in a minute

1. Log in to the server over SSH as root.
2. Run:

   ```
   curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash
   ```

3. Open the address printed by the installer and sign in with the login and password it shows.

The installer asks no questions: it picks the address and a free port and generates a random password.
Existing sites, databases and settings are not changed. The panel can live next to FASTPANEL;
they do not interfere with each other.

**Updating:** the "Update panel" button in Settings; no terminal needed.
Login, password and settings are kept.

Step-by-step guide (in Russian): [Ustanovka.pdf](Ustanovka.pdf). The interface is currently in Russian.

## Features

| Area | What it does |
|---|---|
| **AI assistant** | Ask and delegate in plain language. The assistant reads logs, services and configs on its own; anything that changes the server runs only after you approve it. Attach screenshots, photos, PDF, Word or text files to a message. Bring a key from any provider (Anthropic, OpenAI, Google, DeepSeek, Groq, xAI, OpenRouter, Mistral) or your own model on the local network (vLLM, Ollama); proxy support |
| **Sites** | A card for every site in the live nginx configuration, including sites created in FASTPANEL |
| **SSL** | Let's Encrypt issue and auto-renewal, wildcard certificates through DNS TXT records |
| **Analytics** | Traffic from nginx logs: requests, visitors, bandwidth, errors, top pages, referrers. No tracking scripts, no third parties |
| **Alerts** | Telegram: expiring certificates, low disk and memory, overload, stopped services, error and traffic spikes, new mail in selected mailboxes |
| **New site** | PHP (own system user and PHP-FPM pool), static site, reverse proxy to an application |
| **Git** | Deploy a site from GitHub, GitLab or any Git server with a button or automatically on push |
| **Apps** | One-click WordPress: site, database and files |
| **Availability** | Every site checked every 5 minutes: status code, response time, uptime |
| **Configuration** | Editor for nginx and Apache files with a syntax check before applying and automatic rollback |
| **Databases** | Create MySQL and MariaDB databases and users, dumps, download, restore from a dump |
| **Backups** | Daily scheduled backups of site files and databases, upload to Yandex Disk, Nextcloud and other WebDAV storage |
| **Monitoring** | CPU, RAM, disk, network, NVIDIA GPUs, temperature, process list, charts for the last hour, day and week |
| **Security** | Malware scan of site files with quarantine, protection check with a score and to-do list, firewall with lock-out safety, brute-force blocking, automatic security updates, nginx, Apache and PHP checked against vulnerability fixes |
| **Services and Docker** | Status, restart, configuration reload, server reboot; Docker containers |
| **Scheduler** | Cron jobs: add and delete, read-only view of the server's other jobs |
| **FTP** | ProFTPD accounts confined to a single site directory |
| **Mail and DNS** | Mail queue and mailbox list; domain record checks: address, MX, SPF, DMARC |
| **Access and protection** | Multiple users with roles, your own domain for the panel with HTTPS, two-factor sign-in, action log |
| **Quick search** | Ctrl+K: sections, domains, help articles |
| **Updates** | A button in the panel or one command in the terminal |
| **Bugs and ideas** | Bug and lightbulb buttons on every page: a message to the developer with diagnostics you review before sending; the reply arrives inside the panel |

## Not there yet

Creating and deleting mailboxes, editing DNS zones on the server, uploading backups to
Google Drive, webmail, file manager.
These services keep running on the server as before. The missing parts are on the roadmap.

## How it works

- The PHP web part runs as a separate user without root privileges.
- All system actions go through a small helper with a fixed list of commands.
- Existing site configs are read and never changed unless you ask for it.
- Before a certificate or a config file is replaced, the previous version is saved and restored on error.
- The panel sends nothing outside on its own, except the version check on GitHub, Let's Encrypt,
  and Telegram if you enable alerts.
- The AI assistant is off until you add a key. Once connected, your questions and the output of executed
  commands go to the provider you chose; passwords, tokens and keys are stripped from the output. Server
  access for the assistant is enabled separately with the administrator password. With your own model on
  the local network nothing leaves it.
- A bug report or an idea goes to the developer only when you press "Send". The panel shows the
  whole package first. Passwords, tokens, keys and e-mail addresses are stripped, site names can be
  hidden. Site files, databases and mail are never sent.

## Requirements

Linux with systemd, a running nginx, PHP 7.4 or newer, root access over SSH, curl and tar.
Right after installation the panel serves plain HTTP and is meant for a local network. For access from the
internet, connect your own domain with HTTPS in Settings and turn on two-factor sign-in.

## Terminal commands

| Command | What it does |
|---|---|
| `dewiar-panel update` | Updates the panel to the latest version |
| `dewiar-panel address` | Prints the panel address |
| `dewiar-panel password` | Sets a new administrator password |
| `dewiar-panel ai-access on` | Lets the AI assistant run commands (`off` revokes it) |
| `dewiar-panel setup` | Sets address, port, login and password again |
| `dewiar-panel status` | Shows the panel service status |

## License

The code is **source-available for viewing only**. You may read it, study it and review its
security. Installing, using, copying or modifying it requires written permission from the
copyright holder. Full text: [LICENSE](LICENSE).

Usage requests and vulnerability reports: through the contacts at https://dewiar.pro.
Please report vulnerabilities privately before publishing them.

## Author

Mikhail Petrovich Isaev, Dewiar. The code was written with the help of the Claude AI assistant (Anthropic).

Dewiar Server Panel is an independent project. It contains no FASTPANEL code and is not
affiliated with its developers. FASTPANEL is a trademark of its owner.
