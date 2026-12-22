# Chabad Mail

An email program made for Chabad institutions. Write to your community one person at a time, see who read it, and keep everyone's details in one place. It runs on your own website.

**[Download](https://github.com/chabadbuffalo/chabad-mail/releases/latest)** · **[See more pictures](https://www.chabadbuffalo.com/apps/mail/)** · **[Setup guide](SETUP.md)**

![Inbox](docs/inbox.jpg)

## Who it's for

Chabad institutions. You don't need to be a programmer, but someone has to install it: a web person, or Claude following the setup guide.

## What it does

- **One inbox** for all your Gmail addresses, like rabbi@ and info@.
- **Personal emails to many people.** "Send separately" gives up to 300 people their own copy with their own name.
- **See who opened and clicked.** Automatic opens by security scanners are marked separately.
- **Contacts built in**, with birthdays, Hebrew names, groups and notes. Import a spreadsheet, or your WordPress users, GiveWP donors or WooCommerce customers. CiviCRM works too, but you don't need it.
- **Click a name** to see your emails with that person and how engaged they are.
- **Send later, but not on Shabbat.** Scheduled times from Friday 3 PM to Saturday midnight are refused.
- **Also:** drafts, templates, signatures, snooze, reminders, unsubscribe links and reports.
- **Phone app** with notifications.
- **ChatGPT (optional):** ask it to write and send an email.

## Claude adapts it to what you use

Already have a donor database, a spreadsheet or another email service? You don't have to switch. Claude can change Chabad Mail to work with it. Tell Claude:

> Install Chabad Mail on my site using SETUP.md and adapt it to what we use: [your CRM or spreadsheet] and [your email].

It depends on what the other system allows, so ask Claude to check yours first and to test with made-up people. Keep a note of your changes, because an update can overwrite them.

## Pictures

| | |
|---|---|
| ![Writing to many people, each by name](docs/compose.jpg) | ![Everything about one person](docs/person.jpg) |
| Send separately: everyone gets their own copy | Click a name to see the whole person |
| ![Opens and clicks](docs/activity.jpg) | ![Contacts](docs/contacts.jpg) |
| Every open and click | Your own contacts |

<img src="docs/phone-inbox.jpg" width="260" alt="Inbox on a phone">

*The people in these pictures are made up. Gifts and family in the person picture come from CiviCRM.*

## What you need

- **With WordPress:** WordPress 6 or newer, PHP 8 or newer, and https.
- **Without WordPress:** PHP 8 or newer, an empty MySQL database, and its own address, like mail.yoursite.org.
- **For the inbox:** Gmail or Google Workspace. Without it you can still send and track, but there is no inbox.

## Install

1. Download `chabad-mail-plugin.zip` from the [latest release](https://github.com/chabadbuffalo/chabad-mail/releases/latest).
2. Back up your website.
3. In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the file and activate it.
4. Open **Settings → Chabad Mail** and follow the checklist.

Not using WordPress? Download `chabad-mail-standalone.zip` and see [SETUP.md](SETUP.md#without-wordpress).

## Setup

1. **Connect Gmail** (optional). This takes about 10 minutes on Google's website.
2. **Choose how other mail goes out:** your website's own email, SMTP2GO, Amazon SES or another mail server.
3. **Add your contacts.**
4. **Send yourself a test.**
5. **Give it its own address (recommended):** **mail.yoursite.org** instead of yoursite.org/mail. Add the subdomain at your web host, then type it in **Settings → Chabad Mail → Own address**. The version without WordPress always has its own address.

Then open Chabad Mail at that address. Every step is explained in [SETUP.md](SETUP.md).

## Privacy and where data is stored

- Contacts, tracking and settings are in your own website's database. Attachments are in a private folder on your server. Your inbox stays in Gmail.
- Gmail access and mail passwords are stored encrypted.
- Emails pass through the mail service you use, such as Gmail, like any email does. If you turn on ChatGPT, whatever you ask it to look up or send goes to ChatGPT.
- Phone notifications are encrypted for your phone.
- Opens and clicks are recorded for each person. Say so in your privacy policy.

## Updating

It doesn't update itself. Back up, replace the `cb-mail` plugin folder with the new one, then deactivate and activate the plugin once. Your contacts and settings are kept. Without WordPress, replace everything except `config.php` and `data/`.

## Help

Email [apps@chabadbuffalo.com](mailto:apps@chabadbuffalo.com). Please don't send passwords or people's private details.

## License

GPL v2 or later. See [LICENSE](LICENSE). You may use it, change it and pass it on; versions you pass on must stay open too.

Includes PHPMailer (LGPL 2.1) and the MaxMind reader (Apache 2.0). Location data by [DB-IP](https://db-ip.com) (CC BY 4.0).

Made by [ChabadBuffalo.com](https://www.chabadbuffalo.com/).
