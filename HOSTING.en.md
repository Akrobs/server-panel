# Dewiar Server Panel for hosting providers

[Русский](HOSTING.md) · **English**

You can offer the panel to customers on VPS and dedicated servers: it installs with one command and no questions,
and your system either reads the address, login and password from a file or sets them itself.

The model is simple: **one server, one owner**. This is not shared hosting: the panel has no customer accounts
with plans and quotas.

## Unattended install

```bash
curl -fsSL https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/get.sh -o /root/get.sh
DEWIAR_PARTNER=your-code DEWIAR_STACK=1 DEWIAR_HTTPS=1 DEWIAR_CREDENTIALS_FILE=/root/dewiar-panel.txt bash /root/get.sh
```

The command exits with code 0 once the panel is installed and answering. Every variable is optional:

| Variable | What it does | Default |
| --- | --- | --- |
| `DEWIAR_PARTNER` | Your company code: lowercase letters, digits, dot, hyphen, 2–40 characters. Lets the author see how many installs came from you | none |
| `DEWIAR_STACK=1` | Installs PHP for sites and MariaDB right away. Adds a few minutes | the customer installs them from the panel |
| `DEWIAR_HTTPS=1` | Encrypts panel access right away: HTTPS on the server address with a self-signed certificate. Falls back to HTTP and says so if it cannot be enabled | HTTP |
| `DEWIAR_CREDENTIALS_FILE` | Absolute path of a root-only file for the address, login and password | printed on screen only |
| `DEWIAR_LOGIN` | Admin login: lowercase, 3–32 characters | `dewiar` |
| `DEWIAR_PASSWORD` | Admin password, at least 10 characters. A password you set is not printed | random |
| `DEWIAR_PORT` | Panel port, free, 1024–65535 | first free from 37890 |
| `DEWIAR_BIND` | IPv4 address the panel listens on | the server's first address |

An unsuitable value does not stop the install: the default is used and the output says so. Values are matched
against strict patterns and are never executed.

Requirements: Debian or Ubuntu with systemd, root access, outbound access to github.com and dewiar.pro.

## Important

- **HTTPS from the first login.** With `DEWIAR_HTTPS=1` the panel answers on `https://address:port` with a
  self-signed certificate, so the customer's browser warns on the first visit; the certificate fingerprint is in
  the credentials file. The warning goes away once the customer attaches a domain in Settings. Without the
  variable the panel answers over HTTP; enable later with `dewiar-panel https-on`.
- **License.** The code is open but the license is not free: see [LICENSE](LICENSE). Offering the panel to
  customers as part of a service requires the author's license. Contact the author through an issue here.
- **What the panel reports to the author** once a day: panel version, OS and PHP version, time zone, number of
  sites, whether the AI assistant and Telegram are connected, and the partner code if set. No site names,
  addresses or content. The server owner can opt out in Settings.
- **Not there yet:** mailbox management, webmail, DNS zone editing, customer accounts with plans, an independent
  security audit. The panel is early and runs with administrator rights.

The interface is in Russian. We are looking for first hosting partners for a pilot.
