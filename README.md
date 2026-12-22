# Chabad Mail

A Gmail-style email client for a Chabad house: tracked, personal email to your community, with its own contact book. Runs on **your own server**, two ways:

- **On your WordPress site** at **yoursite.org/mail** (a plugin). Uses CiviCRM if the site has it, otherwise its own Contacts.
- **On its own, without WordPress** at an address like **mail.yoursite.org**. Needs only PHP and one MySQL database.

What it does:

- **Contacts:** name, title, organization, phone, address, birthday, Hebrew name, notes and groups, plus every email, open and click. Import from a spreadsheet (CSV), or from what your site already has (WordPress users, GiveWP donors, WooCommerce customers, CiviCRM). People you email are added for you. **CiviCRM is optional**; if your site has it, Chabad Mail can use it instead.
- **See who read it:** opens and link clicks for every person, with security scanners filtered out, plus where each one came from (city, internet provider, device), looked up on your own server.
- **Click any name** for the whole person: engagement score, every email and conversation, birthday, notes (and gifts and events from GiveWP or CiviCRM when you have them).
- **Personal emails at scale:** “Send separately” gives up to 300 people their own email with “Hi Sarah,”, each tracked on its own. Email a whole group by typing its name.
- **Gmail inboxes (optional):** all your Gmail / Google Workspace addresses (rabbi@, info@ …) in one inbox, each email labeled with the address it came to. Not on Gmail? It still sends and tracks.
- **Outgoing mail your way:** Gmail, your website’s own email (or WordPress mail plugin), SMTP2GO, Amazon SES, or any mail server. Chosen in Settings, with a test button.
- **People:** your most engaged readers, a “Cooling off” list, and a one-click nudge to regular readers who missed your last email.
- **Send later, never on Shabbat;** snooze, follow-up reminders, templates, signatures per address, undo send.
- **Phone app** you can install, with private notifications for opens and clicks, switched on and off per phone.
- **Activity** shows everything that happens: opens, clicks, deliveries, and every action you take, including any send that failed and why.
- **Send from ChatGPT** (optional): ask ChatGPT to write and send a tracked email; it asks you before every send.
- Your mail and contacts never go anywhere else.

## Install

Read **[SETUP.md](SETUP.md)**. If you use Claude, tell it: *“Install Chabad Mail on my site using SETUP.md.”*

No CRM is needed. Already use one, or an email service it doesn't know? Tell Claude: *“Install Chabad Mail and adapt it to our CRM and our email.”* SETUP.md shows it where.

- **WordPress:** download `chabad-mail-plugin.zip`, then WordPress → Plugins → Add New → Upload Plugin → activate → Settings → Chabad Mail.
- **Without WordPress:** download `chabad-mail-standalone.zip`, unzip it into an empty folder that a subdomain points to (like `mail.yoursite.org`), make an empty MySQL database, and open the address. The installer asks for the rest.

## What’s in this package

| Path | What it is |
|---|---|
| `cb-mail/` | Chabad Mail itself. As a WordPress plugin: copy to `wp-content/plugins/cb-mail`. |
| `standalone/` | The parts that let `cb-mail/` run without WordPress: installer, sign-in, settings pages, background jobs. The release zip puts `cb-mail/` inside it. |
| `SETUP.md` | Step-by-step setup, written for Claude or a web person. |
| `extras/civicrm-smtp2go-login-fix.php` | Optional mu-plugin (WordPress + CiviCRM): fixes CiviCRM’s occasional SMTP2GO login failure. |
| `extras/chabad-mail-lean.php` | Optional mu-plugin (WordPress): makes Chabad Mail faster by loading fewer plugins on its own requests (edit its list first). |
| `cb-mail/lib/MaxMind/` | Reader for the location databases (Apache 2.0). City and provider data: [DB-IP](https://db-ip.com) Lite (CC BY 4.0), downloaded by Chabad Mail. |
| `standalone/sa/PHPMailer/` | PHPMailer 7 (LGPL 2.1), for sending email without WordPress. |

Made by [ChabadBuffalo.com](https://www.chabadbuffalo.com/chabad-mail/).
