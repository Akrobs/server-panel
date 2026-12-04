#!/usr/bin/env bash
# Dewiar Server Panel — установка и обновление. Запускать от root.
#   bash install.sh             новая установка без вопросов или обновление
#   bash install.sh --ask       задать адрес, порт, логин и пароль вручную
#   bash install.sh --password  сменить пароль администратора
#   bash install.sh --uninstall удалить панель (сайты, их файлы, базы и сертификаты остаются)
set -euo pipefail
# Если какой-то шаг завершился ошибкой, говорим об этом прямо: раньше установка обрывалась без объяснений.
trap 'rc=$?; echo >&2; echo "Установка прервана: шаг завершился ошибкой (строка $LINENO, код $rc)." >&2; echo "Панель могла установиться не полностью. Запустите установку ещё раз: она продолжит с того же места и пароль не потеряется." >&2; echo "Если ошибка повторяется, пришлите автору текст выше: https://github.com/dwr-git/dewiar-server-panel" >&2' ERR

[ "$(id -u)" = "0" ] || { echo "Запустите от root: sudo bash install.sh"; exit 1; }
SRC="$(cd "$(dirname "$0")" && pwd)"
APP=/opt/dewiar-panel
LIB=/usr/local/lib/dewiar-panel
ETC=/etc/dewiar-panel
DATA=/var/lib/dewiar-panel
PUSER=dewiar-panel
MODE="${1:-}"

# Смена адреса и порта при включённом HTTPS по адресу сервера сломала бы его настройку nginx: сначала его нужно отключить
if [ "$MODE" = "--ask" ] && [ -s /etc/dewiar-panel/https ]; then
  echo "Включён HTTPS по адресу сервера. Сначала отключите его: dewiar-panel https-off — затем повторите dewiar-panel setup."; exit 1
fi

# Удаление панели — отдельный режим. Убирается только сама панель: то, что она создала для сайтов, остаётся и работает.
# Пути записаны явно, а не через переменные: в команде удаления не должно быть ничего, что может оказаться пустым.
if [ "$MODE" = "--uninstall" ]; then
  [ -d /opt/dewiar-panel ] || [ -f /etc/systemd/system/dewiar-panel.service ] || { echo "Панель на этом сервере не установлена."; exit 1; }
  echo "Удаление Dewiar Server Panel."
  echo "  Будут удалены: программа панели, её службы и таймеры, право sudo для панели, команда dewiar-panel."
  echo "  Останутся и продолжат работать: сайты, их файлы и базы данных, настройки nginx и PHP для сайтов."
  echo "  Останутся на диске: настройки панели и сертификаты (/etc/dewiar-panel), данные и копии (/var/lib/dewiar-panel, /var/backups/dewiar-panel)."
  echo "  Перестанут работать: оповещения, проверки доступности, копии по расписанию. Продление сертификатов проверьте отдельно."
  if [ "${2:-}" != "--yes" ]; then
    read -r -p "Чтобы продолжить, введите слово «удалить»: " answer
    [ "$answer" = "удалить" ] || { echo "Отменено, ничего не изменено."; exit 1; }
  fi
  # Вход в панель по домену идёт через nginx: убираем этот адрес, пока помощник ещё на месте
  [ -x /usr/local/sbin/dewiar-helper ] && [ -s /etc/dewiar-panel/domain ] && /usr/local/sbin/dewiar-helper panel-domain-off >/dev/null 2>&1 || true
  for unit in dewiar-panel.service dewiar-metrics.timer dewiar-alerts.timer dewiar-backup.timer dewiar-widget.service dewiar-dbtool.service; do
    systemctl disable --now "$unit" >/dev/null 2>&1 || true
  done
  rm -f /etc/systemd/system/dewiar-panel.service /etc/systemd/system/dewiar-metrics.service /etc/systemd/system/dewiar-metrics.timer \
        /etc/systemd/system/dewiar-alerts.service /etc/systemd/system/dewiar-alerts.timer /etc/systemd/system/dewiar-backup.service \
        /etc/systemd/system/dewiar-backup.timer /etc/systemd/system/dewiar-widget.service /etc/systemd/system/dewiar-dbtool.service
  systemctl daemon-reload >/dev/null 2>&1 || true
  rm -f /etc/sudoers.d/dewiar-panel /usr/local/sbin/dewiar-helper /usr/local/sbin/dewiar-panel
  rm -rf /opt/dewiar-panel /usr/local/lib/dewiar-panel
  echo "Панель удалена. Сайты работают как раньше."
  echo "Поставить снова: curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh | bash — настройки и сайты подхватятся."
  echo "Исходники установщика остались в /usr/local/src/dewiar-panel, настройки — в /etc/dewiar-panel. Удаляйте их вручную, только если панель больше не нужна:"
  echo "сертификаты сайтов, созданных в панели, лежат в /etc/dewiar-panel/ssl, и без них эти сайты перестанут открываться по HTTPS."
  exit 0
fi

echo "== Dewiar Server Panel $(cat "$SRC/VERSION" 2>/dev/null): установка =="

# 1. PHP для самой панели (не зависит от PHP сайтов)
find_php() {
  local c
  for c in "$(command -v php 2>/dev/null || true)" /opt/php8*/bin/php /opt/php7*/bin/php /usr/bin/php8* /usr/bin/php7*; do
    [ -n "$c" ] && [ -x "$c" ] || continue
    if "$c" -d disable_functions= -r 'exit(PHP_VERSION_ID>=70400 && function_exists("proc_open") && function_exists("json_encode") && function_exists("session_start") && function_exists("mb_substr") ? 0 : 1);' 2>/dev/null; then
      echo "$c"; return 0
    fi
  done
  return 1
}
APT_FRESH=0
apt_fresh() { # на свежей системе списки пакетов могут быть пустыми: обновляем их один раз
  [ "$APT_FRESH" = "1" ] || { apt-get update -qq >/dev/null 2>&1 || true; APT_FRESH=1; }
}
apt_get() { apt_fresh; DEBIAN_FRONTEND=noninteractive apt-get install -y "$@" >/dev/null 2>&1; }
PHP="$(find_php)" || {
  if command -v apt-get >/dev/null; then
    echo "Устанавливаю PHP для панели (php-cli, php-mbstring)…"
    apt_get php-cli php-mbstring || true
  fi
  PHP="$(find_php)" || { echo "Не найден PHP 7.4+ с модулем mbstring. Установите: apt install php-cli php-mbstring"; exit 1; }
}
# 2. Веб-сервер. На чистой системе nginx ставится сам: панель управляет сайтами через него.
CLEAN=0
if ! command -v nginx >/dev/null; then
  if command -v apt-get >/dev/null; then
    echo "nginx на сервере нет (чистая система): устанавливаю nginx…"
    apt_get nginx || true
    systemctl enable --now nginx >/dev/null 2>&1 || true
    CLEAN=1
  fi
  command -v nginx >/dev/null || {
    echo "Не удалось установить nginx автоматически."
    echo "Установите его вручную и запустите установку панели ещё раз:"
    echo "  apt update && apt install -y nginx"
    exit 1
  }
fi
# Мелкие программы, без которых не работают сертификаты, обновление и связь с интернетом
if command -v apt-get >/dev/null; then
  NEED=""
  command -v curl >/dev/null || NEED="$NEED curl"
  command -v tar >/dev/null || NEED="$NEED tar"
  command -v crontab >/dev/null || NEED="$NEED cron"
  command -v openssl >/dev/null || NEED="$NEED openssl"
  command -v gzip >/dev/null || NEED="$NEED gzip"
  command -v zip >/dev/null || NEED="$NEED zip"
  command -v unzip >/dev/null || NEED="$NEED unzip"
  command -v dig >/dev/null || NEED="$NEED dnsutils"
  command -v ss >/dev/null || NEED="$NEED iproute2"
  command -v ps >/dev/null || NEED="$NEED procps"
  command -v runuser >/dev/null || NEED="$NEED util-linux"
  [ -d /etc/ssl/certs ] || NEED="$NEED ca-certificates"
  if [ -n "$NEED" ]; then
    echo "Устанавливаю недостающее:$NEED…"
    # shellcheck disable=SC2086
    apt_get $NEED || echo "ВНИМАНИЕ: не удалось установить:$NEED. Установите вручную: apt install$NEED"
  fi
fi
if ! command -v sudo >/dev/null; then
  echo "Устанавливаю sudo…"
  (apt-get install -y sudo || yum install -y sudo || dnf install -y sudo) >/dev/null
fi

gen_pass() { head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | cut -c1-16; }
ask_pass() { # пустой ввод = сгенерировать
  local p1 p2
  while :; do
    read -r -s -p "Новый пароль (Enter — сгенерировать автоматически): " p1; echo >&2
    if [ -z "$p1" ]; then PPASS="$(gen_pass)"; SHOWPASS=1; return; fi
    read -r -s -p "Пароль ещё раз: " p2; echo >&2
    if [ "$p1" = "$p2" ] && [ "${#p1}" -ge 10 ]; then PPASS="$p1"; SHOWPASS=0; return; fi
    echo "Пароли не совпали или пароль короче 10 символов." >&2
  done
}
write_config() {
  install -d -m 750 -o root -g "$PUSER" "$ETC"
  PANEL_LOGIN="$PLOGIN" PANEL_PASS="$PPASS" PANEL_DATA="$DATA" PANEL_CFG="$ETC/config.php" "$PHP" -r '
    $f = getenv("PANEL_CFG");
    $old = is_file($f) ? include $f : [];   // остальные настройки сохраняем: иначе смена пароля молча выключала двухфакторный вход владельца
    $c = ["login" => getenv("PANEL_LOGIN"), "pass_hash" => password_hash(getenv("PANEL_PASS"), PASSWORD_DEFAULT), "data_dir" => getenv("PANEL_DATA")] + (is_array($old) ? $old : []);
    file_put_contents($f, "<?php\nreturn " . var_export($c, true) . ";\n");'
  chown root:"$PUSER" "$ETC/config.php"; chmod 640 "$ETC/config.php"
}

# Смена пароля — отдельный короткий режим
if [ "$MODE" = "--password" ]; then
  [ -f "$ETC/config.php" ] || { echo "Панель ещё не установлена."; exit 1; }
  PLOGIN="$("$PHP" -r '$c = require "'"$ETC"'/config.php"; echo $c["login"];')"
  ask_pass; write_config
  rm -f "$DATA/login-throttle.json" "$DATA"/sessions/sess_* 2>/dev/null || true   # снимаем блокировку входа и закрываем открытые сеансы
  echo "Пароль для входа «$PLOGIN» изменён."
  [ "$SHOWPASS" = "1" ] && echo "Новый пароль: $PPASS"
  exit 0
fi

# 2. Параметры. При обновлении сохраняются, при новой установке подбираются сами.
SHOWPASS=0
FIRSTPASS="$ETC/initial-password"   # логин и пароль первой установки, пока они не показаны на экране
RESUME=0
REWRITE=0
if [ -f "$ETC/config.php" ] && [ -f "$ETC/listen" ] && [ "$MODE" != "--ask" ]; then
  LISTEN="$(cat "$ETC/listen")"
  NEWCFG=0
  if [ -s "$FIRSTPASS" ]; then   # прошлая установка оборвалась до конца: пароль ещё никому не показан
    echo "Найдена незавершённая установка: продолжаю. Логин и пароль будут показаны в конце."
    PLOGIN="$(sed -n 1p "$FIRSTPASS")"; PPASS="$(sed -n 2p "$FIRSTPASS")"; RESUME=1
  elif [ ! -f /etc/systemd/system/dewiar-panel.service ] && [ ! -f /etc/sudoers.d/dewiar-panel ]; then
    # Настройки есть, а службы и правила sudo нет: установка прежней версии оборвалась, пароль был создан, но не показан.
    # Войти в панель ещё никто не мог, поэтому создаём пароль заново и покажем его в конце.
    echo "Найдена незавершённая установка: продолжаю. Пароль создан заново и будет показан в конце."
    PLOGIN="$("$PHP" -r '$c = require "'"$ETC"'/config.php"; echo $c["login"];')"
    PPASS="$(gen_pass)"; RESUME=1; REWRITE=1
  else
    echo "Найдена установленная панель: обновляю файлы, логин, пароль и адрес не меняю."
  fi
else
  BIND="$(hostname -I 2>/dev/null | awk '{print $1}')"; BIND="${BIND:-127.0.0.1}"
  PORT=37890
  while ss -ltn 2>/dev/null | awk '{print $4}' | grep -q ":$PORT\$"; do PORT=$((PORT + 1)); done
  PLOGIN=dewiar
  # Установка без вопросов из чужой системы (хостинг, свой сценарий): параметры можно передать переменными окружения.
  # Неподходящее значение не останавливает установку: берётся значение по умолчанию и об этом сказано в выводе. См. HOSTING.md
  if [ -n "${DEWIAR_BIND:-}" ]; then
    if printf '%s' "$DEWIAR_BIND" | grep -Eq '^[0-9]{1,3}(\.[0-9]{1,3}){3}$'; then BIND="$DEWIAR_BIND"; else echo "DEWIAR_BIND: нужен адрес вида 203.0.113.5; оставляю $BIND"; fi
  fi
  if [ -n "${DEWIAR_PORT:-}" ]; then
    if printf '%s' "$DEWIAR_PORT" | grep -Eq '^[0-9]{4,5}$' && [ "$DEWIAR_PORT" -ge 1024 ] && [ "$DEWIAR_PORT" -le 65535 ] \
       && ! ss -ltn 2>/dev/null | awk '{print $4}' | grep -q ":$DEWIAR_PORT\$"; then PORT="$DEWIAR_PORT"
    else echo "DEWIAR_PORT: нужен свободный порт от 1024 до 65535; оставляю $PORT"; fi
  fi
  if [ -n "${DEWIAR_LOGIN:-}" ]; then
    if printf '%s' "$DEWIAR_LOGIN" | grep -Eq '^[a-z][a-z0-9_.-]{2,31}$'; then PLOGIN="$DEWIAR_LOGIN"; else echo "DEWIAR_LOGIN: латиница в нижнем регистре, от 3 до 32 знаков; оставляю $PLOGIN"; fi
  fi
  if [ "$MODE" = "--ask" ]; then
    read -r -p "Адрес, на котором откроется панель [$BIND]: " v; BIND="${v:-$BIND}"
    read -r -p "Порт [$PORT]: " v; PORT="${v:-$PORT}"
    read -r -p "Логин администратора [$PLOGIN]: " v; PLOGIN="${v:-$PLOGIN}"
    ask_pass
  elif [ -n "${DEWIAR_PASSWORD:-}" ] && [ "${#DEWIAR_PASSWORD}" -ge 10 ]; then
    PPASS="$DEWIAR_PASSWORD"; SHOWPASS=0   # пароль задал тот, кто запускает установку: на экран его не выводим
  else
    [ -n "${DEWIAR_PASSWORD:-}" ] && echo "DEWIAR_PASSWORD короче 10 знаков: пароль создан автоматически и показан в конце."
    PPASS="$(gen_pass)"; SHOWPASS=1
  fi
  LISTEN="$BIND:$PORT"
  NEWCFG=1
fi

# 3. Пользователь и каталоги
id "$PUSER" >/dev/null 2>&1 || useradd --system --home-dir "$DATA" --shell /usr/sbin/nologin "$PUSER"
install -d -m 755 "$APP" "$LIB"
install -d -m 750 -o root -g "$PUSER" "$ETC"
install -d -m 700 -o "$PUSER" -g "$PUSER" "$DATA" "$DATA/sessions"
install -d -m 700 -o root -g root "$ETC/sites" "$ETC/ssl"
install -d -m 755 -o root -g root /var/lib/dewiar-sockets

rm -rf "$APP/public" "$APP/lib" "$APP/widget"
cp -r "$SRC/app/public" "$SRC/app/lib" "$APP/"
rm -f "$APP/lib/pages2.php"   # файл прежних версий: его функции разнесены по lib/pages_*.php
[ -d "$SRC/widget" ] && cp -r "$SRC/widget" "$APP/widget"   # служба ИИ-виджета: запускается, только если виджет включён для сайта
cp "$SRC/VERSION" "$APP/VERSION"
[ -f "$SRC/HUB" ] && cp "$SRC/HUB" "$APP/HUB"
[ -f "$SRC/POLICY" ] && cp "$SRC/POLICY" "$APP/POLICY"
chown -R root:root "$APP"; chmod -R a+rX,go-w "$APP"
rm -f "$DATA"/cache-*.json

# Помощник состоит из нескольких файлов, и helper.php подключает их все: копируем каждый, а не по списку.
# Забытый в списке файл однажды уже оставил панель без помощника (0.39.1), поэтому списка здесь больше нет.
for f in "$SRC"/helper/*.php; do
  install -m 700 -o root -g root "$f" "$LIB/$(basename "$f")"
done
# Гео-база «IP → страна» для карты на «Экране»: лежит рядом с помощником, скачивать её серверу не нужно
[ -f "$SRC/helper/geo-ip4.bin" ] && install -m 600 -o root -g root "$SRC/helper/geo-ip4.bin" "$LIB/geo-ip4.bin"
cat > /usr/local/sbin/dewiar-helper <<EOF
#!/bin/sh
exec "$PHP" -d disable_functions= -d open_basedir= "$LIB/helper.php" "\$@"
EOF
chown root:root /usr/local/sbin/dewiar-helper; chmod 700 /usr/local/sbin/dewiar-helper

if [ "$NEWCFG" = "1" ] || [ "$REWRITE" = "1" ]; then
  write_config
  echo "$LISTEN" > "$ETC/listen"
  if [ "$SHOWPASS" = "1" ] || [ "$REWRITE" = "1" ]; then   # пароль создан автоматически: храним до показа на экране, чтобы сбой дальше его не потерял
    ( umask 077; printf '%s\n%s\n' "$PLOGIN" "$PPASS" > "$FIRSTPASS" ); chown root:root "$FIRSTPASS"; chmod 600 "$FIRSTPASS"
  fi
fi
chown root:"$PUSER" "$ETC/config.php" "$ETC/listen"; chmod 640 "$ETC/config.php" "$ETC/listen"

# Команда dewiar-panel для терминала
cat > /usr/local/sbin/dewiar-panel <<'CLI'
#!/bin/sh
REPO="dwr-git/dewiar-server-panel"
SRC="/usr/local/src/dewiar-panel"
case "${1:-}" in
  update)   curl -fsSL "https://raw.githubusercontent.com/$REPO/main/get.sh" | bash ;;
  version)  cat /opt/dewiar-panel/VERSION ;;
  status)   systemctl status dewiar-panel --no-pager ;;
  restart)  systemctl restart dewiar-panel && echo "Панель перезапущена." ;;
  address)  if [ -s /etc/dewiar-panel/https ]; then echo "https://$(cat /etc/dewiar-panel/https)"; else echo "http://$(cat /etc/dewiar-panel/listen)"; fi ;;
  https-on)  /usr/local/sbin/dewiar-helper panel-https-on ;;
  https-off) /usr/local/sbin/dewiar-helper panel-https-off ;;
  password) bash "$SRC/install.sh" --password ;;
  setup)    bash "$SRC/install.sh" --ask ;;
  2fa-off)  /usr/local/sbin/dewiar-helper totp-off ;;
  domain-off) /usr/local/sbin/dewiar-helper panel-domain-off ;;
  uninstall) bash "$SRC/install.sh" --uninstall "${2:-}" ;;
  ai-access) case "${2:-}" in
               on)  echo '{"on":true}'  | /usr/local/sbin/dewiar-helper ai-exec-mode terminal ;;
               off) echo '{"on":false}' | /usr/local/sbin/dewiar-helper ai-exec-mode terminal ;;
               *)   echo "dewiar-panel ai-access on|off — разрешить или запретить ИИ-помощнику выполнять команды" ;;
             esac ;;
  *) echo "Dewiar Server Panel $(cat /opt/dewiar-panel/VERSION 2>/dev/null)"
     echo "  dewiar-panel update     обновить до последней версии"
     echo "  dewiar-panel version    показать установленную версию"
     echo "  dewiar-panel address    показать адрес панели"
     echo "  dewiar-panel password   сменить пароль администратора"
     echo "  dewiar-panel ai-access on|off  доступ ИИ-помощника к серверу"
     echo "  dewiar-panel setup      задать адрес, порт, логин и пароль заново"
     echo "  dewiar-panel 2fa-off    выключить двухфакторный вход (если потерян телефон)"
     echo "  dewiar-panel https-on   зашифровать вход без домена, своим сертификатом (https-off — вернуть)"
     echo "  dewiar-panel domain-off отключить доступ к панели по домену"
     echo "  dewiar-panel status     состояние службы панели"
     echo "  dewiar-panel restart    перезапустить панель"
     echo "  dewiar-panel uninstall  удалить панель; сайты, базы и сертификаты остаются" ;;
esac
CLI
chown root:root /usr/local/sbin/dewiar-panel; chmod 755 /usr/local/sbin/dewiar-panel

# 4. Право панели вызывать помощник (и только его)
#    Строка «!requiretty» нужна классическому sudo там, где администратор включил requiretty. В sudo-rs
#    (sudo по умолчанию в Ubuntu 25.10 и новее) такой настройки нет: он отклоняет файл целиком, поэтому там пишем правило без неё.
command -v visudo >/dev/null 2>&1 || apt_get sudo || true
TMP="$(mktemp)"
printf 'Defaults:%s !requiretty\n%s ALL=(root) NOPASSWD: /usr/local/sbin/dewiar-helper\n' "$PUSER" "$PUSER" > "$TMP"
if ! visudo -cf "$TMP" >/dev/null 2>&1; then
  printf '%s ALL=(root) NOPASSWD: /usr/local/sbin/dewiar-helper\n' "$PUSER" > "$TMP"
  if ! SUDOERR="$(visudo -cf "$TMP" 2>&1)"; then
    rm -f "$TMP"
    echo "Не удалось настроить право панели вызывать помощник: visudo не принял правило." >&2
    echo "$SUDOERR" >&2
    exit 1
  fi
fi
install -m 440 -o root -g root "$TMP" /etc/sudoers.d/dewiar-panel; rm -f "$TMP"

# 5. acme.sh — клиент Let's Encrypt с автопродлением
if [ ! -x /root/.acme.sh/acme.sh ]; then
  echo "Устанавливаю acme.sh (сертификаты Let's Encrypt)…"
  T="$(mktemp -d)"
  if curl -fsSL https://github.com/acmesh-official/acme.sh/archive/refs/heads/master.tar.gz | tar xz -C "$T" \
     && (cd "$T"/acme.sh-master && ./acme.sh --install --home /root/.acme.sh >/dev/null 2>&1); then
    /root/.acme.sh/acme.sh --home /root/.acme.sh --set-default-ca --server letsencrypt >/dev/null
  else
    echo "ВНИМАНИЕ: acme.sh установить не удалось (нужны curl, tar, cron и доступ к github.com)."
    echo "Панель заработает, но выпуск SSL будет недоступен. Повторите установку позже."
  fi
  rm -rf "$T"
fi

# 6. Службы и таймеры
cat > /etc/systemd/system/dewiar-panel.service <<EOF
[Unit]
Description=Dewiar Server Panel
After=network.target

[Service]
User=$PUSER
Group=$PUSER
Environment=PHP_CLI_SERVER_WORKERS=4
ExecStart=$PHP -d disable_functions= -d open_basedir= -d display_errors=0 -d log_errors=1 -d post_max_size=32M -d upload_max_filesize=32M -d memory_limit=256M -S $LISTEN -t $APP/public $APP/public/router.php
Restart=always
RestartSec=2

[Install]
WantedBy=multi-user.target
EOF
cat > /etc/systemd/system/dewiar-metrics.service <<EOF
[Unit]
Description=Dewiar Server Panel: сбор метрик

[Service]
Type=oneshot
User=$PUSER
ExecStart=$PHP -d disable_functions= -d open_basedir= $APP/lib/collect.php
EOF
cat > /etc/systemd/system/dewiar-metrics.timer <<EOF
[Unit]
Description=Dewiar Server Panel: сбор метрик раз в минуту

[Timer]
OnCalendar=minutely
AccuracySec=5s

[Install]
WantedBy=timers.target
EOF
cat > /etc/systemd/system/dewiar-backup.service <<EOF
[Unit]
Description=Dewiar Server Panel: резервная копия сайтов и баз

[Service]
Type=oneshot
Nice=10
IOSchedulingClass=idle
ExecStart=/usr/local/sbin/dewiar-helper backup-run
EOF
cat > /etc/systemd/system/dewiar-alerts.service <<EOF
[Unit]
Description=Dewiar Server Panel: проверки для оповещений

[Service]
Type=oneshot
Nice=10
ExecStart=/usr/local/sbin/dewiar-helper alerts-run
EOF
cat > /etc/systemd/system/dewiar-alerts.timer <<EOF
[Unit]
Description=Dewiar Server Panel: проверки для оповещений каждые 5 минут

[Timer]
OnCalendar=*:0/5
AccuracySec=10s

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload
systemctl enable --now dewiar-metrics.timer dewiar-alerts.timer >/dev/null 2>&1
systemctl enable dewiar-panel >/dev/null 2>&1
systemctl restart dewiar-panel
systemctl try-restart dewiar-widget >/dev/null 2>&1 || true   # служба ИИ-виджета, если она включена
sleep 1
if ! systemctl is-active --quiet dewiar-panel; then
  echo "Служба панели не запустилась. Журнал: journalctl -u dewiar-panel -n 30"
  [ -s "$FIRSTPASS" ] && echo "Пароль не потерян: после устранения причины запустите установку ещё раз, он будет показан в конце."
  exit 1
fi

echo
echo "=============================================================="
if [ "$RESUME" = "1" ]; then NEWCFG=1; SHOWPASS=1; fi   # установка продолжена после сбоя: показываем всё как при первой
if [ "$NEWCFG" = "1" ]; then echo "  Dewiar Server Panel $(cat "$APP/VERSION") установлена"; else echo "  Dewiar Server Panel обновлена до версии $(cat "$APP/VERSION")"; fi
# HTTPS с первого входа: новая установка с DEWIAR_HTTPS=1 сразу шифрует соединение своим сертификатом (см. HOSTING.md)
ADDR="http://$LISTEN"
HTTPS_NOTE=""
if [ "$NEWCFG" = "1" ] && [ "${DEWIAR_HTTPS:-}" = "1" ] && [ ! -s "$ETC/https" ]; then
  if HTTPS_OUT="$(/usr/local/sbin/dewiar-helper panel-https-on 2>&1)"; then
    HTTPS_NOTE="$(printf '%s\n' "$HTTPS_OUT" | grep -E 'Сертификат свой|Отпечаток' || true)"
  else
    HTTPS_NOTE="HTTPS включить не удалось, панель работает по HTTP: $(printf '%s' "$HTTPS_OUT" | tail -n 1)"
  fi
fi
[ -s "$ETC/https" ] && ADDR="https://$(cat "$ETC/https")"
echo "  Адрес:   $ADDR"
if [ "$NEWCFG" = "1" ]; then
  echo "  Логин:   $PLOGIN"
  [ "$SHOWPASS" = "1" ] && echo "  Пароль:  $PPASS"
fi
echo "=============================================================="
[ -n "$HTTPS_NOTE" ] && printf '%s\n' "$HTTPS_NOTE"
# Установка без человека у экрана (cloud-init, сценарий хостинга): адрес, логин и пароль кладём в файл, доступный только root
if [ "$NEWCFG" = "1" ] && [ -n "${DEWIAR_CREDENTIALS_FILE:-}" ]; then
  case "$DEWIAR_CREDENTIALS_FILE" in
    /*) if ( umask 077; printf 'Dewiar Server Panel\nАдрес:  %s\nЛогин:  %s\nПароль: %s\n%s\n' "$ADDR" "$PLOGIN" "$PPASS" "$HTTPS_NOTE" > "$DEWIAR_CREDENTIALS_FILE" ) 2>/dev/null; then
          chmod 600 "$DEWIAR_CREDENTIALS_FILE"; echo "Адрес, логин и пароль записаны в $DEWIAR_CREDENTIALS_FILE (читает только root). Удалите файл, когда передадите их владельцу."
        else echo "Не удалось записать $DEWIAR_CREDENTIALS_FILE: проверьте, что каталог существует."; fi ;;
    *) echo "DEWIAR_CREDENTIALS_FILE: нужен полный путь, например /root/dewiar-panel.txt; файл не создан." ;;
  esac
fi
# Код партнёра (хостинга, который поставил панель): одна строка, по ней автор видит, сколько установок пришло от партнёра
if [ -n "${DEWIAR_PARTNER:-}" ] && [ ! -f "$ETC/partner" ]; then
  if printf '%s' "$DEWIAR_PARTNER" | grep -Eq '^[a-z0-9][a-z0-9._-]{1,39}$'; then
    printf '%s\n' "$DEWIAR_PARTNER" > "$ETC/partner"; chown root:"$PUSER" "$ETC/partner"; chmod 640 "$ETC/partner"
  else echo "DEWIAR_PARTNER: латиница в нижнем регистре, цифры, точка и дефис, от 2 до 40 знаков; код не сохранён."; fi
fi
# Чистый сервер под ключ: PHP для сайтов и MariaDB ставятся сразу, чтобы владелец мог создать сайт с первой минуты
if [ "$NEWCFG" = "1" ] && [ "${DEWIAR_STACK:-}" = "1" ] && [ -x /usr/local/sbin/dewiar-helper ]; then
  echo "DEWIAR_STACK=1: ставлю PHP для сайтов и MariaDB, это займёт несколько минут…"
  for part in php mariadb; do
    /usr/local/sbin/dewiar-helper stack-install "$part" >/dev/null 2>&1 && echo "  $part: установлено" || echo "  $part: не получилось, поставьте кнопкой в панели («Первые шаги»)"
  done
fi
rm -f "$FIRSTPASS"   # пароль показан: копию на диске больше не храним
if [ "$NEWCFG" = "1" ]; then
  [ "$SHOWPASS" = "1" ] && echo "Сохраните пароль: он показан один раз. Сменить: dewiar-panel password"
  echo "При первом входе панель получит бесплатную лицензию на dewiar.pro: ИИ-помощник и оповещения заработают сразу."
  echo "Автору сообщаются версия панели, система, часовой пояс и число сайтов. Отказаться: «Настройки» → «Лицензия»."
  [ -f "$ETC/partner" ] && echo "Также сообщается код партнёра, который поставил панель: $(cat "$ETC/partner")."
  if [ -s "$ETC/https" ]; then :; else
  case "${LISTEN%%:*}" in
    10.*|192.168.*|172.1[6-9].*|172.2[0-9].*|172.3[01].*|127.*) ;;
    *) echo "ВНИМАНИЕ: адрес панели доступен из интернета, а панель работает по HTTP."
       echo "Закройте порт ${LISTEN##*:} файрволом для всех, кроме своих адресов." ;;
  esac
  fi
fi
if [ "$CLEAN" = "1" ]; then
  echo "Сервер был чистым: установлен только nginx. PHP для сайтов и базу данных MariaDB"
  echo "поставьте кнопками на главной странице панели, блок «Первые шаги»."
  echo "Остальное (Git, FTP, Docker и другое) ставится там же: «Сервер» → «Компоненты»."
fi
echo "Обновление: кнопка в разделе «Настройки» панели или команда dewiar-panel update"
